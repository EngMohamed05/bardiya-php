<?php

declare(strict_types=1);

namespace BardiyaMap\Sdk;

use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Transport middleware shared by both credential families.
 *
 * Ordering matters and is set up in {@see BardiyaClient}: error mapping is the
 * outermost layer so the retry layer still sees raw responses and can honour
 * `Retry-After`; the read-plane rewrite sits below it so every retry targets the
 * same plane.
 */
final class BardiyaTransport
{
    private const IDEMPOTENT_POST_PATHS = [
        '/v1/directions',
        '/v1/distance-matrix',
        '/v1/validate-address',
    ];

    private const TRANSIENT_STATUSES = [408, 425, 429, 500, 502, 503, 504];

    /** Converts non-2xx responses and transport failures into BardiyaException. */
    public static function errorMapper(): callable
    {
        return static function (callable $handler): callable {
            return static function (RequestInterface $request, array $options) use ($handler) {
                return $handler($request, $options)->then(
                    static function (ResponseInterface $response) {
                        if ($response->getStatusCode() < 400) {
                            return $response;
                        }
                        $headers = [];
                        foreach ($response->getHeaders() as $name => $values) {
                            $headers[$name] = $values;
                        }
                        $retryAfter = self::retryAfterSeconds($headers);
                        throw BardiyaException::fromResponse(
                            $response->getStatusCode(),
                            $headers,
                            (string) $response->getBody(),
                            $retryAfter
                        );
                    },
                    static function ($reason) {
                        if ($reason instanceof BardiyaException) {
                            throw $reason;
                        }
                        if ($reason instanceof \Throwable) {
                            throw BardiyaException::transport($reason);
                        }
                        throw BardiyaException::transport(new \RuntimeException((string) $reason));
                    }
                );
            };
        };
    }

    /**
     * Retries only GET/HEAD and, when explicitly opted in, Maps POST
     * computations that carry an Idempotency-Key. A computation is replayed
     * only after an ambiguous transport failure; an HTTP error response is
     * final. Writes are never replayed. The server-side idempotency ledger is
     * flag-gated off in production, so no exactly-once guarantee is claimed.
     */
    public static function retry(
        int $maxRetries,
        int $baseDelayMs,
        int $maxRetryAfterMs,
        bool $retryPostComputations = false
    ): callable {
        return Middleware::retry(
            static function (
                $retries,
                RequestInterface $request,
                ?ResponseInterface $response = null,
                ?\Throwable $exception = null
            ) use ($maxRetries, $retryPostComputations): bool {
                if ($retries >= $maxRetries || !self::isRetryableOperation($request, $retryPostComputations)) {
                    return false;
                }
                if ($exception !== null) {
                    return true;
                }
                if ($response === null) {
                    return false;
                }
                if (self::isComputationPost($request)) {
                    // The HTTP response is definitive; only a transport failure
                    // (the $exception branch above) is ambiguous and replayable.
                    return false;
                }
                $status = $response->getStatusCode();
                if (!in_array($status, self::TRANSIENT_STATUSES, true)) {
                    return false;
                }
                if ($status === 429) {
                    $headers = [];
                    foreach ($response->getHeaders() as $name => $values) {
                        $headers[$name] = $values;
                    }
                    $plane = BardiyaException::header($headers, 'X-Billing-Plane');
                    if ($plane !== null && strcasecmp(trim($plane), 'write') === 0) {
                        return false;
                    }
                    if (BardiyaException::isTerminalSandbox(
                        $status,
                        $headers,
                        self::retryAfterSeconds($headers)
                    )) {
                        return false;
                    }
                }
                return true;
            },
            static function (
                $retries,
                ?ResponseInterface $response = null
            ) use ($baseDelayMs, $maxRetryAfterMs): int {
                if ($response !== null) {
                    $headers = [];
                    foreach ($response->getHeaders() as $name => $values) {
                        $headers[$name] = $values;
                    }
                    $retryAfter = self::retryAfterSeconds($headers);
                    if ($retryAfter !== null) {
                        return min($retryAfter * 1000, $maxRetryAfterMs);
                    }
                }
                $ceiling = (int) ($baseDelayMs * (2 ** $retries));
                return $ceiling <= 0 ? 0 : random_int(0, $ceiling);
            }
        );
    }

    /** Routes tracking GET/HEAD reads to the read plane, with one-shot billing-plane fallback. */
    public static function readPlane(string $readBaseUrl, ?string $writeBaseUrl = null): callable
    {
        $target = new Uri($readBaseUrl);
        $writeTarget = $writeBaseUrl !== null ? new Uri($writeBaseUrl) : $target;
        return static function (callable $handler) use ($target, $writeTarget): callable {
            return static function (RequestInterface $request, array $options) use ($handler, $target, $writeTarget) {
                $method = strtoupper($request->getMethod());
                $path = $request->getUri()->getPath();
                if (($method !== 'GET' && $method !== 'HEAD')
                    || !self::isReadPlanePath($path)
                    || str_ends_with($path, '/stream')
                ) {
                    return $handler($request, $options);
                }
                $uri = $request->getUri()
                    ->withScheme($target->getScheme())
                    ->withHost($target->getHost())
                    ->withPort($target->getPort());
                return $handler($request->withUri($uri), $options)->then(
                    static function (ResponseInterface $response) use ($handler, $request, $options, $target, $writeTarget) {
                        if ((string) $target === (string) $writeTarget) {
                            return $response;
                        }
                        if (self::isBillingPlaneRefusal($response)) {
                            $fallbackUri = $request->getUri()
                                ->withScheme($writeTarget->getScheme())
                                ->withHost($writeTarget->getHost())
                                ->withPort($writeTarget->getPort());
                            return $handler($request->withUri($fallbackUri), $options);
                        }
                        return $response;
                    }
                );
            };
        };
    }

    private static function isBillingPlaneRefusal(ResponseInterface $response): bool
    {
        $status = $response->getStatusCode();
        if ($status !== 409 && $status !== 429) {
            return false;
        }
        $headers = [];
        foreach ($response->getHeaders() as $name => $values) {
            $headers[$name] = $values;
        }
        $plane = BardiyaException::header($headers, 'X-Billing-Plane');
        if ($plane === null || strcasecmp(trim($plane), 'write') !== 0) {
            return false;
        }
        $expectedCode = $status === 409
            ? 'write_plane_required'
            : 'free_sandbox_write_plane_required';
        $stream = $response->getBody();
        $raw = (string) $stream;
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded)
            && isset($decoded['error']['code'])
            && $decoded['error']['code'] === $expectedCode;
    }

    public static function isReadPlanePath(string $path): bool
    {
        if (str_ends_with($path, '/stream') || str_ends_with($path, '/integrity')) {
            return false;
        }
        foreach ([
            '/v1/tracking/sessions',
            '/v1/tracking/subscriptions',
            '/v1/tracking/client-tokens',
            '/v1/webhooks',
        ] as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }
        return false;
    }

    public static function isRetryableOperation(RequestInterface $request, bool $retryPostComputations = false): bool
    {
        $method = strtoupper($request->getMethod());
        if ($method === 'GET' || $method === 'HEAD') {
            return true;
        }
        if (!$retryPostComputations || !self::isComputationPost($request)) {
            return false;
        }
        $key = trim($request->getHeaderLine('Idempotency-Key'));
        return $key !== '';
    }

    private static function isComputationPost(RequestInterface $request): bool
    {
        if (strtoupper($request->getMethod()) !== 'POST') {
            return false;
        }
        return in_array($request->getUri()->getPath(), self::IDEMPOTENT_POST_PATHS, true);
    }

    /**
     * `Retry-After` in seconds (integer or HTTP-date), or null when absent.
     *
     * @param array<string, string|string[]> $headers
     */
    public static function retryAfterSeconds(array $headers): ?int
    {
        $value = BardiyaException::header($headers, 'Retry-After');
        if ($value === null || trim($value) === '') {
            return null;
        }
        $value = trim($value);
        if (ctype_digit($value)) {
            return max(0, (int) $value);
        }
        $timestamp = strtotime($value);
        if ($timestamp === false) {
            return null;
        }
        return max(0, $timestamp - time());
    }
}

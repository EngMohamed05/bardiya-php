<?php

declare(strict_types=1);

namespace BardiyaMap\Sdk;

/**
 * The single typed failure raised by the Bardiya Map PHP SDK.
 *
 * Extends the generated {@see ApiException} so code that already catches the
 * generated exception keeps working, and adds the platform semantics: status,
 * request id, envelope code, retry advice and the terminal sandbox rule.
 */
class BardiyaException extends ApiException
{
    private int $statusCode;
    private ?string $requestId;
    private string $errorCode;
    /** @var array<string, string> */
    private array $details;
    private ?int $retryAfterSeconds;
    private bool $terminalSandboxExhaustion;
    private ?int $rateLimitLimit;
    private ?int $rateLimitRemaining;
    private ?int $rateLimitResetSeconds;
    private ?\Throwable $cause;

    /**
     * @param array<string, string> $details
     */
    public function __construct(
        string $message,
        int $statusCode,
        string $errorCode,
        ?string $requestId,
        array $details,
        ?int $retryAfterSeconds,
        bool $terminalSandboxExhaustion,
        array $headers = [],
        ?string $rawBody = null,
        ?\Throwable $previous = null,
        ?int $rateLimitLimit = null,
        ?int $rateLimitRemaining = null,
        ?int $rateLimitResetSeconds = null
    ) {
        parent::__construct($message, $statusCode, $headers, $rawBody);
        $this->statusCode = $statusCode;
        $this->errorCode = $errorCode;
        $this->requestId = $requestId;
        $this->details = $details;
        $this->retryAfterSeconds = $retryAfterSeconds;
        $this->terminalSandboxExhaustion = $terminalSandboxExhaustion;
        $this->rateLimitLimit = $rateLimitLimit;
        $this->rateLimitRemaining = $rateLimitRemaining;
        $this->rateLimitResetSeconds = $rateLimitResetSeconds;
        $this->cause = $previous;
    }

    /** The underlying transport failure, when there was one. */
    public function getCause(): ?\Throwable
    {
        return $this->cause;
    }

    /** HTTP status, or 0 when the request failed before a response arrived. */
    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /** Stable machine-readable code, e.g. `rate_limited` or `http_503`. */
    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /** `X-Bardiya-Request-Id`; include it when reporting a problem. */
    public function getRequestId(): ?string
    {
        return $this->requestId;
    }

    /** @return array<string, string> */
    public function getDetails(): array
    {
        return $this->details;
    }

    public function getRetryAfterSeconds(): ?int
    {
        return $this->retryAfterSeconds;
    }

    /**
     * Whether the same request may succeed later. A terminal sandbox exhaustion
     * (429 with a zero lifetime balance and no Retry-After) never refills, so it
     * is never retryable. Transport failures are.
     */
    public function isRetryable(): bool
    {
        if ($this->statusCode === 0) {
            return true;
        }
        $transient = in_array($this->statusCode, [408, 425, 429, 500, 502, 503, 504], true);
        return $transient && !($this->statusCode === 429 && $this->terminalSandboxExhaustion);
    }

    public function isTerminalSandboxExhaustion(): bool
    {
        return $this->terminalSandboxExhaustion;
    }

    public function getRateLimitLimit(): ?int
    {
        return $this->rateLimitLimit;
    }

    public function getRateLimitRemaining(): ?int
    {
        return $this->rateLimitRemaining;
    }

    public function getRateLimitResetSeconds(): ?int
    {
        return $this->rateLimitResetSeconds;
    }

    public function isPaymentRequired(): bool
    {
        return $this->statusCode === 402;
    }

    public function isAuthError(): bool
    {
        return $this->statusCode === 401 || $this->statusCode === 403;
    }

    /**
     * Builds the exception from a non-2xx PSR-7 response.
     */
    public static function fromResponse(
        int $statusCode,
        array $headers,
        string $body,
        ?int $retryAfterSeconds = null
    ): self {
        $errorCode = 'http_' . $statusCode;
        $message = 'Bardiya request failed with status ' . $statusCode . '.';
        $requestId = self::header($headers, 'X-Bardiya-Request-Id');
        $details = [];

        $decoded = json_decode($body, true);
        if (is_array($decoded) && isset($decoded['error']) && is_array($decoded['error'])) {
            $envelope = $decoded['error'];
            if (isset($envelope['code']) && is_string($envelope['code'])) {
                $errorCode = $envelope['code'];
            }
            if (isset($envelope['message']) && is_string($envelope['message'])) {
                $message = $envelope['message'];
            }
            if (($requestId === null || $requestId === '') && isset($envelope['request_id'])) {
                $requestId = (string) $envelope['request_id'];
            }
            if (isset($envelope['details']) && is_array($envelope['details'])) {
                foreach ($envelope['details'] as $key => $value) {
                    $details[(string) $key] = is_scalar($value) || $value === null
                        ? (string) $value
                        : (string) json_encode($value);
                }
            }
        }

        $terminal = self::isTerminalSandbox($statusCode, $headers, $retryAfterSeconds);

        return new self(
            $message,
            $statusCode,
            $errorCode,
            $requestId,
            $details,
            $retryAfterSeconds,
            $terminal,
            $headers,
            $body,
            null,
            self::intHeader($headers, 'X-RateLimit-Limit'),
            self::intHeader($headers, 'X-RateLimit-Remaining'),
            self::intHeader($headers, 'X-RateLimit-Reset')
        );
    }

    /**
     * @param array<string, string|string[]> $headers
     */
    private static function intHeader(array $headers, string $name): ?int
    {
        $raw = self::header($headers, $name);
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw);
        return $trimmed !== '' && ctype_digit($trimmed) ? (int) $trimmed : null;
    }

    public static function transport(\Throwable $cause): self
    {
        return new self(
            'The request failed at the transport layer: ' . $cause->getMessage(),
            0,
            'transport_error',
            null,
            [],
            null,
            false,
            [],
            null,
            $cause
        );
    }

    /**
     * A 429 with `X-Free-Sandbox-Credits-Remaining: 0` and no Retry-After is a
     * lifetime balance exhaustion: it never refills, so it must not be retried.
     */
    public static function isTerminalSandbox(
        int $statusCode,
        array $headers,
        ?int $retryAfterSeconds
    ): bool {
        if ($statusCode !== 429 || $retryAfterSeconds !== null) {
            return false;
        }
        $credits = self::header($headers, 'X-Free-Sandbox-Credits-Remaining');
        return $credits !== null && trim($credits) === '0';
    }

    /**
     * Case-insensitive header lookup over PSR-7 style header arrays.
     *
     * @param array<string, string|string[]> $headers
     */
    public static function header(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (strcasecmp((string) $key, $name) !== 0) {
                continue;
            }
            if (is_array($value)) {
                return isset($value[0]) ? (string) $value[0] : null;
            }
            return (string) $value;
        }
        return null;
    }
}

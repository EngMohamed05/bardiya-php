<?php

declare(strict_types=1);

namespace BardiyaMap\Sdk;

use BardiyaMap\Sdk\Api\AddressValidationApi;
use BardiyaMap\Sdk\Api\ClientTokensApi;
use BardiyaMap\Sdk\Api\DirectionsApi;
use BardiyaMap\Sdk\Api\DistanceMatrixApi;
use BardiyaMap\Sdk\Api\GeocodingApi;
use BardiyaMap\Sdk\Api\HealthApi;
use BardiyaMap\Sdk\Api\MapsApi;
use BardiyaMap\Sdk\Api\PlacesApi;
use BardiyaMap\Sdk\Api\SubscriptionsApi;
use BardiyaMap\Sdk\Api\TrackingApi;
use BardiyaMap\Sdk\Api\WebhooksApi;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\HandlerStack;

/**
 * Entry point for the Bardiya Map PHP SDK.
 *
 * Two credential families are kept apart: maps calls send `X-API-Key`, tracking
 * calls send `Authorization: Bearer`. Tracking reads are routed to the read
 * plane automatically.
 *
 * ```php
 * $client = BardiyaClient::create([
 *     'mapsApiKey' => getenv('BARDIYA_MAPS_KEY'),
 *     'trackingApiKey' => getenv('BARDIYA_TRACKING_KEY'),
 * ]);
 *
 * $places = $client->places()->searchPlaces('coffee', 30.0444, 31.2357, 2000);
 * ```
 */
final class BardiyaClient
{
    public const DEFAULT_BASE_URL = 'https://api.bardiyamap.com';
    public const DEFAULT_READ_BASE_URL = 'https://read-api.bardiyamap.com';

    private ClientInterface $http;
    private ClientInterface $streamHttp;
    private Configuration $mapsConfig;
    private Configuration $trackingConfig;
    private string $baseUrl;
    private string $readBaseUrl;
    private bool $readPlaneEnabled;
    private ?string $trackingApiKey;

    /** @var array<string, object> */
    private array $apis = [];

    /**
     * @param array{
     *     apiKey?: string,
     *     mapsApiKey?: string,
     *     trackingApiKey?: string,
     *     baseUrl?: string,
     *     readBaseUrl?: string,
     *     timeout?: float,
     *     maxRetries?: int,
     *     retryBaseDelayMs?: int,
     *     maxRetryAfterMs?: int,
     *     readPlaneEnabled?: bool,
     *     retryPostComputations?: bool,
     *     userAgent?: string,
     *     handler?: HandlerStack
     * } $options
     */
    public function __construct(array $options = [])
    {
        $this->baseUrl = rtrim($options['baseUrl'] ?? self::DEFAULT_BASE_URL, '/');
        // An explicit baseUrl is a deployment target: reads must not silently
        // keep pointing at the production read plane when the caller moved the
        // client to staging or a local stack. An explicit readBaseUrl wins.
        $this->readBaseUrl = rtrim(
            $options['readBaseUrl'] ?? $options['baseUrl'] ?? self::DEFAULT_READ_BASE_URL,
            '/'
        );
        $this->readPlaneEnabled = $options['readPlaneEnabled'] ?? true;
        $timeout = (float) ($options['timeout'] ?? 15.0);
        $maxRetries = max(0, (int) ($options['maxRetries'] ?? 2));
        $retryBaseDelayMs = max(0, (int) ($options['retryBaseDelayMs'] ?? 250));
        $maxRetryAfterMs = max(0, (int) ($options['maxRetryAfterMs'] ?? 30_000));
        $retryPostComputations = (bool) ($options['retryPostComputations'] ?? false);
        $userAgent = $options['userAgent'] ?? 'bardiya-map-php/0.2.0';

        $stack = $options['handler'] ?? HandlerStack::create();
        // Build a dedicated streaming HTTP stack BEFORE attaching retry or
        // read-plane middlewares: live SSE streams stay on the core base URL,
        // must never be replayed automatically, and must not inherit the 15s
        // request timeout.
        $streamStack = clone $stack;
        $streamStack->unshift(BardiyaTransport::errorMapper());

        // Bottom-up: the handler, then retries, then the read-plane rewrite, then
        // error mapping outermost so retries still see raw responses.
        $stack->push(BardiyaTransport::retry($maxRetries, $retryBaseDelayMs, $maxRetryAfterMs, $retryPostComputations));
        if ($this->readPlaneEnabled) {
            $stack->push(BardiyaTransport::readPlane($this->readBaseUrl, $this->baseUrl));
        }
        $stack->unshift(BardiyaTransport::errorMapper());

        $this->http = new Client([
            'handler' => $stack,
            'http_errors' => false,
            'timeout' => $timeout,
            'connect_timeout' => min(10.0, $timeout),
        ]);
        $this->streamHttp = new Client([
            'handler' => $streamStack,
            'http_errors' => false,
            'timeout' => 0,
            'connect_timeout' => min(10.0, $timeout),
        ]);

        $mapsKey = $options['mapsApiKey'] ?? $options['apiKey'] ?? null;
        $this->trackingApiKey = $options['trackingApiKey'] ?? $options['apiKey'] ?? null;

        $this->mapsConfig = new Configuration();
        $this->mapsConfig->setHost($this->baseUrl);
        $this->mapsConfig->setUserAgent($userAgent);
        if (is_string($mapsKey) && $mapsKey !== '') {
            $this->mapsConfig->setApiKey('X-API-Key', $mapsKey);
        }

        $this->trackingConfig = new Configuration();
        $this->trackingConfig->setHost($this->baseUrl);
        $this->trackingConfig->setUserAgent($userAgent);
        if (is_string($this->trackingApiKey) && $this->trackingApiKey !== '') {
            $this->trackingConfig->setAccessToken($this->trackingApiKey);
        }
    }

    /** @param array<string, mixed> $options */
    public static function create(array $options = []): self
    {
        return new self($options);
    }

    /** Places search, autocomplete and details. Maps credential. */
    public function places(): PlacesApi
    {
        return $this->apis[PlacesApi::class] ??= new PlacesApi($this->http, $this->mapsConfig);
    }

    /** Forward and reverse geocoding. Maps credential. */
    public function geocoding(): GeocodingApi
    {
        return $this->apis[GeocodingApi::class] ??= new GeocodingApi($this->http, $this->mapsConfig);
    }

    /** Routing. Maps credential. */
    public function directions(): DirectionsApi
    {
        return $this->apis[DirectionsApi::class] ??= new DirectionsApi($this->http, $this->mapsConfig);
    }

    /** Distance matrix. Maps credential. */
    public function distanceMatrix(): DistanceMatrixApi
    {
        return $this->apis[DistanceMatrixApi::class] ??= new DistanceMatrixApi($this->http, $this->mapsConfig);
    }

    /** Address validation. Maps credential. */
    public function addressValidation(): AddressValidationApi
    {
        return $this->apis[AddressValidationApi::class] ??= new AddressValidationApi($this->http, $this->mapsConfig);
    }

    /** Map style and tiles. Maps credential. */
    public function maps(): MapsApi
    {
        return $this->apis[MapsApi::class] ??= new MapsApi($this->http, $this->mapsConfig);
    }

    /** Liveness and readiness probes. Maps credential. */
    public function health(): HealthApi
    {
        return $this->apis[HealthApi::class] ??= new HealthApi($this->http, $this->mapsConfig);
    }

    /** Sessions, ingest, state, history and fleet batches. Tracking credential. */
    public function tracking(): TrackingApi
    {
        return $this->apis[TrackingApi::class] ??= new TrackingApi($this->http, $this->trackingConfig);
    }

    /** Realtime client tokens. Tracking credential. */
    public function clientTokens(): ClientTokensApi
    {
        return $this->apis[ClientTokensApi::class] ??= new ClientTokensApi($this->http, $this->trackingConfig);
    }

    /** Webhook subscriptions. Tracking credential. */
    public function subscriptions(): SubscriptionsApi
    {
        return $this->apis[SubscriptionsApi::class] ??= new SubscriptionsApi($this->http, $this->trackingConfig);
    }

    /** Webhook endpoints and deliveries. Tracking credential. */
    public function webhooks(): WebhooksApi
    {
        return $this->apis[WebhooksApi::class] ??= new WebhooksApi($this->http, $this->trackingConfig);
    }

    /**
     * Live events for one session. Requires a tracking credential; connects
     * directly to the core base URL without request timeout or auto-retry.
     */
    public function streamSession(string $sessionId): TrackingStream
    {
        if ($this->trackingApiKey === null || $this->trackingApiKey === '') {
            throw new \LogicException(
                'streamSession needs a tracking API key; pass trackingApiKey when constructing the client'
            );
        }
        $url = $this->baseUrl . '/v1/tracking/sessions/' . rawurlencode($sessionId) . '/stream';
        return TrackingStream::open($this->streamHttp, $url, $this->trackingApiKey);
    }

    /**
     * Device-scoped ingest. The credential is issued by a backend with
     * `issueIngestToken` and can only ingest into its own session: it is the only
     * tracking credential that belongs in a mobile or browser application.
     */
    public function ingest(string $credential, string $organizationId): IngestClient
    {
        $config = new Configuration();
        $config->setHost($this->baseUrl);
        $config->setAccessToken($credential);
        return new IngestClient(new TrackingApi($this->http, $config), $organizationId);
    }

    /** Verifies `X-Bardiya-Webhook-Signature` over the exact body bytes. */
    public static function verifyWebhookSignature(
        string $secret,
        int $timestamp,
        string $body,
        string $signature,
        ?int $now = null
    ): bool {
        return WebhookSignature::verify($secret, $timestamp, $body, $signature, $now);
    }

    /** True when a `/v1/directions` response used the straight-line degraded fallback. */
    public static function isDegradedDirections(\BardiyaMap\Sdk\Model\DirectionsResponse $response): bool
    {
        return $response->getEngine() === 'postgis-road-snap-haversine-v1';
    }
}

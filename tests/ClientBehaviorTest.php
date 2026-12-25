<?php

declare(strict_types=1);

namespace BardiyaMap\Sdk\Tests;

use BardiyaMap\Sdk\BardiyaClient;
use BardiyaMap\Sdk\BardiyaException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;

final class ClientBehaviorTest extends TestCase
{
    private const SEARCH_BODY = '{"query":"cairo","count":0,"results":[]}';
    private const SESSION_BODY = '{"created_at":"2026-01-01T00:00:00Z",'
        . '"id":"11111111-1111-1111-1111-111111111111","status":"active",'
        . '"subject_type":"truck","updated_at":"2026-01-01T00:00:00Z"}';

    /** @var MockHandler */
    private $mock;

    private function client(array $responses, array $options = []): BardiyaClient
    {
        $this->mock = new MockHandler($responses);
        $stack = HandlerStack::create($this->mock);
        return new BardiyaClient(array_merge([
            'mapsApiKey' => 'maps-key',
            'trackingApiKey' => 'tracking-key',
            'baseUrl' => 'https://api.test',
            'readBaseUrl' => 'https://read.test',
            'maxRetries' => 0,
            'handler' => $stack,
        ], $options));
    }

    private function json(int $status, string $body, array $headers = []): Response
    {
        return new Response($status, array_merge(['Content-Type' => 'application/json'], $headers), $body);
    }

    public function testMapsCallsSendTheMapsKeyAndNeverABearerToken(): void
    {
        $client = $this->client([$this->json(200, self::SEARCH_BODY)]);

        $client->places()->searchPlaces('cairo', null, null, null, null, null, 5, null);

        $request = $this->mock->getLastRequest();
        self::assertSame('/v1/places/search?q=cairo&limit=5', $request->getUri()->getPath() . '?' . $request->getUri()->getQuery());
        self::assertSame('maps-key', $request->getHeaderLine('X-API-Key'));
        self::assertSame('', $request->getHeaderLine('Authorization'));
    }

    public function testTrackingReadsUseTheReadPlaneAndTheBearerToken(): void
    {
        $client = $this->client([$this->json(200, self::SESSION_BODY)]);

        $client->tracking()->getSession('11111111-1111-1111-1111-111111111111');

        $request = $this->mock->getLastRequest();
        self::assertSame('read.test', $request->getUri()->getHost());
        self::assertSame(
            '/v1/tracking/sessions/11111111-1111-1111-1111-111111111111',
            $request->getUri()->getPath()
        );
        self::assertSame('Bearer tracking-key', $request->getHeaderLine('Authorization'));
        self::assertSame('', $request->getHeaderLine('X-API-Key'));
    }

    public function testAnExplicitBaseUrlAlsoSelectsTheReadPlane(): void
    {
        $this->mock = new MockHandler([$this->json(200, self::SESSION_BODY)]);
        $client = new BardiyaClient([
            'mapsApiKey' => 'maps-key',
            'trackingApiKey' => 'tracking-key',
            'baseUrl' => 'https://staging.test',
            'maxRetries' => 0,
            'handler' => HandlerStack::create($this->mock),
        ]);

        $client->tracking()->getSession('11111111-1111-1111-1111-111111111111');

        self::assertSame('staging.test', $this->mock->getLastRequest()->getUri()->getHost());
    }

    public function testTrackingWritesStayOnTheWritePlane(): void
    {
        $client = $this->client([$this->json(200, self::SESSION_BODY)]);

        $client->tracking()->createSession(new \BardiyaMap\Sdk\Model\PublicSessionCreate(), null);

        $request = $this->mock->getLastRequest();
        self::assertSame('api.test', $request->getUri()->getHost());
        self::assertSame('POST', $request->getMethod());
    }

    public function testATransientReadIsRetried(): void
    {
        $client = $this->client([
            new Response(503),
            $this->json(200, self::SEARCH_BODY),
        ], ['maxRetries' => 2, 'retryBaseDelayMs' => 1]);

        $client->places()->searchPlaces('cairo', null, null, null, null, null, 5, null);

        self::assertCount(0, $this->mock, 'both queued responses were consumed');
    }

    public function testAWriteIsNeverReplayed(): void
    {
        $client = $this->client([
            new Response(503),
            $this->json(200, self::SESSION_BODY),
        ], ['maxRetries' => 2, 'retryBaseDelayMs' => 1]);

        try {
            $client->tracking()->createSession(new \BardiyaMap\Sdk\Model\PublicSessionCreate(), null);
            self::fail('a 503 must surface as a typed exception');
        } catch (BardiyaException $failure) {
            self::assertSame(503, $failure->getStatusCode());
            self::assertTrue($failure->isRetryable());
        }
        self::assertCount(1, $this->mock, 'the second response must still be queued');
    }

    public function testTheErrorEnvelopeIsParsedIntoTheException(): void
    {
        $client = $this->client([
            $this->json(404, '{"error":{"code":"session_not_found","message":"No such session.",'
                . '"details":{"session_id":"abc"}}}', ['X-Bardiya-Request-Id' => 'req_header']),
        ]);

        try {
            $client->tracking()->getSession('11111111-1111-1111-1111-111111111111');
            self::fail('expected a typed exception');
        } catch (BardiyaException $failure) {
            self::assertSame(404, $failure->getStatusCode());
            self::assertSame('session_not_found', $failure->getErrorCode());
            self::assertSame('No such session.', $failure->getMessage());
            self::assertSame('req_header', $failure->getRequestId());
            self::assertSame(['session_id' => 'abc'], $failure->getDetails());
            self::assertFalse($failure->isRetryable());
        }
    }

    public function testTerminalSandboxExhaustionIsNotRetried(): void
    {
        $client = $this->client([
            $this->json(429, '{"error":{"code":"sandbox_exhausted","message":"No credits."}}', [
                'X-Free-Sandbox-Credits-Remaining' => '0',
            ]),
            $this->json(200, self::SEARCH_BODY),
        ], ['maxRetries' => 2, 'retryBaseDelayMs' => 1]);

        try {
            $client->places()->searchPlaces('cairo', null, null, null, null, null, 5, null);
            self::fail('expected a typed exception');
        } catch (BardiyaException $failure) {
            self::assertTrue($failure->isTerminalSandboxExhaustion());
            self::assertFalse($failure->isRetryable());
        }
        self::assertCount(1, $this->mock);
    }

    public function testTheStreamDeliversFramesAndEndsAtEof(): void
    {
        $body = "event: snapshot\ndata: {\"session_id\":\"s\"}\n\n"
            . "event: location\nid: s:7\ndata: {\"latitude\":30.044437}\n\n";
        $client = $this->client([
            new Response(200, ['Content-Type' => 'text/event-stream'], Utils::streamFor($body)),
        ]);

        $frames = iterator_to_array(
            $client->streamSession('11111111-1111-1111-1111-111111111111'),
            false
        );

        self::assertCount(2, $frames);
        self::assertSame('snapshot', $frames[0]->type);
        self::assertSame('s:7', $frames[1]->id);
        self::assertSame(30.044437, $frames[1]->json()['latitude']);
        // SSE stays on core base URL (never rewritten to read-api) and uses timeout=0.
        self::assertSame('api.test', $this->mock->getLastRequest()->getUri()->getHost());
        self::assertSame(0, $this->mock->getLastOptions()['timeout'] ?? null);
    }

    public function testDirectionsDeserializesEncodedPolylineGeometry(): void
    {
        $client = $this->client([
            $this->json(200, '{"code":"Ok","profile":"driving","routes":[{"distance":1200,"duration":90,"geometry":"_p~iF~ps|U_ulLnnqC","legs":[]}],"waypoints":[]}'),
        ]);
        $req = new \BardiyaMap\Sdk\Model\DirectionsPublicRequest([
            'origin' => new \BardiyaMap\Sdk\Model\Coordinate(['longitude' => 31.2357, 'latitude' => 30.0444]),
            'destination' => new \BardiyaMap\Sdk\Model\Coordinate(['longitude' => 31.2400, 'latitude' => 30.0500]),
            'geometries' => 'polyline',
        ]);
        $res = $client->directions()->directions($req);
        self::assertSame('_p~iF~ps|U_ulLnnqC', $res->getRoutes()[0]->getGeometry());
    }

    public function testARejectedStreamRaisesATypedException(): void
    {
        $client = $this->client([
            $this->json(401, '{"error":{"code":"invalid_token","message":"Bad token."}}'),
        ]);

        $this->expectException(BardiyaException::class);
        $client->streamSession('11111111-1111-1111-1111-111111111111');
    }

    public function testReadPlaneBillingRefusalsFallBackOnceToWritePlane(): void
    {
        foreach ([
            [409, 'write_plane_required'],
            [429, 'free_sandbox_write_plane_required'],
        ] as [$status, $code]) {
            $client = $this->client([
                $this->json($status, json_encode(['error' => ['code' => $code]]), ['X-Billing-Plane' => 'write']),
                $this->json(200, self::SESSION_BODY),
            ], ['maxRetries' => 2, 'retryBaseDelayMs' => 1]);

            $session = $client->tracking()->getSession('11111111-1111-1111-1111-111111111111');
            self::assertSame('active', $session->getStatus());
            self::assertCount(0, $this->mock);
            self::assertSame('api.test', $this->mock->getLastRequest()->getUri()->getHost());
        }
    }

    public function testFinancialPostRetrySafetyAndDegradedAndMatrixNulls(): void
    {
        // Default: retryPostComputations=false -> no retry on 503 for POST computation, exposes rate limit headers
        $defaultClient = $this->client([
            $this->json(503, '{"error":{"code":"service_unavailable"}}', [
                'X-RateLimit-Limit' => '100',
                'X-RateLimit-Remaining' => '0',
                'X-RateLimit-Reset' => '30',
            ]),
            $this->json(200, '{"code":"Ok","profile":"driving","routes":[],"waypoints":[]}'),
        ], ['maxRetries' => 2, 'retryBaseDelayMs' => 1]);

        try {
            $defaultClient->directions()->directions(new \BardiyaMap\Sdk\Model\DirectionsPublicRequest());
            self::fail('expected BardiyaException');
        } catch (BardiyaException $failure) {
            self::assertSame(503, $failure->getStatusCode());
            self::assertSame(100, $failure->getRateLimitLimit());
            self::assertSame(0, $failure->getRateLimitRemaining());
            self::assertSame(30, $failure->getRateLimitResetSeconds());
        }
        self::assertCount(1, $this->mock);

        // Idempotency-Key alone does NOT trigger automatic retries
        $idemClient = $this->client([
            new Response(503),
            $this->json(200, self::SESSION_BODY),
        ], ['maxRetries' => 2, 'retryBaseDelayMs' => 1]);
        try {
            $idemClient->tracking()->createSession(new \BardiyaMap\Sdk\Model\PublicSessionCreate(), 'idem-no-retry');
            self::fail('expected BardiyaException');
        } catch (BardiyaException $failure) {
            self::assertSame(503, $failure->getStatusCode());
        }
        self::assertSame('idem-no-retry', $this->mock->getLastRequest()->getHeaderLine('Idempotency-Key'));
        self::assertCount(1, $this->mock);

        // Opt-in plus a key retries an ambiguous transport failure only.
        $optInClient = $this->client([
            new \RuntimeException('connection reset before response'),
            $this->json(200, '{"code":"Ok","profile":"driving","routes":[],"waypoints":[],"engine":"postgis-road-snap-haversine-v1"}'),
        ], ['maxRetries' => 2, 'retryPostComputations' => true, 'retryBaseDelayMs' => 1]);
        $directions = $optInClient->directions()->directions(
            new \BardiyaMap\Sdk\Model\DirectionsPublicRequest(),
            null,
            'directions-retry-1'
        );
        self::assertTrue(BardiyaClient::isDegradedDirections($directions));
        self::assertSame('directions-retry-1', $this->mock->getLastRequest()->getHeaderLine('Idempotency-Key'));
        self::assertCount(0, $this->mock);

        // An HTTP error response is definitive even with opt-in + key.
        $statusClient = $this->client([
            new Response(503),
        ], ['maxRetries' => 2, 'retryPostComputations' => true, 'retryBaseDelayMs' => 1]);
        try {
            $statusClient->directions()->directions(
                new \BardiyaMap\Sdk\Model\DirectionsPublicRequest(),
                null,
                'directions-status-final'
            );
            self::fail('expected BardiyaException');
        } catch (BardiyaException $failure) {
            self::assertSame(503, $failure->getStatusCode());
        }
        self::assertCount(0, $this->mock);

        // Rectangular 2x3 distance matrix preserves explicit null cells
        $matrixClient = $this->client([
            $this->json(200, '{"origin_count":2,"destination_count":3,"distances_meters":[[100.0,null,300.0],[null,200.0,400.0]],"durations_seconds":[[10.0,null,30.0],[null,20.0,40.0]],"per_cell_errors":[{"origin_index":0,"destination_index":1,"code":"no_route","message":"No route"}]}'),
        ]);
        $matrix = $matrixClient->distanceMatrix()->distanceMatrix(new \BardiyaMap\Sdk\Model\DistanceMatrixPublicRequest([
            'origins' => [['latitude' => 30.0, 'longitude' => 31.2], ['latitude' => 30.05, 'longitude' => 31.25]],
            'destinations' => [['latitude' => 30.1, 'longitude' => 31.3], ['latitude' => 30.15, 'longitude' => 31.35], ['latitude' => 30.2, 'longitude' => 31.4]],
        ]));
        self::assertSame(2, $matrix->getOriginCount());
        self::assertSame(3, $matrix->getDestinationCount());
        self::assertNull($matrix->getDistancesMeters()[0][1]);
        self::assertSame('no_route', $matrix->getPerCellErrors()[0]->getCode());
    }
}

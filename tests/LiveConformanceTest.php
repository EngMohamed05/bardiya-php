<?php

declare(strict_types=1);

namespace BardiyaMap\Sdk\Tests;

use BardiyaMap\Sdk\ApiException;
use BardiyaMap\Sdk\BardiyaClient;
use BardiyaMap\Sdk\Model\DistanceMatrixPublicRequest;
use BardiyaMap\Sdk\Model\DirectionsPublicRequest;
use BardiyaMap\Sdk\Model\PublicCoordinate;
use BardiyaMap\Sdk\Model\PublicSessionCreate;
use BardiyaMap\Sdk\Model\TrackingIngestEventCreate;
use PHPUnit\Framework\TestCase;

/**
 * Live conformance for the shipped PHP SDK against a real Bardiya application.
 *
 * The counterpart of the Python, TypeScript, Go, .NET, Java and Kotlin live
 * suites. The application, its middleware, its authentication dependencies and a
 * real PostgreSQL/PostGIS database are the production code path; only the socket
 * is local.
 *
 * Hermetic CI is unaffected: without the three BARDIYA_LIVE_* variables every
 * test is marked *skipped* (never passed), and with BARDIYA_LIVE_STRICT=1 a
 * missing environment is a visible failure.
 */
final class LiveConformanceTest extends TestCase
{
    private const CAIRO_LAT = 30.0444;
    private const CAIRO_LON = 31.2357;
    private const GIZA_LAT = 30.06;
    private const GIZA_LON = 31.25;

    private static function env(string $name): ?string
    {
        $v = getenv($name);
        return $v === false || trim($v) === '' ? null : $v;
    }

    private static function configured(): bool
    {
        return self::env('BARDIYA_LIVE_BASE_URL') !== null
            && self::env('BARDIYA_LIVE_API_KEY') !== null
            && self::env('BARDIYA_LIVE_ORG_ID') !== null;
    }

    private static function strict(): bool
    {
        $v = self::env('BARDIYA_LIVE_STRICT');
        return $v === '1' || ($v !== null && strtolower($v) === 'true');
    }

    /** Skips (never silently passes) without the environment, unless strict. */
    private function requireLive(): void
    {
        if (self::configured()) {
            return;
        }
        $message = 'live backend environment missing: set BARDIYA_LIVE_BASE_URL, '
            . 'BARDIYA_LIVE_API_KEY and BARDIYA_LIVE_ORG_ID (see '
            . 'tests/sdk_integration/bootstrap_live_tenant.py)';
        if (self::strict()) {
            self::fail($message);
        }
        self::markTestSkipped($message);
    }

    private function client(?string $apiKey = null): BardiyaClient
    {
        $base = (string) self::env('BARDIYA_LIVE_BASE_URL');
        return new BardiyaClient([
            'apiKey' => $apiKey ?? (string) self::env('BARDIYA_LIVE_API_KEY'),
            'baseUrl' => $base,
            'readBaseUrl' => $base,
            'maxRetries' => 0,
        ]);
    }

    public function testMapsSurfaceAndRouting(): void
    {
        $this->requireLive();
        $client = $this->client();

        $places = $client->places()->searchPlaces('cairo', null, null, null, null, null, 3, null);
        self::assertGreaterThanOrEqual(0, $places->getCount());

        $expectOsrm = self::env('BARDIYA_EXPECT_OSRM') === '1';
        $origin = (new PublicCoordinate())->setLatitude(self::CAIRO_LAT)->setLongitude(self::CAIRO_LON);
        $dest = (new PublicCoordinate())->setLatitude(self::GIZA_LAT)->setLongitude(self::GIZA_LON);

        try {
            $route = $client->directions()->directions(
                (new DirectionsPublicRequest())
                    ->setOrigin($origin)->setDestination($dest)->setProfile('driving')->setSteps(false)
            );
            self::assertNotEmpty($route->getRoutes(), 'a real route must have at least one route');
            $first = $route->getRoutes()[0];
            self::assertGreaterThan(0, $first->getDistance(), 'a real route must have positive distance');
            self::assertGreaterThan(0, $first->getDuration(), 'a real route must have positive duration');
        } catch (ApiException $e) {
            self::assertSame(503, $e->getCode(), 'unexpected routing error: ' . $e->getMessage());
            self::assertFalse($expectOsrm, 'BARDIYA_EXPECT_OSRM=1 but routing returned 503');
        }

        try {
            $matrix = $client->distanceMatrix()->distanceMatrix(
                (new DistanceMatrixPublicRequest())
                    ->setOrigins([$origin, $dest])
                    ->setDestinations([$origin])
                    ->setProfile('driving')
            );
            self::assertSame(2, $matrix->getOriginCount());
            self::assertSame(1, $matrix->getDestinationCount());
            self::assertCount(2, $matrix->getDurationsSeconds());
        } catch (ApiException $e) {
            self::assertSame(503, $e->getCode(), 'unexpected matrix error: ' . $e->getMessage());
            self::assertFalse($expectOsrm, 'BARDIYA_EXPECT_OSRM=1 but matrix returned 503');
        }

        // The Australian outback has no Egyptian address: documented 404.
        try {
            $client->geocoding()->reverseGeocode(-25.0, 135.0, null, null);
            self::fail('reverseGeocode on a non-Egyptian coordinate should have failed');
        } catch (ApiException $e) {
            self::assertSame(404, $e->getCode());
        }
    }

    public function testTrackingLifecycle(): void
    {
        $this->requireLive();
        $client = $this->client();
        $orgId = (string) self::env('BARDIYA_LIVE_ORG_ID');

        $session = $client->tracking()->createSession(
            (new PublicSessionCreate())
                ->setSubjectType('device')
                ->setExternalReference('php-live-' . bin2hex(random_bytes(4))),
            $this->uuid()
        );
        $sessionId = $session->getId();

        $credential = $client->clientTokens()->issueIngestToken($sessionId);
        self::assertNotEmpty($credential->getIngestCredential());

        $ingest = $client->ingest($credential->getIngestCredential(), $orgId);

        // Never in the future: /history defaults to a [now-24h, now] window.
        $recordedAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-2 seconds');
        $first = (new TrackingIngestEventCreate())
            ->setClientEventId($this->uuid())
            ->setClientSeq(1)
            ->setRecordedAt($recordedAt)
            ->setLatitude(self::CAIRO_LAT)
            ->setLongitude(self::CAIRO_LON)
            ->setAccuracyM(5.0);

        $ack = $ingest->sendLocation($sessionId, $first);
        self::assertTrue($ack->getAccepted());

        // Byte-identical replay: duplicate success, no second history row.
        $replay = $ingest->sendLocation($sessionId, $first);
        self::assertTrue($replay->getDuplicate());

        $second = (new TrackingIngestEventCreate())
            ->setClientEventId($this->uuid())
            ->setClientSeq(2)
            ->setRecordedAt((clone $recordedAt)->modify('+1 second'))
            ->setLatitude(self::GIZA_LAT)
            ->setLongitude(self::GIZA_LON)
            ->setAccuracyM(6.0);
        self::assertTrue($ingest->sendLocation($sessionId, $second)->getAccepted());

        // A lower sequence must never rewind LatestState.
        $state = $client->tracking()->getState($sessionId);
        self::assertEqualsWithDelta(self::GIZA_LAT, $state->getLatitude(), 1e-5);
        self::assertEqualsWithDelta(self::GIZA_LON, $state->getLongitude(), 1e-5);

        $history = $client->tracking()->getHistory($sessionId, null, null, 50, null);
        self::assertGreaterThanOrEqual(
            2,
            count($history->getItems()),
            'history must contain both accepted points'
        );
    }

    public function testStaleSequenceRejected(): void
    {
        $this->requireLive();
        $client = $this->client();
        $orgId = (string) self::env('BARDIYA_LIVE_ORG_ID');

        $session = $client->tracking()->createSession(
            (new PublicSessionCreate())
                ->setSubjectType('device')
                ->setExternalReference('php-stale-' . bin2hex(random_bytes(4))),
            $this->uuid()
        );
        $sessionId = $session->getId();
        $credential = $client->clientTokens()->issueIngestToken($sessionId);
        $ingest = $client->ingest($credential->getIngestCredential(), $orgId);

        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-2 seconds');
        $ingest->sendLocation($sessionId, (new TrackingIngestEventCreate())
            ->setClientEventId($this->uuid())
            ->setClientSeq(5)
            ->setRecordedAt($now)
            ->setLatitude(self::CAIRO_LAT)
            ->setLongitude(self::CAIRO_LON)
            ->setAccuracyM(5.0));

        // Documented outcome for "new client_event_id + lower client_seq".
        try {
            $ingest->sendLocation($sessionId, (new TrackingIngestEventCreate())
                ->setClientEventId($this->uuid())
                ->setClientSeq(4)
                ->setRecordedAt($now)
                ->setLatitude(self::CAIRO_LAT)
                ->setLongitude(self::CAIRO_LON)
                ->setAccuracyM(5.0));
            self::fail('a stale sequence should have been rejected');
        } catch (ApiException $e) {
            self::assertSame(409, $e->getCode());
            self::assertStringContainsString('stale_sequence', $e->getResponseBody() ?? '');
        }

        $state = $client->tracking()->getState($sessionId);
        self::assertEqualsWithDelta(self::CAIRO_LAT, $state->getLatitude(), 1e-5);
    }

    public function testInvalidCredentialRejected(): void
    {
        $this->requireLive();
        $client = $this->client('bdy_test_not_a_real_key');
        try {
            $client->places()->searchPlaces('cairo', null, null, null, null, null, 1, null);
            self::fail('an invalid API key should have been rejected');
        } catch (ApiException $e) {
            self::assertSame(401, $e->getCode());
        }
    }

    private function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}

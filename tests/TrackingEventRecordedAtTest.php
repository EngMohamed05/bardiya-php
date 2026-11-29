<?php

declare(strict_types=1);

namespace BardiyaMap\Sdk\Tests;

use BardiyaMap\Sdk\Model\TrackingIngestEventCreate;
use PHPUnit\Framework\TestCase;

/**
 * Regression: `recorded_at` must serialize as an ISO-8601 string for every
 * `DateTimeInterface`, not as `{}`.
 *
 * `ObjectSerializer::sanitizeForSerialization` formats a value only when it is
 * `instanceof \DateTime`. The generated `setRecordedAt` performed no type check,
 * so assigning a `DateTimeImmutable` — the modern, and more likely, choice —
 * stored it verbatim and produced
 *
 *     "recorded_at": {}
 *
 * which the API correctly rejects with `422 Invalid request parameters`. The
 * failure was silent on the client side: the object looked populated until it
 * was serialized.
 *
 * The setter now normalises any `DateTimeInterface` to `\DateTime`, so both
 * types serialize identically and the getter still returns the documented
 * `\DateTime`.
 */
final class TrackingEventRecordedAtTest extends TestCase
{
    private function event(\DateTimeInterface $recordedAt): TrackingIngestEventCreate
    {
        return (new TrackingIngestEventCreate())
            ->setClientEventId('11111111-1111-1111-1111-111111111111')
            ->setClientSeq(1)
            ->setRecordedAt($recordedAt)
            ->setLatitude(30.0444)
            ->setLongitude(31.2357)
            ->setAccuracyM(5.0);
    }

    public function testMutableDateTimeSerializesAsAString(): void
    {
        $event = $this->event(new \DateTime('2026-11-05T00:00:00+00:00'));
        $encoded = json_decode(json_encode($event), true);
        self::assertIsString($encoded['recorded_at']);
        self::assertStringContainsString('2026-11-05', $encoded['recorded_at']);
    }

    public function testImmutableDateTimeSerializesAsAString(): void
    {
        // The regression: this used to produce `{}`.
        $event = $this->event(new \DateTimeImmutable('2026-11-05T00:00:00+00:00'));
        $encoded = json_decode(json_encode($event), true);
        self::assertIsString(
            $encoded['recorded_at'],
            'a DateTimeImmutable must not serialize as an empty object'
        );
        self::assertStringContainsString('2026-11-05', $encoded['recorded_at']);
    }

    public function testBothTypesProduceIdenticalOutput(): void
    {
        $mutable = json_decode(json_encode($this->event(new \DateTime('2026-11-05T00:00:00+00:00'))), true);
        $immutable = json_decode(
            json_encode($this->event(new \DateTimeImmutable('2026-11-05T00:00:00+00:00'))),
            true
        );
        self::assertSame($mutable['recorded_at'], $immutable['recorded_at']);
    }

    public function testGetterStillReturnsTheDocumentedType(): void
    {
        // Backward compatibility: existing callers read back a \DateTime.
        $event = $this->event(new \DateTimeImmutable('2026-11-05T00:00:00+00:00'));
        self::assertInstanceOf(\DateTime::class, $event->getRecordedAt());
    }

    public function testCustomDateTimeInterfaceIsAccepted(): void
    {
        $custom = new class ('2026-11-05T00:00:00+00:00') extends \DateTimeImmutable {};
        $event = $this->event($custom);
        $encoded = json_decode(json_encode($event), true);
        self::assertIsString($encoded['recorded_at']);
    }

    public function testNonDateValueIsRejectedInsteadOfSilentlyCorrupting(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new TrackingIngestEventCreate())->setRecordedAt(1234567890);
    }

    public function testNullIsStillRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new TrackingIngestEventCreate())->setRecordedAt(null);
    }
}

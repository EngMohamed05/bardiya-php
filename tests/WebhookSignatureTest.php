<?php

declare(strict_types=1);

namespace BardiyaMap\Sdk\Tests;

use BardiyaMap\Sdk\WebhookSignature;
use PHPUnit\Framework\TestCase;

final class WebhookSignatureTest extends TestCase
{
    private const SECRET = 'whsec_test';
    private const TIMESTAMP = 1_767_225_600;
    private const BODY = '{"id":"evt_1"}';
    private const SIGNATURE = 'v1=45b40331de0325606dc5400202ade162460fbe48daf9401adfdcd0d7b4f35470';

    public function testDocumentedVectorVerifies(): void
    {
        self::assertTrue(WebhookSignature::verify(
            self::SECRET,
            self::TIMESTAMP,
            self::BODY,
            self::SIGNATURE,
            self::TIMESTAMP
        ));
    }

    public function testStaleTimestampIsRejected(): void
    {
        self::assertFalse(WebhookSignature::verify(
            self::SECRET,
            self::TIMESTAMP,
            self::BODY,
            self::SIGNATURE,
            self::TIMESTAMP + 301
        ));
    }

    public function testFutureTimestampBeyondSkewIsRejectedAndBoundedSkewAccepted(): void
    {
        self::assertTrue(WebhookSignature::verify(
            self::SECRET,
            self::TIMESTAMP + 30,
            '{"id":"evt_1"}',
            'v1=' . hash_hmac('sha256', (self::TIMESTAMP + 30) . '.{"id":"evt_1"}', self::SECRET),
            self::TIMESTAMP
        ));
        self::assertFalse(WebhookSignature::verify(
            self::SECRET,
            self::TIMESTAMP + 61,
            self::BODY,
            self::SIGNATURE,
            self::TIMESTAMP
        ));
    }

    public function testSharedDeterministicVectorWithArabicUtf8(): void
    {
        $secret = 'whsec_bardiya_vector_01';
        $ts = 1700000000;
        $body = '{"event":"location","city":"القاهرة","seq":42}';
        $sig = 'v1=be2fcc0309ab45de7609fbc9bd0987a6adeba49d0d89e909d2f96c0ca7a0da3d';

        self::assertTrue(WebhookSignature::verify($secret, $ts, $body, $sig, $ts));
        self::assertTrue(WebhookSignature::verify($secret, $ts, $body, $sig, $ts - 30));
        self::assertFalse(WebhookSignature::verify($secret, $ts, $body, $sig, $ts - 61));
        self::assertTrue(WebhookSignature::verify($secret, $ts, $body, $sig, $ts + 300));
        self::assertFalse(WebhookSignature::verify($secret, $ts, $body, $sig, $ts + 301));
    }

    public function testReSerialisedBodyIsRejected(): void
    {
        self::assertFalse(WebhookSignature::verify(
            self::SECRET,
            self::TIMESTAMP,
            '{"id": "evt_1"}',
            self::SIGNATURE,
            self::TIMESTAMP
        ));
    }

    public function testSignatureWithoutPrefixIsRejected(): void
    {
        self::assertFalse(WebhookSignature::verify(
            self::SECRET,
            self::TIMESTAMP,
            self::BODY,
            substr(self::SIGNATURE, 3),
            self::TIMESTAMP
        ));
    }

    public function testMalformedSignatureIsRejectedWithoutThrowing(): void
    {
        self::assertFalse(WebhookSignature::verify(self::SECRET, self::TIMESTAMP, self::BODY, 'v1=zz', self::TIMESTAMP));
        self::assertFalse(WebhookSignature::verify(self::SECRET, self::TIMESTAMP, self::BODY, '', self::TIMESTAMP));
        self::assertFalse(WebhookSignature::verify('', self::TIMESTAMP, self::BODY, self::SIGNATURE, self::TIMESTAMP));
    }
}

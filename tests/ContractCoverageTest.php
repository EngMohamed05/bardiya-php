<?php

declare(strict_types=1);

namespace BardiyaMap\Sdk\Tests;

use BardiyaMap\Sdk\BardiyaClient;
use PHPUnit\Framework\TestCase;

/**
 * Contract conformance: every published operation is reachable from PHP.
 */
final class ContractCoverageTest extends TestCase
{
    /**
     * operationId => "ApiClass::method".
     *
     * `streamSession` is implemented by hand: a generator cannot express an
     * unbounded SSE body, and the generated shape would buffer the stream.
     */
    private const OPERATIONS = [
        'sendLocationWithIngestCredential' => 'TrackingApi::sendLocationWithIngestCredential',
        'sendLocationBatchWithIngestCredential' => 'TrackingApi::sendLocationBatchWithIngestCredential',
        'directions' => 'DirectionsApi::directions',
        'distanceMatrix' => 'DistanceMatrixApi::distanceMatrix',
        'forwardGeocode' => 'GeocodingApi::forwardGeocode',
        'reverseGeocode' => 'GeocodingApi::reverseGeocode',
        'healthLive' => 'HealthApi::healthLive',
        'healthReady' => 'HealthApi::healthReady',
        'autocompletePlaces' => 'PlacesApi::autocompletePlaces',
        'searchPlaces' => 'PlacesApi::searchPlaces',
        'getPlace' => 'PlacesApi::getPlace',
        'getStyle' => 'MapsApi::getStyle',
        'getTile' => 'MapsApi::getTile',
        'listClientTokens' => 'ClientTokensApi::listClientTokens',
        'mintClientToken' => 'ClientTokensApi::mintClientToken',
        'revokeClientToken' => 'ClientTokensApi::revokeClientToken',
        'sendEvent' => 'TrackingApi::sendEvent',
        'sendFleetBatch' => 'TrackingApi::sendFleetBatch',
        'listSessions' => 'TrackingApi::listSessions',
        'createSession' => 'TrackingApi::createSession',
        'getSession' => 'TrackingApi::getSession',
        'endSession' => 'TrackingApi::endSession',
        'getHistory' => 'TrackingApi::getHistory',
        'getSessionIntegrity' => 'TrackingApi::getSessionIntegrity',
        'issueIngestToken' => 'ClientTokensApi::issueIngestToken',
        'sendLocation' => 'TrackingApi::sendLocation',
        'sendLocationBatch' => 'TrackingApi::sendLocationBatch',
        'getState' => 'TrackingApi::getState',
        'streamSession' => 'BardiyaClient::streamSession',
        'listSubscriptions' => 'SubscriptionsApi::listSubscriptions',
        'createSubscription' => 'SubscriptionsApi::createSubscription',
        'deleteSubscription' => 'SubscriptionsApi::deleteSubscription',
        'validateAddress' => 'AddressValidationApi::validateAddress',
        'listWebhooks' => 'WebhooksApi::listWebhooks',
        'createWebhook' => 'WebhooksApi::createWebhook',
        'deleteWebhook' => 'WebhooksApi::deleteWebhook',
        'getWebhook' => 'WebhooksApi::getWebhook',
        'updateWebhook' => 'WebhooksApi::updateWebhook',
        'listWebhookDeliveries' => 'WebhooksApi::listWebhookDeliveries',
        'retryWebhookDelivery' => 'WebhooksApi::retryWebhookDelivery',
    ];

    public function testEveryPublishedOperationIsReachable(): void
    {
        $baselinePath = ContractCorpus::baselinePath();
        self::assertNotNull($baselinePath, 'contract baseline not found');
        $baseline = json_decode(
            (string) file_get_contents($baselinePath),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $published = array_column($baseline['operations'], 'operation_id');
        sort($published);

        $mapped = array_keys(self::OPERATIONS);
        sort($mapped);

        self::assertCount(40, $published);
        self::assertSame($published, $mapped, 'the PHP SDK maps exactly the published operations');

        foreach (self::OPERATIONS as $operation => $target) {
            [$class, $method] = explode('::', $target, 2);
            $fqcn = $class === 'BardiyaClient'
                ? BardiyaClient::class
                : 'BardiyaMap\\Sdk\\Api\\' . $class;
            self::assertTrue(class_exists($fqcn), "$fqcn is missing");
            self::assertTrue(
                method_exists($fqcn, $method),
                "operation $operation is not reachable: $fqcn::$method does not exist"
            );
        }
    }
}

<?php

declare(strict_types=1);

namespace BardiyaMap\Sdk\Tests;

use BardiyaMap\Sdk\Model\AutocompleteResponse;
use BardiyaMap\Sdk\Model\DirectionsResponse;
use BardiyaMap\Sdk\Model\HistoryPage;
use BardiyaMap\Sdk\Model\PlaceDetails;
use BardiyaMap\Sdk\Model\PlaceSearchResponse;
use BardiyaMap\Sdk\ObjectSerializer;
use PHPUnit\Framework\TestCase;

/**
 * The shared fixtures are the cross-SDK conformance corpus. Parsing them proves
 * the generated PHP models accept the documented wire shape and keep coordinate
 * precision (PHP floats are IEEE-754 doubles).
 */
final class FixtureTest extends TestCase
{
    public function testCoordinatePrecisionSurvivesParsing(): void
    {
        $fixture = $this->fixture('maps-coordinate-precision.json');

        /** @var PlaceSearchResponse $response */
        $response = ObjectSerializer::deserialize($fixture['response']['body'], PlaceSearchResponse::class);

        $result = $response->getResults()[0];
        self::assertSame(30.044437, $result->getLatitude());
        self::assertSame(31.235701, $result->getLongitude());
        self::assertSame(0.001, $result->getDistanceM());
        self::assertSame(0.123456789, $result->getConfidence());
        self::assertSame(31.235701, $result->getCoordinate()->getLongitude());
        self::assertSame(30.044437, $result->getCoordinate()->getLatitude());
    }

    public function testPopulatedHistoryKeepsNumericEventId(): void
    {
        $fixture = $this->fixture('tracking-history-populated.json');

        /** @var HistoryPage $page */
        $page = ObjectSerializer::deserialize($fixture['response']['body'], HistoryPage::class);

        self::assertCount(2, $page->getItems());
        self::assertSame(1, $page->getItems()[0]->getEventId());
        self::assertSame(2, $page->getItems()[1]->getEventId());
        self::assertTrue($page->getHasMore());
    }

    public function testEveryMapsFixtureParsesIntoItsModel(): void
    {
        $models = [
            'maps-search-places.json' => PlaceSearchResponse::class,
            'maps-autocomplete.json' => AutocompleteResponse::class,
            'maps-place-details.json' => PlaceDetails::class,
            'maps-directions.json' => DirectionsResponse::class,
        ];

        foreach ($models as $file => $model) {
            $fixture = $this->fixture($file);
            $parsed = ObjectSerializer::deserialize($fixture['response']['body'], $model);
            self::assertNotNull($parsed, "$file did not parse into $model");
        }
    }

    public function testGeoJsonCoordinatesKeepLongitudeLatitudeOrder(): void
    {
        $fixture = $this->fixture('maps-directions.json');
        /** @var DirectionsResponse $response */
        $response = ObjectSerializer::deserialize($fixture['response']['body'], DirectionsResponse::class);

        $geometry = $response->getRoutes()[0]->getGeometry();
        $first = $geometry['coordinates'][0];

        // GeoJSON order is [longitude, latitude]; Cairo is ~31.24E, 30.04N.
        self::assertSame(31.2357, $first[0]);
        self::assertSame(30.0444, $first[1]);
    }

    private function fixture(string $name): array
    {
        $path = ContractCorpus::fixturePath($name);
        if ($path === null) {
            self::fail("fixture $name not found above " . __DIR__);
        }

        return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }

}

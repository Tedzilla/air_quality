<?php

declare(strict_types=1);

namespace AirQuality\Tests\Support;

use AirQuality\Config;
use AirQuality\Fallback\HourlySource;

/**
 * Fallback source with canned behaviour, configured per city. Each sensor id maps to either a list
 * of hourly rows or a Throwable that hourly() throws, to simulate a sensor whose download fails.
 */
final class FakeSource implements HourlySource
{
    /** @var list<string> cities sensorsNear() was asked about */
    public array $searchedCities = [];

    /**
     * @param array<string, array<string, list<array{observed_at: string, pm25: float}>|\Throwable>> $sensorsByCity
     */
    public function __construct(
        private readonly string $name,
        private readonly array $sensorsByCity = [],
        private readonly ?\Throwable $discoveryError = null,
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function sensorsNear(float $lat, float $lon, \DateTimeImmutable $activeSince): array
    {
        $city = array_search([$lat, $lon], Config::CITY_COORDINATES, true);
        $this->searchedCities[] = (string) $city;
        if ($this->discoveryError !== null) {
            throw $this->discoveryError;
        }

        return array_map(
            static fn (string $id): array => ['id' => $id, 'label' => 'fake ' . $id, 'grade' => 'low_cost'],
            array_map('strval', array_keys($this->sensorsByCity[$city] ?? []))
        );
    }

    public function hourly(string $sensorId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        foreach ($this->sensorsByCity as $sensors) {
            if (array_key_exists($sensorId, $sensors)) {
                $result = $sensors[$sensorId];
                if ($result instanceof \Throwable) {
                    throw $result;
                }

                return $result;
            }
        }

        return [];
    }
}

<?php

declare(strict_types=1);

namespace AirQuality\Tests\Unit;

use AirQuality\Tests\TestCase;

final class OutlierFilterTest extends TestCase
{
    private const HOUR = '2026-08-01T00:00:00';

    /** @param array<string, float> $valuesBySensor */
    private function seedHour(array $valuesBySensor, string $source = 'sensor_community'): void
    {
        foreach ($valuesBySensor as $sensor => $value) {
            $this->seed('Burgas', $source . ':' . $sensor, self::HOUR, 1, $value, $source, 'low_cost');
        }
    }

    /** @return list<string> */
    private function excluded(): array
    {
        return $this->database()->pdo()
            ->query('SELECT sampling_point FROM measurements WHERE excluded = 1 ORDER BY sampling_point')
            ->fetchAll(\PDO::FETCH_COLUMN);
    }

    private function flag(string $source = 'sensor_community'): int
    {
        return $this->database()->flagOutliers($this->database()->cityId('Burgas'), $source);
    }

    public function testValueFarAboveTheOtherSensorsIsExcluded(): void
    {
        $this->seedHour(['a' => 5.0, 'b' => 6.0, 'c' => 4.0, 'broken' => 120.0]);

        self::assertSame(1, $this->flag());
        self::assertSame(['sensor_community:broken'], $this->excluded());
    }

    public function testNothingIsExcludedWithFewerThanThreeSensors(): void
    {
        $this->seedHour(['a' => 5.0, 'broken' => 120.0]);

        self::assertSame(0, $this->flag());
    }

    public function testHighRatioWithSmallAbsoluteDifferenceIsKept(): void
    {
        // 4.5 is more than 3× the median (1.0) but only 3.5 µg/m³ above it.
        $this->seedHour(['a' => 1.0, 'b' => 1.0, 'c' => 4.5]);

        self::assertSame(0, $this->flag());
    }

    public function testLargeDifferenceBelowTheRatioIsKept(): void
    {
        // 50 is 30 µg/m³ above the median (20) but only 2.5×; a real local spike.
        $this->seedHour(['a' => 20.0, 'b' => 20.0, 'c' => 50.0]);

        self::assertSame(0, $this->flag());
    }

    public function testFlagsAreRecomputedOnEveryRun(): void
    {
        $this->seedHour(['a' => 5.0, 'b' => 6.0, 'c' => 120.0]);
        $this->flag();

        $this->seedHour(['c' => 7.0]);
        $this->flag();

        self::assertSame([], $this->excluded());
    }

    public function testOtherSourcesAreNotTouched(): void
    {
        $this->seedHour(['a' => 5.0, 'b' => 6.0, 'c' => 4.0], 'sensor_community');
        $this->seedHour(['x' => 200.0], 'openaq');

        $this->flag('sensor_community');

        self::assertSame([], $this->excluded());
    }
}

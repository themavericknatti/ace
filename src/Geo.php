<?php

namespace Ace;

/**
 * Geo — Geographic distance (Haversine) and coordinate helpers.
 */
class Geo
{
    public const EARTH_RADIUS_KM = 6371.0;
    public const EARTH_RADIUS_MI = 3958.8;

    /**
     * Calculate great-circle distance between two lat/lng points using Haversine formula.
     */
    public static function distance(
        float $lat1,
        float $lng1,
        float $lat2,
        float $lng2,
        string $unit = 'km'
    ): float {
        $earthRadius = strtolower($unit) === 'mi' ? self::EARTH_RADIUS_MI : self::EARTH_RADIUS_KM;

        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $earthRadius * $c;
    }

    public static function isValidCoordinates(float $lat, float $lng): bool
    {
        return $lat >= -90.0 && $lat <= 90.0 && $lng >= -180.0 && $lng <= 180.0;
    }

    /**
     * Return a simple lat/lng bounding box around a center point for fast SQL pre-filtering.
     *
     * @return array{min_lat: float, max_lat: float, min_lng: float, max_lng: float}
     */
    public static function boundingBox(float $lat, float $lng, float $radiusKm): array
    {
        $latDelta = rad2deg($radiusKm / self::EARTH_RADIUS_KM);
        $cosLat = cos(deg2rad($lat));
        $lngDelta = abs($cosLat) > 0.00001 ? rad2deg($radiusKm / self::EARTH_RADIUS_KM / $cosLat) : 180.0;

        return [
            'min_lat' => max(-90.0, $lat - $latDelta),
            'max_lat' => min(90.0, $lat + $latDelta),
            'min_lng' => max(-180.0, $lng - $lngDelta),
            'max_lng' => min(180.0, $lng + $lngDelta),
        ];
    }

    public static function isWithinRadius(
        float $lat1,
        float $lng1,
        float $lat2,
        float $lng2,
        float $radius,
        string $unit = 'km'
    ): bool {
        return self::distance($lat1, $lng1, $lat2, $lng2, $unit) <= $radius;
    }
}

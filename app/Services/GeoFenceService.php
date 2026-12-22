<?php

namespace App\Services;

use App\Models\GeoFence;

class GeoFenceService
{
    /**
     * Calculate Haversine distance in meters between two lat/lng pairs.
     */
    public function calculateDistance(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earthRadius = 6371000; // in meters

        $lat1Rad = deg2rad($lat1);
        $lon1Rad = deg2rad($lon1);
        $lat2Rad = deg2rad($lat2);
        $lon2Rad = deg2rad($lon2);

        $deltaLat = $lat2Rad - $lat1Rad;
        $deltaLon = $lon2Rad - $lon1Rad;

        $a = sin($deltaLat / 2) * sin($deltaLat / 2) +
            cos($lat1Rad) * cos($lat2Rad) *
            sin($deltaLon / 2) * sin($deltaLon / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $earthRadius * $c;
    }

    /**
     * Backward-compatible alias used by AttendanceService GPS jump detection.
     */
    public function haversineDistance(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        return $this->calculateDistance($lat1, $lon1, $lat2, $lon2);
    }

    /**
     * Check if given coordinates fall inside any active geofence.
     */
    public function evaluatePoint(float $lat, float $lng): array
    {
        $fences = GeoFence::where('is_active', true)->get();

        if ($fences->isEmpty()) {
            return [
                'inside' => true,
                'fence' => null,
                'distance' => 0,
            ];
        }

        $closestFence = null;
        $minDistance = PHP_FLOAT_MAX;
        $isInside = false;

        foreach ($fences as $fence) {
            $dist = $this->calculateDistance($lat, $lng, $fence->latitude, $fence->longitude);

            if ($dist < $minDistance) {
                $minDistance = $dist;
                $closestFence = $fence;
            }

            if ($dist <= $fence->radius) {
                $isInside = true;
                $closestFence = $fence;
                $minDistance = $dist;
                break;
            }
        }

        return [
            'inside' => $isInside,
            'fence' => $closestFence,
            'distance' => round($minDistance, 1),
        ];
    }
}

<?php

namespace App\Support;

use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use PDO;

class MapHelpers
{
    private const TYPE_ICON_KEYWORDS = [
        'flood' => ['flood', 'water'],
        'drainage' => ['drain'],
        'waste' => ['waste', 'dump', 'garbage', 'trash'],
        'noise' => ['noise'],
        'fire' => ['fire', 'hazard'],
        'light' => ['light', 'lamp'],
    ];

    /**
     * Standard MariaDB/MySQL GIS WKT: POINT(longitude latitude)
     * ST_X() represents Longitude, ST_Y() represents Latitude.
     */
    public static function pointFromLatLng(float $lat, float $lng): Expression
    {
        // If swapped by accident, normalize them
        if (abs($lat) > 90 && abs($lng) <= 90) {
            $temp = $lat;
            $lat = $lng;
            $lng = $temp;
        }

        $safeLat = max(-90.0, min(90.0, $lat));
        $safeLng = max(-180.0, min(180.0, $lng));

        // MySQL 8 needs an explicit axis order for SRID 4326; MariaDB 10.4 does not support that argument.
        $axisOrder = self::usesMariaDb() ? '' : ", 'axis-order=long-lat'";

        return DB::raw(sprintf(
            "ST_GeomFromText('POINT(%F %F)', 4326%s)",
            $safeLng,
            $safeLat,
            $axisOrder,
        ));
    }

    public static function usesMariaDb(): bool
    {
        $version = DB::connection()->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION);

        return str_contains(strtolower((string) $version), 'mariadb');
    }

    public static function latLngSelect(string $column = 'location'): Expression
    {
        // ST_Y is latitude, ST_X is longitude
        return DB::raw("ST_Y({$column}) as lat, ST_X({$column}) as lng");
    }

    /**
     * @return array{lat: float|null, lng: float|null}
     */
    public static function normalizeLatLng(mixed $lat, mixed $lng): array
    {
        if (! is_numeric($lat) || ! is_numeric($lng)) {
            return ['lat' => null, 'lng' => null];
        }

        $lat = (float) $lat;
        $lng = (float) $lng;

        // Older rows stored latitude in X. A latitude above 90 is really the longitude.
        if (abs($lat) > 90 && abs($lng) <= 90) {
            [$lat, $lng] = [$lng, $lat];
        }

        if (abs($lat) > 90 || abs($lng) > 180) {
            return ['lat' => null, 'lng' => null];
        }

        return ['lat' => $lat, 'lng' => $lng];
    }

    public static function scoreFromSeverity(?string $severity): int
    {
        return match ($severity) {
            'critical' => 92,
            'high' => 78,
            'medium' => 50,
            'low' => 22,
            default => 50,
        };
    }

    public static function priorityFromSeverity(?string $severity): string
    {
        return match ($severity) {
            'critical', 'high' => 'high',
            'low' => 'low',
            default => 'med',
        };
    }

    public static function queueStatusFromMission(?string $status): string
    {
        return match ($status) {
            'in_progress' => 'ongoing',
            'completed', 'verified' => 'done',
            default => 'seen',
        };
    }

    public static function typeIconFromText(?string ...$parts): string
    {
        $haystack = strtolower(implode(' ', array_filter($parts)));

        foreach (self::TYPE_ICON_KEYWORDS as $icon => $keywords) {
            foreach ($keywords as $keyword) {
                if (str_contains($haystack, $keyword)) {
                    return $icon;
                }
            }
        }

        return 'drainage';
    }

    public static function typeIconSqlExpression(): string
    {
        $text = DB::getDriverName() === 'mysql'
            ? "LOWER(CONCAT(COALESCE(title, ''), ' ', COALESCE(address_text, '')))"
            : "LOWER(COALESCE(title, '') || ' ' || COALESCE(address_text, ''))";
        $cases = [];

        foreach (self::TYPE_ICON_KEYWORDS as $icon => $keywords) {
            $matches = array_map(fn (string $keyword) => "{$text} LIKE '%{$keyword}%'", $keywords);
            $cases[] = 'WHEN '.implode(' OR ', $matches)." THEN '{$icon}'";
        }

        return 'CASE '.implode(' ', $cases)." ELSE 'drainage' END";
    }

    public static function activityIcon(?string $action): string
    {
        $action = strtolower((string) $action);

        return match (true) {
            str_contains($action, 'confirm') || str_contains($action, 'ai') => 'ai',
            str_contains($action, 'reject') || str_contains($action, 'merge') => 'user',
            str_contains($action, 'verif') || str_contains($action, 'complete') => 'success',
            default => 'system',
        };
    }
}
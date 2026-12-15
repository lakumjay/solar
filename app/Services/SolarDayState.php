<?php

namespace App\Services;

use Carbon\Carbon;

/**
 * Day or night comes only from the clock and real sunrise/sunset times.
 * Live power never decides it: daytime live power 0 means telemetry or
 * plant output is unavailable, not night.
 */
class SolarDayState
{
    public static function classify(Carbon $now, ?Carbon $sunrise, ?Carbon $sunset, ?Carbon $nextSunrise, float $liveKw, string $source = 'open_meteo'): array
    {
        if (! $sunrise || ! $sunset) {
            return [
                'phase' => 'unknown',
                'is_night' => false,
                'is_daytime' => false,
                'is_final' => false,
                'telemetry_unavailable' => $liveKw <= 0,
                'sunrise' => null,
                'sunset' => null,
                'next_generation_at' => null,
                'next_generation_date' => null,
                'eod_label' => 'EOD Estimate',
                'sun_times_source' => 'unavailable',
                'sun_times_is_estimate' => true,
            ];
        }

        $phase = $now->lt($sunrise) ? 'before_sunrise' : ($now->lt($sunset) ? 'daytime' : 'after_sunset');
        $isDaytime = $phase === 'daytime';
        $nextGeneration = $phase === 'before_sunrise'
            ? $sunrise->copy()
            : ($phase === 'after_sunset' ? ($nextSunrise ? $nextSunrise->copy() : $sunrise->copy()->addDay()) : null);

        return [
            'phase' => $phase,
            'is_night' => ! $isDaytime,
            'is_daytime' => $isDaytime,
            'is_final' => $phase === 'after_sunset',
            'telemetry_unavailable' => $isDaytime && $liveKw <= 0,
            'sunrise' => $sunrise->format('d M Y, h:i A'),
            'sunset' => $sunset->format('d M Y, h:i A'),
            'sunrise_time' => $sunrise->format('h:i A'),
            'sunset_time' => $sunset->format('h:i A'),
            'next_generation_at' => $nextGeneration?->format('d M Y, h:i A'),
            'next_generation_date' => $nextGeneration?->format('d M Y'),
            'next_generation_time' => $nextGeneration?->format('h:i A'),
            'eod_label' => $phase === 'after_sunset' ? "Today's Generation (Final Total)" : 'EOD Estimate',
            'sun_times_source' => $source,
            'sun_times_is_estimate' => $source !== 'open_meteo',
        ];
    }

    public static function heatLossLabel(float $pct): string
    {
        $rounded = round(abs($pct), 1);
        if ($rounded <= 0.0) {
            return '0%';
        }
        $text = rtrim(rtrim(number_format($rounded, 1, '.', ''), '0'), '.');
        return '-'.$text.'%';
    }
}

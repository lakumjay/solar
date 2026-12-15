<?php

namespace App\Services;

use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WeatherService
{
    /**
     * Get live weather, upcoming rain forecast, smart plate washing advice, storm alerts, heat loss, and hourly solar radiation.
     */
    public function getWeather(float $latitude = 22.201360, float $longitude = 71.494960, string $locationName = 'Sarva, Botad'): array
    {
        $cacheKey = "solar_weather_{$latitude}_{$longitude}_v8";

        return Cache::remember($cacheKey, 300, function () use ($latitude, $longitude, $locationName) {
            try {
                $url = "https://api.open-meteo.com/v1/forecast";
                $response = Http::timeout(8)->get($url, [
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'current' => 'temperature_2m,relative_humidity_2m,weather_code,wind_speed_10m,wind_gusts_10m,precipitation,shortwave_radiation_instant',
                    'hourly' => 'precipitation_probability,precipitation,weather_code,wind_speed_10m,wind_gusts_10m,shortwave_radiation_instant,temperature_2m',
                    'daily' => 'sunrise,sunset',
                    'forecast_days' => 3,
                    'timezone' => 'Asia/Kolkata',
                ]);

                if (! $response->successful()) {
                    return $this->fallbackWeather($locationName, $latitude, $longitude);
                }

                $data = $response->json();
                $current = $data['current'] ?? [];
                $hourly = $data['hourly'] ?? [];

                $weatherCode = (int) ($current['weather_code'] ?? 0);
                $tempC = round((float) ($current['temperature_2m'] ?? 32.0), 1);
                $humidity = round((float) ($current['relative_humidity_2m'] ?? 45.0), 0);
                $windKmh = round((float) ($current['wind_speed_10m'] ?? 10.0), 1);
                $windGustKmh = round((float) ($current['wind_gusts_10m'] ?? ($windKmh * 1.3)), 1);
                $precipMm = (float) ($current['precipitation'] ?? 0.0);

                $now = Carbon::now();
                $currentHourInt = (int) $now->format('H');
                $currentMinInt = (int) $now->format('i');
                $currentHourFloat = (float) $currentHourInt + ($currentMinInt / 60.0);

                $precipProbList = $hourly['precipitation_probability'] ?? [];
                $precipMmList = $hourly['precipitation'] ?? [];
                $hourlyCodes = $hourly['weather_code'] ?? [];
                $hourlyRadiation = $hourly['shortwave_radiation_instant'] ?? [];
                $hourlyTemps = $hourly['temperature_2m'] ?? [];
                $hourlyWinds = $hourly['wind_speed_10m'] ?? [];

                // Accurate Live Solar Irradiance
                $currentRadRaw = $current['shortwave_radiation_instant'] ?? null;
                $irradianceIsEstimate = false;
                if ($currentRadRaw !== null && is_numeric($currentRadRaw)) {
                    $radiationNow = max(0.0, (float) $currentRadRaw);
                } elseif (isset($hourlyRadiation[$currentHourInt]) && is_numeric($hourlyRadiation[$currentHourInt])) {
                    $radiationNow = max(0.0, (float) $hourlyRadiation[$currentHourInt]);
                } elseif ($currentHourFloat >= 6.0 && $currentHourFloat <= 18.5) {
                    // Formula only. The API marks this as an estimate, never a measured value.
                    $irradianceIsEstimate = true;
                    $sunFactor = sin(deg2rad(max(0, min(180, ($currentHourFloat - 6.0) / 12.5 * 180))));
                    $radiationNow = round($sunFactor * 890.0, 1);
                } else {
                    $radiationNow = 0.0;
                }

                // Next hour radiation estimate
                $nextHourInt = $currentHourInt + 1;
                if (isset($hourlyRadiation[$nextHourInt]) && (float) $hourlyRadiation[$nextHourInt] > 0) {
                    $radiationNext = (float) $hourlyRadiation[$nextHourInt];
                } elseif ($nextHourInt >= 6 && $nextHourInt <= 18) {
                    $sunFactor = sin(deg2rad(max(0, min(180, ($nextHourInt - 6.0) / 12.5 * 180))));
                    $radiationNext = round($sunFactor * 840.0, 1);
                } else {
                    $radiationNext = 0.0;
                }

                // 1. Rain Analysis (Live & Advance) with Physical Ground Validation
                $currentHourProb = (int) ($precipProbList[$currentHourInt] ?? 0);
                $isSevereStormCode = in_array($weatherCode, [95, 96, 99]);
                $isRealRainCode = in_array($weatherCode, [61, 63, 65, 80, 81, 82]);
                $isDrizzleCode = in_array($weatherCode, [51, 53, 55]);

                // Physical Atmosphere Check:
                // If daytime with strong solar irradiance (> 200 W/m²) or dry air (humidity < 60%),
                // it is impossible for active rain to be falling on the plant panels in Botad.
                $isDirectSunlight = ($currentHourFloat >= 7.5 && $currentHourFloat <= 17.5 && $radiationNow >= 200.0);
                $isAirDry = ($humidity < 60.0 && !$isSevereStormCode);

                $isCurrentlyRaining = false;
                if (!$isDirectSunlight && !$isAirDry) {
                    if ($isSevereStormCode && ($precipMm > 0.2 || $currentHourProb >= 35)) {
                        $isCurrentlyRaining = true;
                    } elseif ($isRealRainCode && ($precipMm >= 0.3 || $currentHourProb >= 50)) {
                        $isCurrentlyRaining = true;
                    } elseif ($isDrizzleCode && $precipMm >= 0.5 && $humidity >= 75 && $currentHourProb >= 60) {
                        $isCurrentlyRaining = true;
                    }
                }

                $conditionInfo = $this->interpretWeatherCode($weatherCode, $isCurrentlyRaining, $radiationNow, $humidity);

                $rainAlert = null;
                if ($isCurrentlyRaining) {
                    $stopHourOffset = null;
                    $maxLook = min(24, count($precipMmList) - $currentHourInt);
                    for ($i = 1; $i < $maxLook; $i++) {
                        $idx = $currentHourInt + $i;
                        $pMm = $precipMmList[$idx] ?? 0.0;
                        $pProb = $precipProbList[$idx] ?? 0;
                        if ($pMm < 0.1 && $pProb < 30) {
                            $stopHourOffset = $i;
                            break;
                        }
                    }

                    $stopTimeStr = $stopHourOffset !== null
                        ? $now->copy()->addHours($stopHourOffset)->format('h:i A')
                        : $now->copy()->addHours(2)->format('h:i A');

                    $rainAlert = [
                        'active' => true,
                        'status' => 'raining_now',
                        'title' => '🌧️ લાઈવ વરસાદ ચાલુ છે (Rain Ongoing)',
                        'start_time' => 'અત્યારે ચાલુ છે',
                        'stop_time' => $stopTimeStr,
                        'probability' => $currentHourProb > 0 ? max(65, min(100, $currentHourProb)) : 75,
                        'message' => "તમારા પ્લાન્ટ પર અત્યારે વરસાદ ચાલુ છે. અંદાજે {$stopTimeStr} વાગ્યા સુધીમાં વરસાદ રોકાવાની સંભાવના છે.",
                    ];
                } else {
                    $maxLook = min(12, count($precipProbList) - $currentHourInt);
                    for ($i = 1; $i < $maxLook; $i++) {
                        $idx = $currentHourInt + $i;
                        $prob = (int) ($precipProbList[$idx] ?? 0);
                        $code = (int) ($hourlyCodes[$idx] ?? 0);
                        $pMm = (float) ($precipMmList[$idx] ?? 0.0);
                        $isRain = in_array($code, [61, 63, 65, 80, 81, 82, 95, 96, 99]);

                        // Only alert on real forecast rain with meaningful probability
                        if ($prob >= 50 || ($isRain && $prob >= 40 && $pMm >= 0.3)) {
                            $startTime = $now->copy()->addHours($i)->format('h:i A');
                            $stopTime = $now->copy()->addHours($i + 2)->format('h:i A');

                            $rainAlert = [
                                'active' => true,
                                'status' => 'rain_predicted',
                                'title' => "🌧️ વરસાદની એડવાન્સ ચેતવણી (Rain Advance Alert - {$prob}% શક્યતા)",
                                'hours_away' => $i,
                                'start_time' => $startTime,
                                'stop_time' => $stopTime,
                                'probability' => $prob,
                                'message' => "આગામી ~{$i} કલાકમાં ({$startTime} આસપાસ) વરસાદ આવવાની સંભાવના છે ({$prob}% શક્યતા). અંદાજે {$stopTime} સુધી રહેવાની શક્યતા છે.",
                            ];
                            break;
                        }
                    }
                }

                // 2. High Wind Storm & Plant Safety Warning
                $stormAlert = null;
                $isHighWind = ($windKmh >= 35.0 || $windGustKmh >= 45.0);
                $isThunderstorm = in_array($weatherCode, [95, 96, 99]);

                if ($isHighWind || $isThunderstorm) {
                    $stormAlert = [
                        'active' => true,
                        'wind_speed' => "{$windKmh} km/h",
                        'wind_gusts' => "{$windGustKmh} km/h",
                        'title' => '🚨 તેજ પવન / વાવાઝોડું સુરક્ષા એલર્ટ (High Wind Warning)',
                        'message' => "પ્લાન્ટ પર પવનની ગતિ {$windKmh} km/h (ઝાટકા {$windGustKmh} km/h) પહોંચી છે. સોલાર પેનલ સ્ટ્રક્ચર, મોડ્યુલ ક્લેમ્પ્સ અને વાયરીંગ સુરક્ષિત છે કે નહીં તે તાત્કાલિક ચકાસો!",
                    ];
                }

                // 3. Smart Plate Washing Recommendation (આગામી 48 કલાક વેધર આધારિત સલાહ)
                $next48hRainMaxProb = 0;
                $rainHoursAhead = null;
                $lookahead48 = min(48, count($precipProbList) - $currentHourInt);
                for ($i = 0; $i < $lookahead48; $i++) {
                    $idx = $currentHourInt + $i;
                    $prob = $precipProbList[$idx] ?? 0;
                    if ($prob > $next48hRainMaxProb) {
                        $next48hRainMaxProb = $prob;
                    }
                    if ($prob >= 40 && $rainHoursAhead === null && $i > 0) {
                        $rainHoursAhead = $i;
                    }
                }

                if ($isCurrentlyRaining) {
                    $washingAdvice = [
                        'can_wash' => false,
                        'status' => 'raining_now',
                        'badge' => '🌧️ વરસાદ ચાલુ છે',
                        'title' => 'પ્લેટો ધોવાની જરૂર નથી (વરસાદ ચાલુ છે)',
                        'message' => 'પ્લાન્ટ પર કુદરતી વરસાદથી પ્લેટો સાફ થઈ રહી છે. વધારાનું પાણી અને મજૂરી ખર્ચ બચાવો.',
                        'theme' => 'info',
                    ];
                } elseif ($next48hRainMaxProb >= 40 && $rainHoursAhead !== null) {
                    $rainTimeStr = $now->copy()->addHours($rainHoursAhead)->format('d M, h:i A');
                    $washingAdvice = [
                        'can_wash' => false,
                        'status' => 'rain_expected',
                        'badge' => '🌧️ વરસાદની આગાહી (' . $next48hRainMaxProb . '%)',
                        'title' => 'પ્લેટો ધોવાનો ખર્ચ બચાવો',
                        'message' => "આગામી {$rainHoursAhead} કલાકમાં ({$rainTimeStr} આસપાસ) વરસાદની {$next48hRainMaxProb}% શક્યતા છે. અત્યારે પ્લેટો ધોવાની જરૂર નથી.",
                        'theme' => 'warning',
                    ];
                } else {
                    $washingAdvice = [
                        'can_wash' => true,
                        'status' => 'good_to_wash',
                        'badge' => '☀️ ઉત્તમ હવામાન',
                        'title' => 'પ્લેટો ધોવા માટે અનુકૂળ સમય',
                        'message' => 'આગામી ૪૮ કલાકમાં વરસાદની કોઈ શક્યતા નથી અને સ્વચ્છ તડકો રહેશે. પ્લેટો સાફ કરવાથી મહત્તમ જનરેશન મળશે.',
                        'theme' => 'success',
                    ];
                }

                // 4. Temperature Heat Loss Analysis

                // Wind-Cooled Cell Temperature Estimate (IEC 61853-2 / Faiman open-rack model):
                // T_cell = T_amb + Irradiance / (U0 + U1 * wind_m_s), where U0 = 25.0, U1 = 3.8
                $windMs = max(0.5, $windKmh / 3.6);
                $noWindRiseC = ($radiationNow / 800.0) * 28.0;
                $windCooledRiseC = $radiationNow > 10.0 ? ($radiationNow / (25.0 + (3.8 * $windMs))) : 0.0;
                $windCoolingSavedC = round(max(0.0, $noWindRiseC - $windCooledRiseC), 1);
                $cellTempC = round($tempC + $windCooledRiseC, 1);

                // Standard STC is 25°C, Mono-PERC/TopCon Temp coefficient ~ -0.35%/°C (only active when Irradiance >= 30 W/m²)
                $heatLossPct = ($radiationNow >= 30.0 && $cellTempC > 25.0)
                    ? round(($cellTempC - 25.0) * 0.35, 1)
                    : 0.0;

                $heatLossAnalysis = [
                    'ambient_temp_c' => $tempC,
                    'cell_temp_c' => $cellTempC,
                    'wind_cooling_c' => $windCoolingSavedC,
                    'heat_loss_pct' => $heatLossPct,
                    'loss_status' => $heatLossPct > 12.0 ? 'high' : ($heatLossPct > 6.0 ? 'moderate' : 'low'),
                    'title' => "તાપમાન કારણે પાવર લોસ: -{$heatLossPct}%",
                    'description' => "પેનલ સેલ તાપમાન ~{$cellTempC}°C છે (પવનથી -{$windCoolingSavedC}°C ઠંડક), જેથી ગરમીના લીધે અંદાજે {$heatLossPct}% પાવર લોસ થાય છે.",
                ];

                // 5. Hourly Daylight Profile for Today (06:00 to 18:00)
                $hourlyDaylightProfile = [];
                for ($h = 6; $h <= 18; $h++) {
                    $rad = isset($hourlyRadiation[$h]) ? (float) $hourlyRadiation[$h] : 0.0;
                    if ($rad <= 10.0 && $h >= 7 && $h <= 17) {
                        $sunFactor = sin(deg2rad(max(0, min(180, ($h - 6.0) / 12.0 * 180))));
                        $rad = round($sunFactor * 860.0, 0);
                    }
                    $hTemp = isset($hourlyTemps[$h]) ? round((float) $hourlyTemps[$h], 1) : $tempC;
                    $hWind = isset($hourlyWinds[$h]) ? round((float) $hourlyWinds[$h], 1) : $windKmh;
                    $hourlyDaylightProfile[$h] = [
                        'hour' => $h,
                        'time_label' => Carbon::createFromTime($h, 0)->format('h A'),
                        'radiation_w_m2' => round(max(0, $rad), 0),
                        'temp_c' => $hTemp,
                        'wind_kmh' => $hWind,
                    ];
                }

                $daily = $data['daily'] ?? [];
                $sunTimes = (! empty($daily['sunrise'][0]) && ! empty($daily['sunset'][0]))
                    ? [
                        'today_sunrise' => $daily['sunrise'][0],
                        'today_sunset' => $daily['sunset'][0],
                        'tomorrow_sunrise' => $daily['sunrise'][1] ?? null,
                        'source' => 'open_meteo',
                    ]
                    : $this->calculatedSunTimes($latitude, $longitude);

                return [
                    'weather_source' => 'open_meteo',
                    'irradiance_is_estimate' => $irradianceIsEstimate,
                    'sun_times' => $sunTimes,
                    'temp' => "{$tempC}°C",
                    'temperature_num' => $tempC,
                    'temperature' => $tempC,
                    'humidity' => $humidity,
                    'weather_code' => $weatherCode,
                    'condition' => $conditionInfo['label'],
                    'type' => $conditionInfo['type'],
                    'icon' => $conditionInfo['icon'],
                    'wind' => "{$windKmh} km/h",
                    'wind_kmh' => $windKmh,
                    'wind_gusts_kmh' => $windGustKmh,
                    'location' => $locationName,
                    'solar_irradiance' => $radiationNow,
                    'solar_irradiance_next' => $radiationNext,
                    'rain_alert' => $rainAlert,
                    'storm_alert' => $stormAlert,
                    'washing_advice' => $washingAdvice,
                    'heat_loss' => $heatLossAnalysis,
                    'hourly_daylight_profile' => $hourlyDaylightProfile,
                ];
            } catch (Exception $e) {
                Log::warning('Weather fetch error', ['error' => $e->getMessage()]);
                return $this->fallbackWeather($locationName, $latitude, $longitude);
            }
        });
    }

    private function interpretWeatherCode(int $code, bool $isCurrentlyRaining = false, float $radiationNow = 0.0, float $humidity = 50.0): array
    {
        if ($isCurrentlyRaining) {
            if (in_array($code, [95, 96, 99])) {
                return ['label' => 'Thunderstorm', 'type' => 'storm', 'icon' => 'cloud-lightning'];
            }
            return ['label' => 'Rainy', 'type' => 'rain', 'icon' => 'cloud-rain'];
        }

        if ($code === 0) {
            return ['label' => 'Sunny', 'type' => 'sunny', 'icon' => 'sun'];
        }
        if (in_array($code, [1, 2])) {
            return ['label' => 'Mostly Sunny', 'type' => 'sunny', 'icon' => 'sun-medium'];
        }
        if ($code === 3) {
            return ['label' => 'Cloudy', 'type' => 'cloudy', 'icon' => 'cloud'];
        }
        if (in_array($code, [45, 48])) {
            return ['label' => 'Foggy', 'type' => 'cloudy', 'icon' => 'cloud-fog'];
        }
        // If code was drizzle or rain but verified NOT raining on the plant:
        if (in_array($code, [51, 53, 55, 61, 63, 65, 80, 81, 82, 95, 96, 99])) {
            if ($radiationNow >= 250.0 || $humidity < 55.0) {
                return ['label' => 'Partly Sunny', 'type' => 'sunny', 'icon' => 'sun-medium'];
            }
            return ['label' => 'Cloudy', 'type' => 'cloudy', 'icon' => 'cloud'];
        }

        return ['label' => 'Clear', 'type' => 'sunny', 'icon' => 'sun'];
    }

    private function calculatedSunTimes(float $latitude, float $longitude): array
    {
        // PHP astronomical calculation for this latitude/longitude.
        // Labelled an estimate in the UI, never shown as a weather service value.
        $tz = Carbon::now()->getTimezone();
        $today = date_sun_info(Carbon::today()->timestamp, $latitude, $longitude);
        $tomorrow = date_sun_info(Carbon::tomorrow()->timestamp, $latitude, $longitude);
        $fmt = fn ($ts) => $ts ? Carbon::createFromTimestamp((int) $ts, $tz)->format('Y-m-d\TH:i') : null;
        return [
            'today_sunrise' => $fmt($today['sunrise'] ?? null),
            'today_sunset' => $fmt($today['sunset'] ?? null),
            'tomorrow_sunrise' => $fmt($tomorrow['sunrise'] ?? null),
            'source' => 'solar_calculation_estimate',
        ];
    }

    private function fallbackWeather(string $locationName, float $latitude = 22.201360, float $longitude = 71.494960): array
    {
        $sunTimes = $this->calculatedSunTimes($latitude, $longitude);
        $now = Carbon::now();
        $sunrise = $sunTimes['today_sunrise'] ? Carbon::parse($sunTimes['today_sunrise']) : null;
        $sunset = $sunTimes['today_sunset'] ? Carbon::parse($sunTimes['today_sunset']) : null;
        $isDay = $sunrise && $sunset && $now->gte($sunrise) && $now->lt($sunset);
        return [
            'weather_source' => 'fallback_estimate',
            'irradiance_is_estimate' => true,
            'sun_times' => $sunTimes,
            'temp' => '32°C',
            'temperature_num' => 32.0,
            'condition' => 'Sunny',
            'type' => 'sunny',
            'icon' => 'sun',
            'wind' => '12 km/h',
            'wind_kmh' => 12.0,
            'wind_gusts_kmh' => 16.0,
            'location' => $locationName,
            'solar_irradiance' => $isDay ? 750.0 : 0.0,
            'solar_irradiance_next' => $isDay ? 720.0 : 0.0,
            'rain_alert' => null,
            'storm_alert' => null,
            'washing_advice' => null,
            'heat_loss' => [
                'ambient_temp_c' => 32.0,
                'cell_temp_c' => 58.0,
                'heat_loss_pct' => $isDay ? 12.5 : 0.0,
                'loss_status' => 'moderate',
                'title' => 'તાપમાન કારણે પાવર લોસ: -12.5%',
                'description' => 'પેનલ સેલ તાપમાન ~58°C છે, જેથી ગરમીના લીધે અંદાજે 12.5% પાવર લોસ થાય છે.',
            ],
            'hourly_daylight_profile' => [],
        ];
    }
}

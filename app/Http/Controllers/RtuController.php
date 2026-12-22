<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * RTU Portal (Digital Reach) live data proxy.
 *
 * Backend auto-login: credentials live only in server .env (config/rtu.php).
 * The browser never receives the password. Session cookies from the portal
 * are cached encrypted on the server and reused; a fresh login happens
 * only when the cached session stops working.
 *
 * Portal quirks verified 2026-12-21: HTTP/1.1 chunked responses get cut,
 * HTTP/1.0 works. Login is POST /login (multipart: _token, username,
 * password) returning JSON {status, redirect_url}. Live data is
 * GET /dashboard/live/data?plantId=..&manufactureId=..
 */
class RtuController extends Controller
{
    public function live(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! in_array($user->role, ['super_admin', 'company_admin'], true)) {
            return response()->json(['message' => 'RTU data sirf admin ke liye hai.'], 403);
        }

        $companies = [];
        $totalMw = 0.0;
        $liveCount = 0;

        foreach (config('rtu.companies', []) as $company) {
            $row = [
                'key' => $company['key'],
                'name' => $company['name'],
                'configured' => (! empty($company['username']) && ! empty($company['password']) && ! empty($company['plant_id'])) || $this->pushedData($company['key']) !== null,
                'live' => false,
                'power_mw' => null,
                'today_generation_mwh' => null,
                'export_total_mwh' => null,
                'import_total_mwh' => null,
                'today_consumption_mwh' => null,
                'hourly_generation' => [],
                'voltage_kv' => null,
                'frequency_hz' => null,
                'current_a' => null,
                'ghi' => null,
                'last_reading' => null,
                'error' => null,
                'pushed_at' => null,
                'history' => [],
            ];

            if ($row['configured']) {
                $pushedFresh = $this->pushedData($company['key']);
                if ($pushedFresh && (time() - (int) ($pushedFresh['pushed_ts'] ?? 0)) < 1800) {
                    $row['live'] = true;
                    $row['power_mw'] = isset($pushedFresh['power_mw']) ? round((float) $pushedFresh['power_mw'], 3) : null;
                    $row['today_generation_mwh'] = isset($pushedFresh['today_generation_mwh']) ? round((float) $pushedFresh['today_generation_mwh'], 2) : null;
                    $row['export_total_mwh'] = isset($pushedFresh['export_total_mwh']) ? round((float) $pushedFresh['export_total_mwh'], 2) : null;
                    $row['import_total_mwh'] = isset($pushedFresh['import_total_mwh']) ? round((float) $pushedFresh['import_total_mwh'], 2) : null;
                    $row['today_consumption_mwh'] = isset($pushedFresh['today_consumption_mwh']) ? round((float) $pushedFresh['today_consumption_mwh'], 2) : null;
                    $row['hourly_generation'] = $this->cleanHourly($pushedFresh['hourly_generation'] ?? []);
                    $row['voltage_kv'] = isset($pushedFresh['voltage_kv']) ? round((float) $pushedFresh['voltage_kv'], 2) : null;
                    $row['frequency_hz'] = isset($pushedFresh['frequency_hz']) ? round((float) $pushedFresh['frequency_hz'], 2) : null;
                    $row['current_a'] = isset($pushedFresh['current_a']) ? round((float) $pushedFresh['current_a'], 1) : null;
                    $row['ghi'] = isset($pushedFresh['ghi']) ? round((float) $pushedFresh['ghi']) : null;
                    $row['last_reading'] = $this->to12Hour($pushedFresh['last_reading'] ?? null);
                    $row['pushed_at'] = $pushedFresh['pushed_at'] ?? null;
                    if ($row['power_mw'] !== null) { $totalMw += $row['power_mw']; $liveCount++; }
                } else try {
                    if (empty($company['username']) || empty($company['password'])) {
                        throw new \RuntimeException('relay only');
                    }
                    $data = $this->fetchLive($company);
                    $values = [];
                    foreach ($data['data'] ?? [] as $item) {
                        if (isset($item['key'])) {
                            $values[$item['key']] = $item['value'] ?? null;
                        }
                    }
                    $row['live'] = true;
                    $row['power_mw'] = isset($values['kw_total']) ? round((float) $values['kw_total'], 3) : null;
                    $row['today_generation_mwh'] = isset($data['exp_emp']['energy_generation'])
                        ? round((float) $data['exp_emp']['energy_generation'], 2) : null;
                    $row['voltage_kv'] = isset($values['vr']) ? round((float) $values['vr'], 2) : null;
                    $row['frequency_hz'] = isset($values['freq']) ? round((float) $values['freq'], 2) : null;
                    $row['current_a'] = isset($values['ir']) ? round((float) $values['ir'], 1) : null;
                    $row['ghi'] = isset($values['ghi']) ? round((float) $values['ghi']) : null;
                    $row['last_reading'] = $this->to12Hour($data['pc_time'] ?? null);
                    if ($row['power_mw'] !== null) {
                        $totalMw += $row['power_mw'];
                        $liveCount++;
                    }
                } catch (\Throwable $e) {
                    $pushed = $this->pushedData($company['key']);
                    if ($pushed && (time() - (int) ($pushed['pushed_ts'] ?? 0)) < 1800) {
                        $row['live'] = true;
                        $row['power_mw'] = isset($pushed['power_mw']) ? round((float) $pushed['power_mw'], 3) : null;
                        $row['today_generation_mwh'] = isset($pushed['today_generation_mwh']) ? round((float) $pushed['today_generation_mwh'], 2) : null;
                        $row['export_total_mwh'] = isset($pushed['export_total_mwh']) ? round((float) $pushed['export_total_mwh'], 2) : null;
                        $row['import_total_mwh'] = isset($pushed['import_total_mwh']) ? round((float) $pushed['import_total_mwh'], 2) : null;
                        $row['today_consumption_mwh'] = isset($pushed['today_consumption_mwh']) ? round((float) $pushed['today_consumption_mwh'], 2) : null;
                        $row['hourly_generation'] = $this->cleanHourly($pushed['hourly_generation'] ?? []);
                        $row['voltage_kv'] = isset($pushed['voltage_kv']) ? round((float) $pushed['voltage_kv'], 2) : null;
                        $row['frequency_hz'] = isset($pushed['frequency_hz']) ? round((float) $pushed['frequency_hz'], 2) : null;
                        $row['current_a'] = isset($pushed['current_a']) ? round((float) $pushed['current_a'], 1) : null;
                        $row['ghi'] = isset($pushed['ghi']) ? round((float) $pushed['ghi']) : null;
                        $row['last_reading'] = $this->to12Hour($pushed['last_reading'] ?? null);
                        if ($row['power_mw'] !== null) {
                            $totalMw += $row['power_mw'];
                            $liveCount++;
                        }
                    } else {
                        $row['error'] = 'RTU portal se live data nahi mila.';
                    }
                }
            }

            $row['history'] = $this->historyData($company['key']);
            $companies[] = $row;
        }

        return response()->json([
            'portal_url' => config('rtu.portal_url').'/dashboard',
            'companies' => $companies,
            'total_power_mw' => $liveCount ? round($totalMw, 3) : null,
            'live_companies' => $liveCount,
            'checked_at' => now('Asia/Kolkata')->format('d-m-Y h:i:s A'),
        ]);
    }

    private function fetchLive(array $company): array
    {
        $base = rtrim(config('rtu.portal_url'), '/');
        $url = $base.'/dashboard/live/data?plantId='.urlencode($company['plant_id'])
            .'&manufactureId='.urlencode($company['manufacture_id'] ?? '1');

        $cookies = $this->cachedCookies($company['key']);
        if ($cookies) {
            $body = $this->httpGet($url, $cookies);
            $json = json_decode($body, true);
            if (is_array($json) && isset($json['data'])) {
                return $json;
            }
        }

        // Fresh auto-login on the backend.
        $jar = tempnam(sys_get_temp_dir(), 'rtu');
        try {
            $loginPage = $this->curl($base.'/', ['cookieJar' => $jar]);
            if (! preg_match('/name="_token" value="([^"]+)"/', $loginPage, $m)) {
                throw new \RuntimeException('RTU login page nahi khula.');
            }
            $response = $this->curl($base.'/login', [
                'cookieJar' => $jar,
                'post' => [
                    '_token' => $m[1],
                    'username' => $company['username'],
                    'password' => $company['password'],
                ],
            ]);
            $login = json_decode($response, true);
            if (! ($login['status'] ?? false) && ! str_contains($response, 'Login successful')) {
                throw new \RuntimeException('RTU login fail.');
            }
            $cookieHeader = $this->cookieHeaderFromJar($jar);
            if ($cookieHeader) {
                Cache::put('rtu_cookies_'.$company['key'], Crypt::encryptString($cookieHeader), now()->addMinutes(25));
            }
            $body = $this->httpGet($url, $cookieHeader);
            $json = json_decode($body, true);
            if (! is_array($json) || ! isset($json['data'])) {
                throw new \RuntimeException('RTU live data khaali aaya.');
            }

            return $json;
        } finally {
            @unlink($jar);
        }
    }

    private function cachedCookies(string $key): ?string
    {
        try {
            $stored = Cache::get('rtu_cookies_'.$key);

            return $stored ? Crypt::decryptString($stored) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function httpGet(string $url, ?string $cookieHeader): string
    {
        return $this->curl($url, ['cookieHeader' => $cookieHeader]);
    }

    private function curl(string $url, array $options = []): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_0, // portal cuts HTTP/1.1 chunked replies
            CURLOPT_TIMEOUT => 25,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['X-Requested-With: XMLHttpRequest'],
        ]);
        if (! empty($options['cookieJar'])) {
            curl_setopt($ch, CURLOPT_COOKIEJAR, $options['cookieJar']);
            curl_setopt($ch, CURLOPT_COOKIEFILE, $options['cookieJar']);
        }
        if (! empty($options['cookieHeader'])) {
            curl_setopt($ch, CURLOPT_COOKIE, $options['cookieHeader']);
        }
        if (! empty($options['post'])) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $options['post']); // multipart, like portal form
        }
        $body = curl_exec($ch);
        $error = curl_error($ch);
        curl_close($ch);
        if ($body === false || $body === '') {
            throw new \RuntimeException('RTU portal reachable nahi: '.$error);
        }

        return $body;
    }

    private function cookieHeaderFromJar(string $jar): ?string
    {
        if (! is_file($jar)) {
            return null;
        }
        $pairs = [];
        foreach (file($jar) as $line) {
            if (str_starts_with($line, '#') || trim($line) === '') {
                continue;
            }
            $parts = explode("\t", trim($line));
            if (count($parts) >= 7) {
                $pairs[] = $parts[5].'='.$parts[6];
            }
        }

        return $pairs ? implode('; ', $pairs) : null;
    }

    /**
     * Relay push: live hosting outbound port 82 band hai (verified
     * 2026-12-21, portquiz.net:82 bhi refused), isliye RTU data ek relay
     * (GitHub Actions, har 5 minute) portal se laakar yahan bhejta hai.
     * Secret check ke bina kuch store nahi hota. Password yahan kabhi
     * nahi aata, sirf live values aati hain.
     */
    public function push(Request $request): JsonResponse
    {
        if (! hash_equals('solarflow_auto_deploy_2026', (string) $request->input('secret', ''))) {
            return response()->json(['ok' => false], 403);
        }
        $key = (string) $request->input('company', '');
        $known = collect(config('rtu.companies', []))->pluck('key')->all();
        if (! in_array($key, $known, true)) {
            return response()->json(['ok' => false, 'message' => 'unknown company'], 422);
        }
        $payload = [
            'power_mw' => $request->input('power_mw'),
            'today_generation_mwh' => $request->input('today_generation_mwh'),
            'export_total_mwh' => $request->input('export_total_mwh'),
            'import_total_mwh' => $request->input('import_total_mwh'),
            'today_consumption_mwh' => $request->input('today_consumption_mwh'),
            'hourly_generation' => $this->cleanHourly($request->input('hourly_generation', [])),
            'voltage_kv' => $request->input('voltage_kv'),
            'frequency_hz' => $request->input('frequency_hz'),
            'current_a' => $request->input('current_a'),
            'ghi' => $request->input('ghi'),
            'last_reading' => $request->input('last_reading'),
            'pushed_at' => now('Asia/Kolkata')->format('d-m-Y h:i:s A'),
            'pushed_ts' => time(),
        ];
        $dir = storage_path('app/rtu');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($dir.'/'.$key.'.json', json_encode($payload));
        $histFile = $dir.'/'.$key.'-history.json';
        $hist = is_file($histFile) ? (json_decode((string) file_get_contents($histFile), true) ?: []) : [];
        $today = now('Asia/Kolkata')->format('Y-m-d');
        $hist = array_values(array_filter($hist, fn ($h) => ($h['date'] ?? '') === $today));
        $last = end($hist);
        if (! $last || ($last['reading'] ?? null) !== $payload['last_reading'] || (time() - (int) ($last['ts'] ?? 0)) >= 20) {
            $hist[] = ['date' => $today, 'ts' => time(), 'time' => now('Asia/Kolkata')->format('h:i A'), 'reading' => $payload['last_reading'], 'power_mw' => $payload['power_mw'], 'today_generation_mwh' => $payload['today_generation_mwh']];
            $hist = array_slice($hist, -2000);
            file_put_contents($histFile, json_encode($hist));
        }

        return response()->json(['ok' => true, 'company' => $key, 'stored' => $payload]);
    }

    /** Hourly bars: sirf hour 0-23 aur numeric MWh, 2 decimal exact. */
    private function cleanHourly($hourly): array
    {
        if (! is_array($hourly)) {
            return [];
        }
        $out = [];
        foreach ($hourly as $item) {
            if (! is_array($item) || ! isset($item['hour']) || ! isset($item['mwh']) || ! is_numeric($item['mwh'])) {
                continue;
            }
            $hour = (int) $item['hour'];
            if ($hour < 0 || $hour > 23) {
                continue;
            }
            $out[$hour] = ['hour' => $hour, 'mwh' => round((float) $item['mwh'], 2)];
        }
        ksort($out);

        return array_values($out);
    }

    private function historyData(string $key): array
    {
        $file = storage_path('app/rtu/'.$key.'-history.json');
        if (! is_file($file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (! is_array($data)) {
            return [];
        }
        $today = now('Asia/Kolkata')->format('Y-m-d');

        return array_values(array_filter($data, fn ($h) => ($h['date'] ?? '') === $today && isset($h['power_mw'])));
    }

    private function pushedData(string $key): ?array
    {
        $file = storage_path('app/rtu/'.$key.'.json');
        if (! is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? $data : null;
    }

    /** Portal time 24-hour me aata hai, Jay order: app me hamesha 12-hour AM/PM. */
    private function to12Hour(?string $value): ?string
    {
        if (! $value || preg_match('/\b(AM|PM)\b/i', $value)) {
            return $value;
        }
        foreach (['Y-m-d H:i:s', 'd-m-Y H:i:s', 'Y-m-d H:i', 'd-m-Y H:i'] as $format) {
            try {
                $dt = \Carbon\Carbon::createFromFormat($format, trim($value), 'Asia/Kolkata');
                if ($dt) {
                    return $dt->format('d-m-Y h:i:s A');
                }
            } catch (\Throwable $e) {
                continue;
            }
        }

        return $value;
    }
}

<?php

declare(strict_types=1);

require __DIR__ . '/../src/Settings.php';
require __DIR__ . '/../src/EnergyStore.php';
require __DIR__ . '/../src/DayNight.php';

$config = require __DIR__ . '/../src/config.php';

header('Cache-Control: no-store');

$output = function (array $data, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    exit;
};
$readState = fn () => json_decode((string) @file_get_contents($config['state_file']), true);
$store = fn () => new EnergyStore($config['db_file'], $config['demand_minutes'] * 60);

// Historical statistics use an explicitly supplied current reference, not historical limits.
if (isset($_GET['statistics'])) {
    try {
        $dates = [];
        foreach (['from', 'to'] as $name) {
            $value = $_GET[$name] ?? null;
            if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
                throw new InvalidArgumentException("Invalid $name date; expected YYYY-MM-DD");
            }
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if (!$date || $date->format('Y-m-d') !== $value) {
                throw new InvalidArgumentException("Invalid $name date; expected YYYY-MM-DD");
            }
            $dates[] = $date;
        }
        if ($dates[0] > $dates[1] || $dates[0]->diff($dates[1])->days >= 366) {
            throw new InvalidArgumentException('Date range must be chronological and at most 366 days inclusive');
        }
        $max = $_GET['max_kw'] ?? null;
        if (!is_string($max) || !is_numeric($max) || !is_finite((float) $max) || (float) $max <= 0) {
            throw new InvalidArgumentException('max_kw must be a finite positive number');
        }
        $output($store()->statistics($dates[0], $dates[1], (float) $max, time()));
    } catch (InvalidArgumentException $e) {
        $output(['error' => $e->getMessage()], 400);
    }
}

// Historia: /api.php?history&seconds=300&keys=a,b
if (isset($_GET['history'])) {
    $history = json_decode((string) @file_get_contents(dirname($config['state_file']) . '/history.json'), true) ?: ['t' => [], 'v' => []];
    $since = round(microtime(true) * 1000) - 1000 * min(Settings::MAX_WINDOW, max(10, (int) ($_GET['seconds'] ?? 300)));
    $from = 0;
    while ($from < count($history['t']) && $history['t'][$from] < $since) {
        $from++;
    }
    $keys = isset($_GET['keys']) ? explode(',', $_GET['keys']) : array_keys($history['v']);
    $values = [];
    foreach ($keys as $key) {
        if (isset($history['v'][$key])) {
            $values[$key] = array_slice($history['v'][$key], $from);
        }
    }
    $output(['t' => array_slice($history['t'], $from), 'v' => (object) $values]);
}

// Raport energii: /api.php?report=day|month|year&date=2026-11-19|2026-11|2026[&format=csv]
if (isset($_GET['report'])) {
    try {
        $state = $readState();
        $live = $state['demand']['live_row'] ?? null;
        $energy = $store();
        $report = $energy->report((string) $_GET['report'], (string) ($_GET['date'] ?? ''), $live);
        if ($report['kind'] === 'day') {
            $liveAt = isset($state['updated_at']) ? (int) floor($state['updated_at'] / 1000) : null;
            $report['day_night'] = DayNight::report($energy, date('Y-m-d', $report['from']), $live, $liveAt, time());
        }
    } catch (Throwable $e) {
        $output(['error' => $e->getMessage()], 400);
    }
    if (($_GET['format'] ?? '') === 'csv') {
        $num = fn ($v, $d = 3) => $v === null ? '' : number_format((float) $v, $d, ',', '');
        header('Content-Type: text/csv; charset=utf-8');
        header("Content-Disposition: attachment; filename=\"energia-{$report['kind']}-{$report['date']}.csv\"");
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // BOM – Excel poprawnie czyta polskie znaki
        $day = $report['kind'] === 'day';
        fputcsv($out, array_merge(['Okres', 'Pobrana czynna [kWh]', 'Oddana czynna [kWh]', 'Pobrana bierna [kvarh]', 'Oddana bierna [kvarh]', 'Szczyt mocy [W]', 'Szczyt – czas'],
            $day ? ['Średnia moc [W]', 'Min [W]', 'Max [W]', 'Średnia L1 [W]', 'Średnia L2 [W]', 'Średnia L3 [W]'] : []), ';');
        foreach ($report['buckets'] as $b) {
            fputcsv($out, array_merge(
                [$day ? date('Y-m-d H:i', $b['key']) : $b['key'], $num($b['e_imp']), $num($b['e_exp']), $num($b['q_imp']), $num($b['q_exp']),
                    $num($b['peak'], 0), $b['peak_ts'] ? date('Y-m-d H:i', $b['peak_ts']) : ''],
                $day ? array_map(fn ($c) => $num($b[$c] ?? null, 0), ['p_avg', 'p_min', 'p_max', 'p1_avg', 'p2_avg', 'p3_avg']) : [],
            ), ';');
        }
        exit;
    }
    $output($report);
}

// Zdarzenia (alarmy, powiadomienia): /api.php?events&from=<unix>&to=<unix>&limit=100
if (isset($_GET['events'])) {
    $to = (int) ($_GET['to'] ?? time() + 1);
    $from = (int) ($_GET['from'] ?? $to - 30 * 86400);
    $output(['events' => $store()->events($from, $to, min(1000, max(1, (int) ($_GET['limit'] ?? 100))))]);
}

$state = $readState();
if (!$state) {
    $output(['ok' => false, 'error' => 'Brak danych z pollera'], 503);
}
$keys = ['morning_actual_kwh', 'day_actual_kwh', 'evening_forecast_kwh', 'evening_actual_kwh', 'deviation_percent'];
$cacheFile = dirname($config['state_file']) . '/day-night-cache.json';
$cacheKey = date('Y-m-d') . ':' . ($state['day_night_snapshot_key'] ?? '');
$cache = json_decode((string) @file_get_contents($cacheFile), true);
$now = time();
if (!is_array($cache) || ($cache['key'] ?? null) !== $cacheKey || $now < ($cache['checked_at'] ?? 0)
    || $now - ($cache['checked_at'] ?? 0) >= 10) {
    $lock = @fopen($cacheFile . '.lock', 'c');
    if ($lock && flock($lock, LOCK_EX | LOCK_NB)) {
        $latest = json_decode((string) @file_get_contents($cacheFile), true);
        if (is_array($latest) && ($latest['key'] ?? null) === $cacheKey
            && $now >= ($latest['checked_at'] ?? 0) && $now - ($latest['checked_at'] ?? 0) < 10) {
            $cache = $latest;
        } else {
            try {
                $liveAt = isset($state['updated_at']) ? (int) floor($state['updated_at'] / 1000) : null;
                $report = DayNight::report($store(), date('Y-m-d', $now), $state['demand']['live_row'] ?? null, $liveAt, $now);
                $cache = ['key' => $cacheKey, 'checked_at' => $now, 'as_of' => $report['as_of'] ?? null,
                    'available' => $report['available'], 'stale' => false, 'warnings' => $report['warnings'],
                    'values' => array_replace(array_fill_keys($keys, null), array_intersect_key($report, array_flip($keys)))];
            } catch (Throwable $e) {
                $previous = is_array($latest) && ($latest['key'] ?? null) === $cacheKey ? $latest : [];
                $cache = ['key' => $cacheKey, 'checked_at' => $now, 'as_of' => $previous['as_of'] ?? null,
                    'available' => false, 'stale' => true, 'warnings' => ['day_night_calculation_failed'],
                    'error' => $e->getMessage(), 'values' => $previous['values'] ?? array_fill_keys($keys, null)];
            }
            $tmp = $cacheFile . '.' . getmypid() . '.tmp';
            if (@file_put_contents($tmp, json_encode($cache, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR)) !== false) {
                @rename($tmp, $cacheFile);
            }
        }
        flock($lock, LOCK_UN);
    }
    if ($lock) {
        fclose($lock);
    }
}
if (!is_array($cache) || ($cache['key'] ?? null) !== $cacheKey) {
    $cache = ['available' => false, 'stale' => true, 'as_of' => null, 'warnings' => ['day_night_refresh_pending'],
        'values' => array_fill_keys($keys, null)];
}
$cache['stale'] = ($cache['stale'] ?? false) || !$state['ok'] || $now - ($cache['checked_at'] ?? 0) >= 10;
if (is_array($state['values'] ?? null)) {
    $state['values'] = array_replace($state['values'], $cache['values']);
}
$state['day_night'] = array_diff_key($cache, array_flip(['key', 'values']));
unset($state['day_night_snapshot_key']);
$state['server_time'] = (int) round(microtime(true) * 1000);
unset($state['demand']['live_row']);

// Bez metadanych rejestrów: /api.php?values
if (isset($_GET['values'])) {
    $output(['ok' => $state['ok'], 'updated_at' => $state['updated_at'], 'interval' => $state['interval'],
        'read_ms' => $state['read_ms'], 'error' => $state['error'], 'meter' => $state['meter'], 'values' => $state['values'], 'day_night' => $state['day_night']]);
}

try {
    $state['settings'] = Settings::public(Settings::load());
} catch (Throwable $e) {
    $state['settings'] = Settings::public(Settings::defaults());
    $state['settings_error'] = $e->getMessage();
}

$output($state);

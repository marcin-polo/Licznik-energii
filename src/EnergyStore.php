<?php

declare(strict_types=1);

/**
 * Baza SQLite: okresy rozliczeniowe (domyślnie 15 min) ze średnią mocą
 * i stanami liczników energii oraz dziennik zdarzeń (alarmy, powiadomienia).
 */
final class EnergyStore
{
    /** kolumna => klucz wartości licznika (sumowane są też taryfy: klucz_t1, klucz_t2…) */
    public const COUNTERS = [
        'e_imp' => 'energy_active_import',
        'e_exp' => 'energy_active_export',
        'q_imp' => 'energy_reactive_import',
        'q_exp' => 'energy_reactive_export',
    ];
    private const DELTAS = ['e_imp' => 'd_imp', 'e_exp' => 'd_exp', 'q_imp' => 'd_qimp', 'q_exp' => 'd_qexp'];

    private PDO $db;

    public function __construct(string $file, public readonly int $period)
    {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0775, true);
        }
        $this->db = new PDO('sqlite:' . $file, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->db->exec('PRAGMA journal_mode = WAL');
        $this->db->exec('PRAGMA busy_timeout = 3000');
        $this->db->exec('CREATE TABLE IF NOT EXISTS intervals (
            ts INTEGER PRIMARY KEY,          -- początek okresu (unix)
            period INTEGER NOT NULL,         -- długość okresu [s]
            covered_s REAL NOT NULL,         -- ile sekund okresu faktycznie odczytano
            samples INTEGER NOT NULL,
            p_avg REAL, p_min REAL, p_max REAL, p1_avg REAL, p2_avg REAL, p3_avg REAL,
            e_imp REAL, e_exp REAL, q_imp REAL, q_exp REAL,      -- stany liczników na koniec okresu
            d_imp REAL, d_exp REAL, d_qimp REAL, d_qexp REAL     -- przyrost w obrębie okresu
        )');
        $this->db->exec('CREATE TABLE IF NOT EXISTS events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            ts INTEGER NOT NULL, key TEXT, level TEXT, message TEXT, delivery TEXT
        )');
        $this->db->exec('CREATE INDEX IF NOT EXISTS events_ts ON events (ts)');
        $this->db->exec('CREATE TABLE IF NOT EXISTS day_night_snapshots (
            date TEXT PRIMARY KEY, settings TEXT NOT NULL, timezone TEXT NOT NULL,
            created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL, day_end INTEGER NOT NULL
        )');
        $this->db->exec('CREATE TABLE IF NOT EXISTS tariff_checkpoints (
            id INTEGER PRIMARY KEY AUTOINCREMENT, ts INTEGER NOT NULL, meter TEXT NOT NULL,
            t1 REAL, t2 REAL, tariff_source TEXT, day_tariff TEXT
        )');
        $this->db->exec('CREATE INDEX IF NOT EXISTS tariff_checkpoints_ts ON tariff_checkpoints (ts, id)');
        // Migracja: identyfikator licznika (typ@host:port/unit) – po zmianie licznika stany energii nie są porównywalne.
        $columns = array_column($this->db->query('PRAGMA table_info(intervals)')->fetchAll(), 'name');
        if (!in_array('meter', $columns, true)) {
            $this->db->exec('ALTER TABLE intervals ADD COLUMN meter TEXT');
        }
    }

    /** Persist raw readings, including missing values, so gaps are not silently bridged. */
    public function checkpointTariffs(int $ts, string $meter, array $values, array $settings): void
    {
        $raw = [];
        foreach (['energy_active_import_t1', 'energy_active_import_t2'] as $key) {
            $v = $values[$key] ?? null;
            $raw[] = is_numeric($v) && is_finite((float) $v) && (float) $v >= 0 ? (float) $v : null;
        }
        $this->db->prepare('INSERT INTO tariff_checkpoints (ts, meter, t1, t2, tariff_source, day_tariff) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$ts, $meter, $raw[0], $raw[1], $settings['tariff_source'] ?? null, $settings['day_tariff'] ?? null]);
    }

    public function tariffCheckpoints(int $from, int $to): array
    {
        $stmt = $this->db->prepare('SELECT ts, meter, t1, t2, tariff_source, day_tariff FROM tariff_checkpoints WHERE ts >= ? AND ts <= ? ORDER BY ts, id');
        $stmt->execute([$from, $to]);
        return $stmt->fetchAll();
    }

    /** Wiersze sprzed migracji przypisuje do bieżącego licznika (wywołuje poller przy starcie). */
    public function claimUnassigned(string $meter): void
    {
        $this->db->prepare('UPDATE intervals SET meter = ? WHERE meter IS NULL')->execute([$meter]);
    }

    /** Stany liczników z bieżących wartości (null, gdy licznik ich nie ma). */
    public static function counters(array $values): array
    {
        $out = [];
        foreach (self::COUNTERS as $col => $key) {
            $sum = null;
            foreach ($values as $k => $v) {
                if ($v !== null && preg_match('/^' . $key . '(_t\d+)?$/', $k)) {
                    $sum = ($sum ?? 0) + $v;
                }
            }
            $out[$col] = $sum;
        }
        return $out;
    }

    public function insert(array $row): void
    {
        $cols = array_keys($row);
        $stmt = $this->db->prepare(sprintf(
            'INSERT OR REPLACE INTO intervals (%s) VALUES (%s)',
            implode(',', $cols),
            implode(',', array_map(fn ($c) => ":$c", $cols)),
        ));
        $stmt->execute($row);
    }

    public function rowBefore(int $ts, ?string $meter = null): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM intervals WHERE ts < ? AND (? IS NULL OR meter = ?) ORDER BY ts DESC LIMIT 1');
        $stmt->execute([$ts, $meter, $meter]);
        return $stmt->fetch() ?: null;
    }

    public function rows(int $from, int $to): array
    {
        $stmt = $this->db->prepare('SELECT * FROM intervals WHERE ts >= ? AND ts < ? ORDER BY ts');
        $stmt->execute([$from, $to]);
        return $stmt->fetchAll();
    }

    /** Only the poller writes snapshots, and never creates one for a previous date. */
    public function snapshotDayNight(array $settings, int $now): void
    {
        $date = date('Y-m-d', $now);
        $end = (new DateTimeImmutable($date . ' ' . $settings['day_end']))->getTimestamp();
        $stmt = $this->db->prepare('INSERT INTO day_night_snapshots (date, settings, timezone, created_at, updated_at, day_end)
            VALUES (?, ?, ?, ?, ?, ?)
            ON CONFLICT(date) DO UPDATE SET settings = excluded.settings, timezone = excluded.timezone,
                updated_at = excluded.updated_at, day_end = excluded.day_end
            WHERE day_night_snapshots.day_end > excluded.updated_at AND excluded.day_end > excluded.updated_at
                AND (day_night_snapshots.settings <> excluded.settings OR day_night_snapshots.timezone <> excluded.timezone)');
        $stmt->execute([$date, json_encode($settings, JSON_THROW_ON_ERROR), date_default_timezone_get(), $now, $now, $end]);
    }

    public function dayNightSnapshot(string $date): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM day_night_snapshots WHERE date = ?');
        $stmt->execute([$date]);
        $snapshot = $stmt->fetch();
        if (!$snapshot) {
            return null;
        }
        $snapshot['settings'] = json_decode($snapshot['settings'], true, 512, JSON_THROW_ON_ERROR);
        return $snapshot;
    }

    /** Stany liczników danego licznika na chwilę $ts (koniec ostatniego okresu przed $ts). */
    public function baseline(int $ts, ?string $meter = null): ?array
    {
        if ($row = $this->rowBefore($ts, $meter)) {
            return array_intersect_key($row, self::COUNTERS);
        }
        $stmt = $this->db->prepare('SELECT * FROM intervals WHERE ts >= ? AND (? IS NULL OR meter = ?) ORDER BY ts LIMIT 1');
        $stmt->execute([$ts, $meter, $meter]);
        if ($row = $stmt->fetch()) {
            $out = [];
            foreach (self::DELTAS as $col => $d) {
                $out[$col] = $row[$col] === null ? null : $row[$col] - ($row[$d] ?? 0);
            }
            return $out;
        }
        return null;
    }

    /** Najwyższa średnia moc pobierana w pełnym okresie z przedziału. */
    public function peak(int $from, int $to): ?array
    {
        $stmt = $this->db->prepare('SELECT ts, p_avg FROM intervals WHERE ts >= ? AND ts < ? AND covered_s >= period * 0.8 AND p_avg IS NOT NULL ORDER BY p_avg DESC LIMIT 1');
        $stmt->execute([$from, $to]);
        return $stmt->fetch() ?: null;
    }

    public function addEvent(int $ts, ?string $key, string $level, string $message, string $delivery): void
    {
        $this->db->prepare('INSERT INTO events (ts, key, level, message, delivery) VALUES (?, ?, ?, ?, ?)')
            ->execute([$ts, $key, $level, $message, $delivery]);
    }

    public function events(int $from, int $to, int $limit = 200): array
    {
        $stmt = $this->db->prepare('SELECT ts, key, level, message, delivery FROM events WHERE ts >= ? AND ts < ? ORDER BY ts DESC LIMIT ?');
        $stmt->execute([$from, $to, $limit]);
        return $stmt->fetchAll();
    }

    /** Daily statistics use the report's counter-delta semantics and persisted intervals only. */
    public function statistics(DateTimeImmutable $from, DateTimeImmutable $to, float $maxKw, int $now): array
    {
        $days = [];
        $totals = ['energy_import_kwh' => null, 'energy_export_kwh' => null, 'peak_kw' => null,
            'interval_average_peak_kw' => null, 'intervals_above_max' => 0];
        $levels = [];
        foreach (['actual', 'forecast'] as $type) {
            $levels[$type] = ['levels' => [], 'below_all_thresholds' => 0, 'unavailable' => 0];
        }
        $quality = ['days' => 0, 'days_with_intervals' => 0, 'days_with_snapshot' => 0,
            'days_with_completed_day_night' => 0, 'intervals' => 0, 'intervals_evaluated' => 0,
            'intervals_unevaluated' => 0, 'time_unreliable' => true];
        for ($date = $from; $date <= $to; $date = $date->modify('+1 day')) {
            $key = $date->format('Y-m-d');
            $end = $date->modify('+1 day')->getTimestamp();
            $rows = $this->rows($date->getTimestamp(), $end);
            $report = $this->report('day', $key);
            $dn = DayNight::completedReport($this, $key, $now);
            $completed = isset($dn['deviation_percent'], $dn['actual_deviation_percent']);
            $snapshotTimezone = $dn['snapshot']['timezone'] ?? null;
            $thresholds = $dn['snapshot']['settings']['thresholds'] ?? null;
            $classifications = [
                'actual' => DayNight::thresholdLevel($dn['actual_deviation_percent'] ?? null, $thresholds),
                'forecast' => DayNight::thresholdLevel($dn['deviation_percent'] ?? null, $thresholds),
            ];
            foreach ($classifications as $type => $classification) {
                if ($classification['status'] !== 'matched') {
                    $levels[$type][$classification['status']]++;
                    continue;
                }
                $level = $classification['level'];
                $levelKey = json_encode($level, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
                if (!isset($levels[$type]['levels'][$levelKey])) {
                    $levels[$type]['levels'][$levelKey] = $level + ['days' => 0];
                }
                $levels[$type]['levels'][$levelKey]['days']++;
            }
            $peak = null;
            $averagePeak = null;
            $evaluated = 0;
            $above = 0;
            foreach ($rows as $row) {
                if ($row['p_max'] !== null) {
                    $peak = max($peak ?? -INF, (float) $row['p_max'] / 1000);
                }
                if ($row['p_avg'] !== null && $row['covered_s'] >= $row['period'] * 0.8) {
                    $avg = (float) $row['p_avg'] / 1000;
                    $averagePeak = max($averagePeak ?? -INF, $avg);
                    $evaluated++;
                    $above += (int) ($avg > $maxKw);
                }
            }
            $row = ['date' => $key, 'energy_import_kwh' => $report['totals']['e_imp'],
                'energy_export_kwh' => $report['totals']['e_exp'],
                'day_avg_kw' => $dn['day_average_kw'] ?? null, 'night_avg_kw' => $dn['night_average_kw'] ?? null,
                'deviation_percent' => $dn['deviation_percent'] ?? null,
                'actual_night_avg_kw' => $dn['actual_night_avg_kw'] ?? null,
                'actual_deviation_percent' => $dn['actual_deviation_percent'] ?? null,
                'day_night_actual_level' => $classifications['actual']['level'],
                'day_night_forecast_level' => $classifications['forecast']['level'],
                'day_night_actual_level_status' => $classifications['actual']['status'],
                'day_night_forecast_level_status' => $classifications['forecast']['status'],
                'day_night_thresholds' => $thresholds,
                'day_night_snapshot_created_at' => isset($dn['snapshot']['created_at']) ? (int) $dn['snapshot']['created_at'] : null,
                'day_night_snapshot_updated_at' => isset($dn['snapshot']['updated_at']) ? (int) $dn['snapshot']['updated_at'] : null,
                'evening_forecast_kwh' => $dn['evening_forecast_kwh'] ?? null,
                'evening_actual_kwh' => $dn['evening_actual_kwh'] ?? null,
                'morning_actual_kwh' => $dn['morning_actual_kwh'] ?? null, 'day_actual_kwh' => $dn['day_actual_kwh'] ?? null,
                'tariff_day_kwh' => $dn['tariff_day_kwh'] ?? null, 'tariff_night_kwh' => $dn['tariff_night_kwh'] ?? null,
                'tariff_totals_approximate' => $dn['tariff_totals_approximate'] ?? null,
                'peak_kw' => $peak === null ? null : round($peak, 4),
                'interval_average_peak_kw' => $averagePeak === null ? null : round($averagePeak, 4),
                'intervals_above_max' => $evaluated ? $above : null,
                'data_quality' => ['intervals' => count($rows), 'intervals_evaluated' => $evaluated,
                    'intervals_unevaluated' => count($rows) - $evaluated, 'snapshot_available' => $dn['snapshot'] !== null,
                    'day_elapsed' => $snapshotTimezone === null ? null : $dn['available'],
                    'day_night_completed' => $completed, 'snapshot_timezone' => $snapshotTimezone,
                    'timezone_mismatch' => $snapshotTimezone === null ? null : $snapshotTimezone !== $from->getTimezone()->getName(),
                    'time_unreliable' => true, 'warnings' => $dn['warnings']]];
            $days[] = $row;
            foreach (['energy_import_kwh', 'energy_export_kwh'] as $field) {
                if ($row[$field] !== null) {
                    $totals[$field] = round(($totals[$field] ?? 0) + $row[$field], 4);
                }
            }
            foreach (['peak_kw', 'interval_average_peak_kw'] as $field) {
                if ($row[$field] !== null) {
                    $totals[$field] = max($totals[$field] ?? -INF, $row[$field]);
                }
            }
            $totals['intervals_above_max'] += $above;
            $quality['days']++;
            $quality['days_with_intervals'] += (int) (count($rows) > 0);
            $quality['days_with_snapshot'] += (int) ($dn['snapshot'] !== null);
            $quality['days_with_completed_day_night'] += (int) $completed;
            $quality['intervals'] += count($rows);
            $quality['intervals_evaluated'] += $evaluated;
            $quality['intervals_unevaluated'] += count($rows) - $evaluated;
        }
        if (!$quality['intervals_evaluated']) {
            $totals['intervals_above_max'] = null;
        }
        foreach ($levels as &$summary) {
            $summary['levels'] = array_values($summary['levels']);
            usort($summary['levels'], fn ($a, $b) => ($a['percent'] <=> $b['percent']) ?: strcmp($a['color'], $b['color']));
        }
        unset($summary);
        $totals['day_night_levels'] = $levels;
        return ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'),
            'timezone' => $from->getTimezone()->getName(),
            'max_kw' => $maxKw, 'max_reference' => 'explicit_request_not_historical',
            'exceedance_basis' => 'interval_average_import_kw_gt_max_with_at_least_80_percent_coverage',
            'peak_basis' => 'maximum_sampled_power', 'daily' => $days, 'total' => $totals, 'data_quality' => $quality];
    }

    /**
     * Raport: 'day' (okresy 15-min), 'month' (dni), 'year' (miesiące).
     * Energia w kubełku = przyrost stanu licznika względem poprzedniego zapisu,
     * więc energia z czasu przerwy w odczytach trafia do pierwszego okresu po przerwie.
     * $live – bieżący, niezamknięty okres (z pollera), żeby raport obejmował „teraz”.
     */
    public function report(string $kind, string $date, ?array $live = null): array
    {
        [$from, $to, $slots, $bucketOf, $labelOf] = $this->range($kind, $date);

        $rows = $this->rows($from, $to);
        if ($live && $live['ts'] >= $from && $live['ts'] < $to && (!$rows || end($rows)['ts'] < $live['ts'])) {
            $rows[] = $live + ['live' => true];
        }

        $buckets = [];
        foreach ($slots as $slot) {
            $buckets[$slot] = ['key' => $slot, 'label' => $labelOf($slot), 'e_imp' => null, 'e_exp' => null, 'q_imp' => null, 'q_exp' => null, 'peak' => null, 'peak_ts' => null];
        }

        // Punkt odniesienia: ostatni zapis przed okresem. Bez niego / po zmianie licznika – przyrost z samego okresu (d_*).
        $before = $this->rowBefore($from);
        $prev = $before ? array_intersect_key($before, self::COUNTERS) : [];
        $prevMeter = $before['meter'] ?? null;
        $totals = ['e_imp' => null, 'e_exp' => null, 'q_imp' => null, 'q_exp' => null];
        $peak = null;
        foreach ($rows as $row) {
            $b = &$buckets[$bucketOf((int) $row['ts'])];
            $meter = $row['meter'] ?? null;
            if ($meter !== null && $prevMeter !== null && $meter !== $prevMeter) {
                $prev = [];
            }
            $prevMeter = $meter ?? $prevMeter;
            foreach (self::DELTAS as $col => $d) {
                if ($row[$col] === null) {
                    continue;
                }
                $delta = isset($prev[$col]) ? $row[$col] - $prev[$col] : ($row[$d] ?? 0);
                $delta = max(0.0, (float) $delta);   // wymiana licznika / reset
                $b[$col] = ($b[$col] ?? 0) + $delta;
                $totals[$col] = ($totals[$col] ?? 0) + $delta;
                $prev[$col] = $row[$col];
            }
            $complete = empty($row['live']) && $row['covered_s'] >= $row['period'] * 0.8;
            if ($complete && $row['p_avg'] !== null && ($b['peak'] === null || $row['p_avg'] > $b['peak'])) {
                $b['peak'] = $row['p_avg'];
                $b['peak_ts'] = (int) $row['ts'];
            }
            if ($kind === 'day') {
                foreach (['p_avg', 'p_min', 'p_max', 'p1_avg', 'p2_avg', 'p3_avg'] as $c) {
                    $b[$c] = $row[$c];
                }
                $b['live'] = !empty($row['live']);
            }
            if ($b['peak'] !== null && ($peak === null || $b['peak'] > $peak['w'])) {
                $peak = ['w' => $b['peak'], 'ts' => $b['peak_ts']];
            }
            unset($b);
        }

        // Zaokrąglenie szumu z odejmowania stanów liczników.
        $round = fn (?float $v, int $d) => $v === null ? null : round($v, $d);
        foreach ($buckets as &$b) {
            foreach (array_keys(self::COUNTERS) as $col) {
                $b[$col] = $round($b[$col], 4);
            }
            foreach (['peak', 'p_avg', 'p_min', 'p_max', 'p1_avg', 'p2_avg', 'p3_avg'] as $c) {
                if (array_key_exists($c, $b)) {
                    $b[$c] = $round($b[$c], 1);
                }
            }
        }
        unset($b);
        $totals = array_map(fn ($v) => $round($v, 4), $totals);
        if ($peak) {
            $peak['w'] = round($peak['w'], 1);
        }

        return ['kind' => $kind, 'date' => $date, 'from' => $from, 'to' => $to, 'period' => $this->period,
            'totals' => $totals, 'peak' => $peak, 'buckets' => array_values($buckets)];
    }

    private function range(string $kind, string $date): array
    {
        switch ($kind) {
            case 'day':
                $start = new DateTimeImmutable(preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : 'today');
                $from = $start->getTimestamp();
                $to = $start->modify('+1 day')->getTimestamp();
                return [$from, $to, range($from, $to - 1, $this->period),
                    fn (int $ts) => intdiv($ts, $this->period) * $this->period,
                    fn (int $ts) => date('H:i', $ts)];
            case 'month':
                $start = new DateTimeImmutable((preg_match('/^\d{4}-\d{2}$/', $date) ? $date : date('Y-m')) . '-01');
                $end = $start->modify('+1 month');
                $slots = [];
                for ($d = $start; $d < $end; $d = $d->modify('+1 day')) {
                    $slots[] = $d->format('Y-m-d');
                }
                return [$start->getTimestamp(), $end->getTimestamp(), $slots,
                    fn (int $ts) => date('Y-m-d', $ts),
                    fn (string $d) => (string) (int) substr($d, 8)];
            case 'year':
                $year = preg_match('/^\d{4}$/', $date) ? $date : date('Y');
                $start = new DateTimeImmutable("$year-01-01");
                return [$start->getTimestamp(), $start->modify('+1 year')->getTimestamp(),
                    array_map(fn ($m) => sprintf('%s-%02d', $year, $m), range(1, 12)),
                    fn (int $ts) => date('Y-m', $ts),
                    fn (string $m) => ['sty', 'lut', 'mar', 'kwi', 'maj', 'cze', 'lip', 'sie', 'wrz', 'paź', 'lis', 'gru'][(int) substr($m, 5) - 1]];
        }
        throw new InvalidArgumentException("Nieznany rodzaj raportu: $kind");
    }
}

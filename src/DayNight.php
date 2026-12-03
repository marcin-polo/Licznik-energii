<?php

declare(strict_types=1);

final class DayNight
{
    /** Classify the displayed deviation using only the recorded threshold configuration. */
    public static function thresholdLevel(?float $deviation, mixed $thresholds): array
    {
        if ($deviation === null || !is_array($thresholds) || !array_is_list($thresholds) || !$thresholds) {
            return ['status' => 'unavailable', 'level' => null];
        }
        $level = null;
        $seen = [];
        foreach ($thresholds as $threshold) {
            if (!is_array($threshold) || !is_numeric($threshold['percent'] ?? null)
                || !is_finite((float) $threshold['percent']) || (float) $threshold['percent'] < 0
                || !is_string($threshold['color'] ?? null) || !preg_match('/^#[0-9a-fA-F]{6}$/D', $threshold['color'])
                || in_array((float) $threshold['percent'], $seen, true)) {
                return ['status' => 'unavailable', 'level' => null];
            }
            $percent = (float) $threshold['percent'];
            $seen[] = $percent;
            if ($percent <= abs($deviation) && ($level === null || $percent > $level['percent'])) {
                $level = ['percent' => $percent, 'color' => strtolower($threshold['color'])];
            }
        }
        return ['status' => $level === null ? 'below_all_thresholds' : 'matched', 'level' => $level];
    }

    public static function completedReport(EnergyStore $store, string $date, int $now): array
    {
        $snapshot = $store->dayNightSnapshot($date);
        if (!$snapshot) {
            return ['available' => false, 'snapshot' => null, 'warnings' => ['no_forecast_snapshot']];
        }
        $next = (new DateTimeImmutable($date . ' 00:00:00', new DateTimeZone($snapshot['timezone'])))
            ->modify('+1 day')->getTimestamp();
        if ($now < $next) {
            return ['available' => false, 'snapshot' => $snapshot, 'warnings' => ['day_not_completed']];
        }
        return self::report($store, $date, null, null, $now);
    }

    public static function report(EnergyStore $store, string $date, ?array $live, ?int $liveAt, int $now): array
    {
        $snapshot = $store->dayNightSnapshot($date);
        if (!$snapshot) {
            return ['available' => false, 'snapshot' => null, 'warnings' => ['no_forecast_snapshot']];
        }
        $tz = new DateTimeZone($snapshot['timezone']);
        $midnight = new DateTimeImmutable($date . ' 00:00:00', $tz);
        $next = $midnight->modify('+1 day')->getTimestamp();
        $settings = $snapshot['settings'];
        $start = (new DateTimeImmutable($date . ' ' . $settings['day_start'], $tz))->getTimestamp();
        $end = (new DateTimeImmutable($date . ' ' . $settings['day_end'], $tz))->getTimestamp();
        $from = $midnight->getTimestamp();
        $until = max($from, min($now, $next));
        $warnings = [];
        $rows = $store->rows($from, $until + 1);
        if ($before = $store->rowBefore($from)) {
            array_unshift($rows, $before);
        }
        $useLive = $live && $liveAt !== null && $liveAt >= $from && $liveAt <= $now && $now < $next;
        if ($useLive && (!isset($live['ts'], $live['period']) || (int) $live['period'] <= 0
            || $liveAt <= (int) $live['ts'] || $liveAt > (int) $live['ts'] + (int) $live['period'])) {
            $warnings[] = 'invalid_live_interval';
            $useLive = false;
        }
        if ($useLive) {
            foreach ($rows as $row) {
                if ((int) $row['ts'] === (int) $live['ts']) {
                    $warnings[] = 'live_interval_conflicts_with_persisted';
                    $useLive = false;
                    break;
                }
            }
        }
        if ($useLive) {
            $until = $liveAt;
            if ($now - $liveAt > $store->period) {
                $warnings[] = 'stale_live_reading';
            }
            $live['live'] = true;
            $live['end_ts'] = $liveAt;
            $rows[] = $live;
            usort($rows, fn ($a, $b) => $a['ts'] <=> $b['ts']);
        }
        if ((int) $snapshot['created_at'] >= $end) {
            $warnings[] = 'snapshot_created_after_day_end';
        }
        // Checkpoints bound an interval; they never interpolate its consumption.
        $checkpoints = $store->tariffCheckpoints($from - 60, min($now, $next + 60));
        $checkpointDelta = function (int $a, int $b) use ($checkpoints, $settings, &$warnings): ?array {
            if ($b <= $a) {
                return null;
            }
            $first = $last = null;
            foreach ($checkpoints as $i => $point) {
                if ($i > 0 && (int) $point['ts'] - (int) $checkpoints[$i - 1]['ts'] > 90) {
                    $warnings[] = 'tariff_checkpoint_gap';
                }
                if (abs((int) $point['ts'] - $a) <= 60
                    && ($first === null || abs((int) $point['ts'] - $a) < abs((int) $checkpoints[$first]['ts'] - $a))) {
                    $first = $i;
                }
                if (abs((int) $point['ts'] - $b) <= 60
                    && ($last === null || abs((int) $point['ts'] - $b) < abs((int) $checkpoints[$last]['ts'] - $b))) {
                    $last = $i;
                }
            }
            if ($first === null || $last === null || $last <= $first
                || (int) $checkpoints[$first]['ts'] >= (int) $checkpoints[$last]['ts']) {
                $warnings[] = 'tariff_boundary_checkpoint_missing';
                return null;
            }
            $previous = null;
            for ($i = $first; $i <= $last; $i++) {
                $p = $checkpoints[$i];
                if (!is_string($p['meter']) || $p['meter'] === '') {
                    $warnings[] = 'tariff_meter_identity_unknown';
                    return null;
                }
                if ($previous !== null && $p['meter'] !== $previous['meter']) {
                    $warnings[] = 'tariff_meter_changed';
                    return null;
                }
                if ($p['t1'] === null || $p['t2'] === null || !is_numeric($p['t1']) || !is_numeric($p['t2'])
                    || !is_finite((float) $p['t1']) || !is_finite((float) $p['t2']) || $p['t1'] < 0 || $p['t2'] < 0) {
                    $warnings[] = 'tariff_counter_missing';
                    return null;
                }
                if (($p['tariff_source'] ?? null) !== 'meter'
                    || ($p['day_tariff'] ?? null) !== ($settings['day_tariff'] ?? null)) {
                    $warnings[] = 'tariff_mapping_changed_or_unknown';
                    return null;
                }
                if ($previous !== null && ((float) $p['t1'] < (float) $previous['t1'] || (float) $p['t2'] < (float) $previous['t2'])) {
                    $warnings[] = 'tariff_counter_reset';
                    return null;
                }
                $previous = $p;
            }
            $warnings[] = 'tariff_boundary_times_approximate';
            $warnings[] = 'tariff_unobserved_resets_not_detectable';
            return ['t1' => (float) $checkpoints[$last]['t1'] - (float) $checkpoints[$first]['t1'],
                't2' => (float) $checkpoints[$last]['t2'] - (float) $checkpoints[$first]['t2']];
        };
        $segment = function (int $a, int $b) use ($rows, &$warnings): ?float {
            if ($b === $a) {
                return 0.0;
            }
            if ($b < $a) {
                return null;
            }
            $cursor = $a;
            $sum = 0.0;
            $prev = null;
            foreach ($rows as $row) {
                $s = (int) $row['ts'];
                $e = (int) ($row['end_ts'] ?? ($s + $row['period']));
                if ($e <= $a) {
                    $prev = $row;
                    continue;
                }
                if ($s >= $b) {
                    break;
                }
                if ($s < $a || $e > $b) {
                    $warnings[] = 'interval_crosses_boundary';
                    return null;
                }
                if ($s !== $cursor || !$prev || (int) $prev['ts'] + (int) $prev['period'] !== $s
                    || !isset($prev['e_imp'], $row['e_imp']) || ($prev['meter'] ?? null) !== ($row['meter'] ?? null)) {
                    $warnings[] = 'missing_interval_or_baseline';
                    return null;
                }
                if ((float) $prev['covered_s'] < (int) $prev['period'] * 0.8) {
                    $warnings[] = 'insufficient_baseline_coverage';
                    return null;
                }
                if ((float) $row['covered_s'] < ($e - $s) * 0.8) {
                    $warnings[] = 'insufficient_coverage';
                    return null;
                }
                if ((float) $prev['covered_s'] < (int) $prev['period'] * 0.98
                    || (float) $row['covered_s'] < ($e - $s) * 0.98) {
                    $warnings[] = 'reduced_power_coverage';
                }
                if (($row['meter'] ?? null) === null) {
                    $warnings[] = 'meter_identity_unknown';
                }
                $delta = (float) $row['e_imp'] - (float) $prev['e_imp'];
                if ($delta < 0) {
                    $warnings[] = 'counter_reset';
                    return null;
                }
                $sum += $delta;
                $warnings[] = 'counter_boundary_times_estimated';
                $cursor = $e;
                $prev = $row;
            }
            if ($cursor !== $b) {
                $warnings[] = 'missing_interval_or_baseline';
                return null;
            }
            return round($sum, 4);
        };
        $morning = $segment($from, min($start, $until));
        $dayUntil = min($until, $end);
        $day = $segment($start, $dayUntil);
        $evening = $segment($end, $until);
        $tariffDay = $tariffNight = null;
        if (($settings['tariff_source'] ?? 'schedule') === 'meter') {
            if (!in_array($settings['day_tariff'] ?? null, ['t1', 't2'], true)) {
                $warnings[] = 'tariff_mapping_invalid';
            } elseif ($until < $next) {
                $warnings[] = 'tariff_day_not_completed';
            } elseif (($delta = $checkpointDelta($from, $next)) !== null) {
                $dayTariff = $settings['day_tariff'];
                $tariffDay = round($delta[$dayTariff], 4);
                $tariffNight = round($delta[$dayTariff === 't1' ? 't2' : 't1'], 4);
            }
        }
        $nightHours = (($start - $from) + ($next - $end)) / 3600;
        $dayHours = max(0, $dayUntil - $start) / 3600;
        $forecast = (float) $settings['evening_forecast_kwh'];
        $nightAvg = $until >= $start && $morning !== null && $nightHours > 0 ? ($morning + $forecast) / $nightHours : null;
        $dayAvg = $day !== null && $dayHours > 0 ? $day / $dayHours : null;
        $deviation = $nightAvg !== null && $nightAvg > 0 && $dayAvg !== null ? ($dayAvg / $nightAvg - 1) * 100 : null;
        $actualNightAvg = $until >= $next && $morning !== null && $evening !== null && $nightHours > 0
            ? ($morning + $evening) / $nightHours : null;
        $actualDeviation = $actualNightAvg !== null && $actualNightAvg > 0 && $dayAvg !== null
            ? ($dayAvg / $actualNightAvg - 1) * 100 : null;
        if ($nightAvg !== null && $nightAvg <= 0) {
            $warnings[] = 'zero_night_average';
        }
        if ($actualNightAvg !== null && $actualNightAvg <= 0) {
            $warnings[] = 'zero_actual_night_average';
        }
        return [
            'available' => true,
            'snapshot' => $snapshot,
            'as_of' => $until,
            'morning_actual_kwh' => $morning,
            'evening_forecast_kwh' => $forecast,
            'evening_actual_kwh' => $evening,
            'day_actual_kwh' => $day,
            'tariff_day_kwh' => $tariffDay,
            'tariff_night_kwh' => $tariffNight,
            'tariff_totals_approximate' => $tariffDay === null ? null : true,
            'night_hours' => $nightHours,
            'day_hours' => $dayHours,
            'night_average_kw' => $nightAvg === null ? null : round($nightAvg, 4),
            'day_average_kw' => $dayAvg === null ? null : round($dayAvg, 4),
            'deviation_percent' => $deviation === null ? null : round($deviation, 2),
            'actual_night_avg_kw' => $actualNightAvg === null ? null : round($actualNightAvg, 4),
            'actual_deviation_percent' => $actualDeviation === null ? null : round($actualDeviation, 2),
            'warnings' => array_values(array_unique($warnings)),
        ];
    }
}

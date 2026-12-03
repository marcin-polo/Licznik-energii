<?php

declare(strict_types=1);

final class DayNight
{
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
        $segment = function (int $a, int $b) use ($rows, &$warnings): ?float {
            if ($b <= $a) {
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
        $nightHours = (($start - $from) + ($next - $end)) / 3600;
        $dayHours = max(0, $dayUntil - $start) / 3600;
        $forecast = (float) $settings['evening_forecast_kwh'];
        $nightAvg = $until >= $start && $morning !== null && $nightHours > 0 ? ($morning + $forecast) / $nightHours : null;
        $dayAvg = $day !== null && $dayHours > 0 ? $day / $dayHours : null;
        $deviation = $nightAvg !== null && $nightAvg > 0 && $dayAvg !== null ? ($dayAvg / $nightAvg - 1) * 100 : null;
        if ($nightAvg !== null && $nightAvg <= 0) {
            $warnings[] = 'zero_night_average';
        }
        return [
            'available' => true,
            'snapshot' => $snapshot,
            'as_of' => $until,
            'morning_actual_kwh' => $morning,
            'evening_forecast_kwh' => $forecast,
            'evening_actual_kwh' => $evening,
            'day_actual_kwh' => $day,
            'night_hours' => $nightHours,
            'day_hours' => $dayHours,
            'night_average_kw' => $nightAvg === null ? null : round($nightAvg, 4),
            'day_average_kw' => $dayAvg === null ? null : round($dayAvg, 4),
            'deviation_percent' => $deviation === null ? null : round($deviation, 2),
            'warnings' => array_values(array_unique($warnings)),
        ];
    }
}

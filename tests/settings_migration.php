<?php
declare(strict_types=1);

require __DIR__ . '/../src/Settings.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

if (($argv[1] ?? '') === 'worker') {
    $settings = Settings::load();
    $settings['poll_interval'] = (float) $argv[3];
    try {
        Settings::save($settings, $argv[2]);
        exit(0);
    } catch (DomainException $e) {
        exit(2);
    }
}

$dir = sys_get_temp_dir() . '/settings-migration-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
putenv('CONFIG_DIR=' . $dir);
$file = $dir . '/settings.json';
try {
    $defaults = Settings::load();
    check($defaults === Settings::defaults(), 'missing config should load defaults');
    $screen = $defaults['screens']['dzien-noc'];
    check($screen['rows'][0]['cells'][0]['max'] === 9900.0, 'default alarm scale');
    $keys = [];
    foreach ($screen['rows'] as $row) {
        foreach ($row['cells'] as $cell) {
            $keys[] = $cell['key'];
        }
    }
    check($keys === ['power_active_total', 'morning_actual_kwh', 'day_actual_kwh', 'deviation_percent', 'evening_forecast_kwh', 'evening_actual_kwh'], 'screen layout');
    check(!isset(Settings::sanitize(['screens' => []])['screens']['dzien-noc']), 'partial sanitization must not migrate');

    $old = $defaults;
    unset($old['day_night_screen_migrated'], $old['screens']['dzien-noc']);
    $old['screens']['moc']['rows'][0]['cells'] = [['type' => 'gauge', 'key' => 'power_active_total', 'min' => -50, 'max' => 12345]];
    file_put_contents($file, json_encode($old));
    $before = file_get_contents($file);
    $loaded = Settings::load();
    check(file_get_contents($file) === $before, 'load must not write');
    $gauge = $loaded['screens']['dzien-noc']['rows'][0]['cells'][0];
    check($gauge['min'] === -50.0 && $gauge['max'] === 12345.0, 'configured gauge scale');
    check($loaded === Settings::load(), 'migration must be deterministic');

    $legacy = $loaded;
    unset($legacy['day_night_screen_migrated'], $legacy['screens']['dzien-noc']);
    $saved = Settings::save($legacy, Settings::version($loaded));
    check($saved['screens']['dzien-noc'] === $loaded['screens']['dzien-noc'], 'old client save preserves screen');
    check($saved === Settings::load(), 'saved migration must round-trip');
    $saved = Settings::save($saved, Settings::version($saved));
    unset($saved['screens']['dzien-noc']);
    $saved = Settings::save($saved, Settings::version(Settings::load()));
    check(!isset(Settings::load()['screens']['dzien-noc']), 'deletion must persist');
    check(Settings::save($saved, Settings::version($saved)) === Settings::load(), 'repeated saves must preserve deletion');

    $custom = $old;
    $custom['screens']['dzien-noc'] = ['title' => 'Custom', 'rows' => [['cells' => [['type' => 'clock']]]]];
    file_put_contents($file, json_encode($custom));
    $loaded = Settings::load();
    check($loaded['screens']['dzien-noc'] === Settings::sanitize($custom)['screens']['dzien-noc'], 'custom screen must not be overwritten');
    $saved = Settings::save($loaded, Settings::version($loaded));
    check($saved === Settings::load(), 'custom screen must survive save');

    unset($old['screens']['moc']);
    $old['thresholds']['power_active_total']['alarm'] = 2000;
    file_put_contents($file, json_encode($old));
    check(Settings::load()['screens']['dzien-noc']['rows'][0]['cells'][0]['max'] === 2200.0, 'alarm scale');
    $old['thresholds']['power_active_total']['alarm'] = 0;
    file_put_contents($file, json_encode($old));
    check(Settings::load()['screens']['dzien-noc']['rows'][0]['cells'][0]['max'] === 10000.0, 'fallback scale');

    $version = Settings::version(Settings::load());
    $workers = [];
    foreach ([3, 4] as $interval) {
        $workers[] = proc_open([PHP_BINARY, __FILE__, 'worker', $version, (string) $interval], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[]);
    }
    $results = [];
    foreach ($workers as $i => $worker) {
        foreach ($pipes[$i] as $pipe) {
            fclose($pipe);
        }
        $results[] = proc_close($worker);
    }
    sort($results);
    check($results === [0, 2], 'concurrent saves must reject the stale version');
    check(isset(Settings::load()['screens']['dzien-noc']), 'concurrent save must preserve migration');
    print "Settings migration tests passed\n";
} finally {
    foreach (glob($dir . '/*') as $path) {
        unlink($path);
    }
    rmdir($dir);
}

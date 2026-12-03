<?php

declare(strict_types=1);

final class Discovery
{
    public static function hosts(string $cidr, int $offset = 0): array
    {
        if (!preg_match('/\A([^\/]+)\/(2[0-9]|30)\z/D', $cidr, $m)
            || filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new InvalidArgumentException('Wymagana prywatna sieć IPv4 /20-/30');
        }
        $ip = (int) sprintf('%u', ip2long($m[1]));
        $size = 1 << (32 - (int) $m[2]);
        $network = $ip & ~($size - 1);
        $last = $network + $size - 1;
        $private = ($network >= 0x0a000000 && $last <= 0x0affffff)
            || ($network >= 0xac100000 && $last <= 0xac1fffff)
            || ($network >= 0xc0a80000 && $last <= 0xc0a8ffff);
        if (!$private) {
            throw new InvalidArgumentException('Dozwolone są wyłącznie sieci RFC1918');
        }
        $total = $size - 2;
        if ($offset < 0 || $offset >= $total) {
            throw new InvalidArgumentException('Nieprawidłowy offset skanowania');
        }
        $hosts = [];
        for ($i = $network + 1 + $offset; $i < min($last, $network + 1 + $offset + 254); $i++) {
            $hosts[] = long2ip($i);
        }
        return ['cidr' => long2ip($network) . '/' . $m[2], 'hosts' => $hosts, 'total' => $total];
    }

    /** Resolve all IPv4 addresses in a subprocess so DNS cannot exceed the deadline. */
    public static function resolve(string $host, float $deadline): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return [$host];
        }
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            throw new RuntimeException('Nie można ustalić chronionego adresu IPv4');
        }
        $process = @proc_open([PHP_BINARY, '-r', '$a = gethostbynamel($argv[1]); echo json_encode($a);', $host],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Nie można uruchomić rozwiązywania DNS');
        }
        stream_set_blocking($pipes[1], false);
        $output = '';
        try {
            do {
                $output .= stream_get_contents($pipes[1]);
                $status = proc_get_status($process);
                if (!$status['running']) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            if ($status['running']) {
                proc_terminate($process, 9);
                throw new RuntimeException('Przekroczono czas rozwiązywania DNS');
            }
            $output .= stream_get_contents($pipes[1]);
            $addresses = json_decode($output, true);
            if (!is_array($addresses) || !$addresses) {
                throw new RuntimeException('Nie można ustalić chronionego adresu IPv4: ' . $host);
            }
            foreach ($addresses as $address) {
                if (!is_string($address) || !filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    throw new RuntimeException('Nieprawidłowa odpowiedź DNS');
                }
            }
            return array_values(array_unique($addresses));
        } finally {
            fclose($pipes[1]);
            proc_close($process);
        }
    }

    /** The caller supplies validated hosts; this method is also usable with loopback in tests. */
    public static function scan(array $hosts, array $protected, float $deadline, int $port = 502): array
    {
        $candidates = $skipped = $timeouts = $errors = [];
        $pending = [];
        $next = 0;
        $count = count($hosts);
        while (($next < $count || $pending) && microtime(true) < $deadline) {
            while ($next < $count && count($pending) < 32 && microtime(true) < $deadline) {
                $host = $hosts[$next++];
                if (isset($protected[$host])) {
                    $skipped[] = ['host' => $host, 'reason' => implode(', ', $protected[$host])];
                    continue;
                }
                $errno = 0;
                $error = '';
                $stream = @stream_socket_client("tcp://$host:$port", $errno, $error, 0, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
                if ($stream === false) {
                    $errors[] = ['host' => $host, 'error' => $error ?: 'connect failed'];
                    continue;
                }
                stream_set_blocking($stream, false);
                $pending[(int) $stream] = ['stream' => $stream, 'host' => $host, 'until' => microtime(true) + 0.6];
            }
            if (!$pending) {
                continue;
            }
            $write = array_column($pending, 'stream');
            $read = null;
            $except = $write;
            $wait = max(0.0, min(0.1, $deadline - microtime(true)));
            $ready = @stream_select($read, $write, $except, 0, (int) ($wait * 1000000));
            if ($ready === false) {
                $errors[] = ['host' => null, 'error' => 'stream_select failed'];
                break;
            }
            $readyStreams = [];
            foreach (array_merge($write, $except) as $stream) {
                $readyStreams[(int) $stream] = true;
            }
            foreach ($pending as $id => $entry) {
                if (isset($readyStreams[$id])) {
                    // A writable socket may be refused; getpeername succeeds only after connection.
                    if (@stream_socket_get_name($entry['stream'], true) !== false) {
                        $candidates[] = ['host' => $entry['host'], 'port' => $port];
                    }
                } elseif (microtime(true) >= $entry['until']) {
                    $timeouts[] = $entry['host'];
                } else {
                    continue;
                }
                fclose($entry['stream']);
                unset($pending[$id]);
            }
        }
        $incomplete = $next < $count || (bool) $pending;
        foreach ($pending as $entry) {
            $timeouts[] = $entry['host'];
            fclose($entry['stream']);
        }
        return compact('candidates', 'skipped', 'timeouts', 'errors', 'incomplete') + ['attempted' => $next];
    }
}

<?php

declare(strict_types=1);

// Turns the lines of measure.php into the tables of docs/RESULTS.md. php experiments/table.php results/*.jsonl

$data = [];
$servers = [];
$wrong = [];
$runs = 0;
foreach (array_slice($_SERVER['argv'], 1) as $file) {
    foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        /** @var array{server: string, change: string, said: string, says_writes_go_on: bool, took_ms: float, longest_wait_ms: float, writes_during: int} $r */
        $r = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        $servers[$r['server']] = true;
        $data[$r['change']][$r['server']][] = $r;
        $runs++;
    }
}
$servers = array_keys($servers);
natsort($servers);
echo '| Change | ', implode(' | ', $servers), " |\n|---|", str_repeat('---|', count($servers)), "\n";
foreach ($data as $change => $byServer) {
    $cells = [];
    foreach ($servers as $server) {
        $list = $byServer[$server];
        $first = $list[0];
        usort($list, static fn (array $a, array $b): int => $a['longest_wait_ms'] <=> $b['longest_wait_ms']);
        $middle = $list[intdiv(count($list), 2)];
        // "Blocked": one single write waited for more than 80% of the change, and the change took long enough to tell.
        $votes = count(array_filter($list, static fn (array $r): bool => $r['took_ms'] > 150 && $r['longest_wait_ms'] > 0.8 * $r['took_ms']));
        $blocked = $votes * 2 > count($list);
        if ($blocked === $first['says_writes_go_on']) {
            $wrong[] = "$change on $server: said {$first['said']}, longest wait {$middle['longest_wait_ms']} ms of {$middle['took_ms']} ms";
        }
        $cells[] = sprintf('%s %.0f ms of %.0f ms', $first['says_writes_go_on'] ? 'go on,' : '**wait**,', $middle['longest_wait_ms'], $middle['took_ms']);
    }
    echo "| $change | ", implode(' | ', $cells), " |\n";
}
echo "\nRuns: $runs. Combinations of change and server: ", array_sum(array_map(count(...), $data)), '. Tool and measurement disagree: ', count($wrong), ".\n";
foreach ($wrong as $line) {
    echo "- $line\n";
}

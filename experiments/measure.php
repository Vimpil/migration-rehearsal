<?php

declare(strict_types=1);

/*
 * Compares what the tool says about blocking with what a second program sees.
 *
 * For each change in changes.php: the tool's answer comes from a small table. Then the same statement runs exactly as it
 * is written on a large table, while writer.php keeps changing rows. Prints one JSON line for each run.
 *
 *   php experiments/measure.php ROWS REPEATS [FILE WITH CHANGES]
 */

use Rehearsal\Method;
use Rehearsal\Server;
use Rehearsal\Statement;

require __DIR__ . '/../vendor/autoload.php';

$rows = (int) ($argv[1] ?? 300000);
$repeats = (int) ($argv[2] ?? 1);
$dsn = getenv('REHEARSAL_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('REHEARSAL_USER') ?: 'root';
$password = getenv('REHEARSAL_PASSWORD') ?: '';
$server = new Server($dsn, $user, $password);
$db = $server->db;
$database = 'rehearsal_measure';

$create = static function (int $rows) use ($db): void {
    $db->exec('DROP TABLE IF EXISTS items, owners');
    $db->exec('CREATE TABLE owners (id INT NOT NULL PRIMARY KEY)');
    $db->exec("CREATE TABLE items (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50) NOT NULL, code CHAR(8) NOT NULL, qty INT NOT NULL,
        price DECIMAL(10, 2) NOT NULL, status ENUM('new', 'used') NOT NULL, note VARCHAR(100) NULL, owner INT NOT NULL,
        filler CHAR(120) NOT NULL, INDEX by_name (name)) CHARACTER SET utf8mb4");
    $db->exec('INSERT INTO owners VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9)');
    $db->exec("INSERT INTO items (id, name, code, qty, price, status, note, owner, filler) VALUES (1, 'tool 1', '00000001', 1, 9.95, 'new', 'none', 0, 'x')");
    for ($have = 1; $have < $rows; $have *= 2) {
        $db->exec("INSERT INTO items (id, name, code, qty, price, status, note, owner, filler)
            SELECT id + $have, CONCAT('tool ', id + $have), LPAD(HEX(id + $have), 8, '0'), 1, 9.95, 'used', 'some words', id % 10, REPEAT('f', 100)
            FROM items ORDER BY id LIMIT " . min($have, $rows - $have));
    }
};

$db->exec("DROP DATABASE IF EXISTS $database");
$db->exec("CREATE DATABASE $database");
$db->exec("USE $database");
try {
    foreach (require $argv[3] ?? __DIR__ . '/changes.php' as $name => $sql) {
        $create(200);
        $statement = Statement::of($sql);
        $said = null;
        foreach (Method::inOrder($server, $statement) as $method) {
            try {
                $db->exec($statement->with($method));
                $said = $method;
                break;
            } catch (PDOException) {
            }
        }

        for ($run = 1; $run <= $repeats; $run++) {
            $create($rows);
            $actual = (int) $server->value('SELECT MAX(id) FROM items');
            $stop = tempnam(sys_get_temp_dir(), 'rehearsal');
            unlink($stop);
            $pipes = [];
            $writer = proc_open([PHP_BINARY, __DIR__ . '/writer.php', $dsn, $user, $password, $database, (string) $actual, $stop], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
            if ($writer === false) {
                throw new RuntimeException('The second program does not start');
            }
            while (!file_exists("$stop.ready")) {
                usleep(1000);
                clearstatcache();
            }
            usleep(200_000);
            $from = hrtime(true);
            $db->exec($sql);
            $to = hrtime(true);
            usleep(200_000);
            touch($stop);
            $times = json_decode((string) stream_get_contents($pipes[1]), true, 512, JSON_THROW_ON_ERROR);
            proc_close($writer);
            unlink($stop);
            unlink("$stop.ready");

            $during = array_filter($times, static fn (array $t): bool => $t[1] > $from && $t[0] < $to);
            $waits = array_map(static fn (array $t): float => ($t[1] - $t[0]) / 1e6, $during);
            echo json_encode([
                'server' => $server->name(), 'change' => $name, 'rows' => $rows, 'run' => $run,
                'said' => $said?->clause(), 'says_writes_go_on' => $said?->writesGoOn(),
                'took_ms' => round(($to - $from) / 1e6, 1),
                'longest_wait_ms' => $waits === [] ? 0 : round(max($waits), 1),
                'writes_during' => count(array_filter($during, static fn (array $t): bool => $t[0] > $from && $t[1] < $to)),
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
        }
    }
} finally {
    $db->exec("DROP DATABASE IF EXISTS $database");
}

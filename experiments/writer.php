<?php

declare(strict_types=1);

// Changes one row after the other until the file $stop exists, then prints when each write began and ended.
[, $dsn, $user, $password, $database, $rows, $stop] = $_SERVER['argv'];
$db = new PDO("$dsn;dbname=$database", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => true]);
$db->exec('SET SESSION lock_wait_timeout = 600, innodb_lock_wait_timeout = 600');
$write = $db->prepare('UPDATE items SET qty = qty + 1 WHERE id = ?');
$times = [];
touch("$stop.ready");
while (!file_exists($stop)) {
    $from = hrtime(true);
    try {
        $write->execute([random_int(1, (int) $rows)]);
        $times[] = [$from, hrtime(true)];
    } catch (PDOException) {
        // MySQL may answer "table definition has changed" once. The next write is a normal one again.
    }
    usleep(1000);
    clearstatcache();
}
echo json_encode($times);

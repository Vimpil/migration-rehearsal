<?php

declare(strict_types=1);

/*
 * Do the tests notice when the tool stops working? Each entry breaks one line of the source on purpose, runs the tests
 * and expects them to fail. The file is restored afterwards.
 *
 * It needs MariaDB 11.2 or newer, because one defect is about a method that only exists there. Use a server that you
 * throw away: one defect leaves databases named rehearsal_... behind.
 */

$sabotages = [
    'calls every method harmless' => ['src/Method.php', "return \$this->algorithm === 'INSTANT' || \$this->lock === 'NONE';", 'return true;'],
    'ignores the demanded method' => ['src/Method.php', '$statement->algorithm === null ||', 'true ||'],
    'reports what is possible instead of what happens' => ['src/Method.php', "                new self('INPLACE', 'SHARED'),\n                new self('COPY', 'NONE'),\n                new self('COPY', 'SHARED'),", "                new self('COPY', 'NONE'),\n                new self('INPLACE', 'SHARED'),\n                new self('COPY', 'SHARED'),"],
    'is silent when the server gives no answer' => ['src/Rehearsal.php', 'if ($method === null) {', 'if (false) {'],
    'takes a comment for a clause' => ['src/Statement.php', "\$hidden[] = \$m[0];\n\n                return \"\\x01\" . (count(\$hidden) - 1) . \"\\x01\";", 'return $m[0];'],
    'does not check for missing columns' => ['src/RunningRelease.php', 'if ($missing !== []) {', 'if (false) {'],
    'checks the release only once' => ['src/Rehearsal.php', '$release->checkAfter($index + 1);', '$index === 0 && $release->checkAfter(1);'],
    'keeps what the queries write' => ['src/RunningRelease.php', "\$db->exec('ROLLBACK');", "\$db->exec('COMMIT');"],
    'finds no changed values' => ['src/Contents.php', 'if ($changed > 0) {', 'if (false) {'],
    'reports a rename as a loss' => ['src/Contents.php', 'if ($filled > 0 && ', 'if (false && '],
    'calls a longer column a loss' => ['src/Contents.php', "if (\$this->isText(\$type) || \$this->isText(\$typeNow)) {\n            return \$this->asText(\$before) . ' <=> ' . \$this->asText(\$after);", "if (\$type !== \$typeNow) {\n            return '0';"],
    'does not count deleted rows' => ['src/Rehearsal.php', 'if ($rows < ($tables[$name] ?? 0)) {', 'if (false) {'],
    'overlooks locked rows' => ['src/Rehearsal.php', '$locked >= $rows / 2', '$changed >= $rows / 2'],
    'invents only different texts' => ['src/Filler.php', "\$this->random->getInt(1, max(1, intdiv(\$this->rows, 20)))", '$number'],
    'invents no decimals' => ['src/Filler.php', '$this->random->getInt(1, 9);', "'0';"],
    'does not compare data after the way back' => ['src/Rehearsal.php', "foreach (\$original->compare(\$table)['lost'] as \$text) {", 'foreach ([] as $text) {'],
    'does not compare the structure after the way back' => ['src/Rehearsal.php', 'foreach (array_diff($is, $was) as $line) {', 'foreach ([] as $line) {'],
    'accepts a server with other data' => ['src/Server.php', 'if ($others !== []) {', 'if (false) {'],
    'lets a dump choose its database' => ['src/Rehearsal.php', "\$others->refuse([...array_column(\$schema, 'sql'), ...array_column(\$queries, 'sql')]);", ''],
    'lets a migration change another database' => ['src/Rehearsal.php', '$others->refuse([...$up, ...$down]);', ''],
    'leaves its databases behind' => ['src/Place.php', '$db->exec("DROP DATABASE IF EXISTS `$database`");', ''],
    'leaves its account behind' => ['src/Place.php', '$db->exec("DROP USER $this->account");', ''],
    'works with the rights of the owner' => ['src/Rehearsal.php', '$this->server = $place->open();', "\$place->open(); \$this->server = \$this->owner; \$this->server->db->exec(\"USE `\$place->name`\");"],
    'gives its account rights everywhere' => ['src/Place.php', 'GRANT PROCESS ON', 'GRANT ALL PRIVILEGES ON'],
    'accepts rights for everybody' => ['src/Place.php', 'if ($more !== []) {', 'if (false) {'],
    'overlooks rights that are not active yet' => ['src/Place.php', "foreach (\$inside->column('SHOW GRANTS') as \$grant) {", 'foreach ([] as $grant) {'],
    'lets _ stand for any character' => ['src/Place.php', "return addcslashes(\$database, '_%');", 'return $database;'],
    'waits for its own connection' => ['src/Place.php', "\$db->exec('KILL ' . (int) \$id);", ''],
    'keeps quiet about what is left' => ['src/Place.php', 'if ($left !== []) {', 'if (false) {'],
    'always reports success' => ['bin/rehearse', '=== [] ? 0 : 1', '=== [] ? 0 : 0'],
];

chdir(dirname(__DIR__));
$unnoticed = 0;
foreach ($sabotages as $name => [$file, $good, $bad]) {
    $source = (string) file_get_contents($file);
    if (substr_count($source, $good) !== 1) {
        echo "OUTDATED   $name: the line is not in $file exactly once\n";
        $unnoticed++;
        continue;
    }
    try {
        file_put_contents($file, str_replace($good, $bad, $source));
        exec(escapeshellarg(PHP_BINARY) . ' vendor/bin/phpunit --stop-on-defect --do-not-cache-result 2>&1', $output, $code);
    } finally {
        file_put_contents($file, $source);
    }
    echo $code === 0 ? 'UNNOTICED  ' : 'noticed    ', $name, "\n";
    $unnoticed += (int) ($code === 0);
}
echo $unnoticed === 0 ? "\nAll " . count($sabotages) . " sabotages were noticed.\n" : "\n$unnoticed not noticed.\n";
exit($unnoticed === 0 ? 0 : 1);

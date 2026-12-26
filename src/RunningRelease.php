<?php

declare(strict_types=1);

namespace Rehearsal;

use PDOException;

/**
 * The queries of the release that is still running while the schema changes under it. Each one runs inside a
 * transaction that is rolled back, before the migration and again after every statement of it.
 */
final class RunningRelease
{
    /** @var array<string, array{sql: string, columns: list<string>, rows: list<array<string, string|null>>, changed: int}> */
    private array $queries = [];

    /** @var array<string, array{since: int, error: string, again: ?int}> */
    private array $broken = [];

    /** @var array<string, array{since: int, text: string}> */
    private array $different = [];

    /** @param list<array{name: ?string, sql: string}> $queries */
    public function __construct(private readonly Server $server, array $queries)
    {
        foreach ($queries as $query) {
            $sql = $this->fillIn($query['sql']);
            $name = $query['name'] ?? Statement::of($query['sql'])->short(60);
            try {
                $this->queries[$name] = ['sql' => $sql] + $this->run($sql);
            } catch (PDOException $e) {
                throw new CannotRehearse("The query \"$name\" does not work before the migration either: " . self::message($e), 0, $e);
            }
        }
    }

    public function count(): int
    {
        return count($this->queries);
    }

    public function checkAfter(int $statement): void
    {
        foreach ($this->queries as $name => $query) {
            try {
                $now = $this->run($query['sql']);
            } catch (PDOException $e) {
                if (!isset($this->broken[$name]) || $this->broken[$name]['again'] !== null) {
                    $this->broken[$name] ??= ['since' => $statement, 'error' => self::message($e), 'again' => null];
                    $this->broken[$name]['again'] = null;
                }
                continue;
            }
            $missing = array_diff($query['columns'], $now['columns']);
            if ($missing !== []) {
                $this->broken[$name] ??= ['since' => $statement, 'error' => 'the result has no "' . implode('", "', $missing) . '" any more', 'again' => null];
                continue;
            }
            if (isset($this->broken[$name])) {
                $this->broken[$name]['again'] ??= $statement;
            }
            $this->different[$name] ??= $this->difference($query, $now, $statement);
            if ($this->different[$name]['text'] === '') {
                unset($this->different[$name]);
            }
        }
    }

    /** @return list<Finding> */
    public function findings(): array
    {
        $findings = [];
        foreach ($this->broken as $name => $b) {
            $findings[] = new Finding(
                Finding::BREAKS,
                sprintf('"%s": %s%s', $name, $b['error'], $b['again'] === null ? '' : " (works again after statement {$b['again']})"),
                $b['since'],
            );
        }
        foreach ($this->different as $name => $d) {
            $findings[] = new Finding(Finding::NOTE, sprintf('"%s" %s', $name, $d['text']), $d['since']);
        }

        return $findings;
    }

    /**
     * @param array{columns: list<string>, rows: list<array<string, string|null>>, changed: int} $before
     * @param array{columns: list<string>, rows: list<array<string, string|null>>, changed: int} $now
     * @return array{since: int, text: string}
     */
    private function difference(array $before, array $now, int $statement): array
    {
        $text = '';
        $more = array_diff($now['columns'], $before['columns']);
        if ($more !== []) {
            $text = 'also returns "' . implode('", "', $more) . '" now';
        } elseif ($before['changed'] !== $now['changed']) {
            $text = "changes {$now['changed']} rows instead of {$before['changed']}";
        } elseif (self::sorted($before['rows']) !== self::sorted($now['rows'])) {
            $text = 'works, but returns other values';
        }

        return ['since' => $statement, 'text' => $text];
    }

    /** @return array{columns: list<string>, rows: list<array<string, string|null>>, changed: int} */
    private function run(string $sql): array
    {
        $db = $this->server->db;
        $db->exec('START TRANSACTION');
        try {
            $statement = $db->query($sql);
            assert($statement !== false);
            $columns = [];
            for ($i = 0; $i < $statement->columnCount(); $i++) {
                $columns[] = (string) ($statement->getColumnMeta($i)['name'] ?? $i);
            }
            /** @var list<array<string, string|null>> $rows */
            $rows = $columns === [] ? [] : $statement->fetchAll();

            return ['columns' => $columns, 'rows' => $rows, 'changed' => $columns === [] ? $statement->rowCount() : 0];
        } finally {
            $db->exec('ROLLBACK');
        }
    }

    /** Replaces {table.column} by a value that exists, always the same one. */
    private function fillIn(string $sql): string
    {
        return preg_replace_callback('/\{(\w+)\.(\w+)\}/', function (array $m): string {
            $value = $this->server->value(sprintf(
                'SELECT %1$s FROM %2$s WHERE %1$s IS NOT NULL ORDER BY %1$s LIMIT 1 OFFSET %3$d',
                Server::quoteName($m[2]),
                Server::quoteName($m[1]),
                intdiv((int) $this->server->value('SELECT COUNT(' . Server::quoteName($m[2]) . ') FROM ' . Server::quoteName($m[1])), 2),
            ));
            if ($value === null) {
                throw new CannotRehearse("No value for {$m[0]}: the table has no rows");
            }

            return $this->server->db->quote($value);
        }, $sql) ?? $sql;
    }

    /**
     * @param list<array<string, string|null>> $rows
     * @return list<string>
     */
    private static function sorted(array $rows): array
    {
        $lines = array_map(serialize(...), $rows);
        sort($lines);

        return $lines;
    }

    public static function message(PDOException $e): string
    {
        return (string) ($e->errorInfo[2] ?? $e->getMessage());
    }
}

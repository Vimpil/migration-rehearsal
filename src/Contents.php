<?php

declare(strict_types=1);

namespace Rehearsal;

/** Keeps copies of tables and finds out what a change did to the values in them. */
final class Contents
{
    /** @param string $database where the copies are kept */
    public function __construct(private readonly Server $server, private readonly string $database)
    {
    }

    public function keep(string $table): void
    {
        $copy = $this->copyOf($table);
        $this->server->db->exec("DROP TABLE IF EXISTS $copy");
        $this->server->db->exec("CREATE TABLE $copy AS SELECT * FROM " . Server::quoteName($table));
        $key = $this->server->primaryKeyOf($table);
        if ($key !== []) {
            $this->server->db->exec("ALTER TABLE $copy ADD PRIMARY KEY (" . implode(', ', array_map(Server::quoteName(...), $key)) . ')');
        }
    }

    /**
     * What the table lost since keep().
     *
     * @return array{lost: list<string>, renamed: array<string, string>}
     */
    public function compare(string $table, ?string $formerName = null): array
    {
        $former = $formerName ?? $table;
        $copy = $this->copyOf($former);
        $now = Server::quoteName($table);
        $before = $this->types($this->database, $former);
        $after = $this->types((string) $this->server->value('SELECT DATABASE()'), $table);
        $key = $this->server->column(
            "SELECT column_name FROM information_schema.statistics WHERE index_name = 'PRIMARY' AND table_schema = "
            . $this->server->db->quote($this->database) . ' AND table_name = ' . $this->server->db->quote($former),
        );
        $total = (int) $this->server->value("SELECT COUNT(*) FROM $copy");
        $lost = [];
        $renamed = [];

        // A key column that is gone cannot match rows any more. Then the values are compared without their rows.
        $join = $key !== [] && array_diff($key, array_keys($after)) === []
            ? implode(' AND ', array_map(static fn (string $c): string => 'b.' . Server::quoteName($c) . ' = a.' . Server::quoteName($c), $key))
            : null;

        $rowsNow = (int) $this->server->value("SELECT COUNT(*) FROM $now");
        if ($rowsNow < $total) {
            $lost[] = sprintf('%s of %s rows are gone', number_format($total - $rowsNow), number_format($total));
        }

        foreach (array_intersect_key($before, $after) as $column => $type) {
            $changed = $this->differences($copy, $now, $join, $column, $type, $column, $after[$column]);
            if ($changed > 0) {
                $lost[] = sprintf('%s: %s of %s values are different now%s', $column, number_format($changed), number_format($total), $this->example($copy, $now, $join, $column, $type, $after[$column]));
            }
        }

        $new = array_diff_key($after, $before);
        foreach (array_diff_key($before, $after) as $column => $type) {
            $filled = (int) $this->server->value('SELECT COUNT(' . Server::quoteName($column) . ") FROM $copy");
            foreach ($new as $candidate => $candidateType) {
                // The same values under a new name: renamed. Nobody has to declare it.
                if ($filled > 0 && $this->differences($copy, $now, $join, $column, $type, $candidate, $candidateType) === 0) {
                    $renamed[$column] = $candidate;
                    unset($new[$candidate]);
                    continue 2;
                }
            }
            $lost[] = sprintf('%s: the column is gone, with %s values', $column, number_format($filled));
        }

        return ['lost' => $lost, 'renamed' => $renamed];
    }

    /** @return array<string, string> column => data type */
    private function types(string $database, string $table): array
    {
        $types = [];
        foreach ($this->server->rows(
            'SELECT column_name AS name, data_type AS type FROM information_schema.columns WHERE table_schema = '
            . $this->server->db->quote($database) . ' AND table_name = ' . $this->server->db->quote($table) . ' ORDER BY ordinal_position',
        ) as $row) {
            $types[(string) $row['name']] = strtolower((string) $row['type']);
        }

        return $types;
    }

    private function differences(string $copy, string $now, ?string $join, string $column, string $type, string $columnNow, string $typeNow): int
    {
        if ($join !== null) {
            return (int) $this->server->value("SELECT COUNT(*) FROM $copy b JOIN $now a ON $join WHERE NOT ("
                . $this->same('b.' . Server::quoteName($column), $type, 'a.' . Server::quoteName($columnNow), $typeNow) . ')');
        }
        $value = fn (string $name, string $dataType): string => match (true) {
            $this->isNumber($type) && $this->isNumber($typeNow) => 'CAST(' . Server::quoteName($name) . ' AS DECIMAL(65, 12))',
            default => $this->asText(Server::quoteName($name)),
        };

        return (int) $this->server->value(sprintf(
            'SELECT COALESCE(SUM(ABS(n)), 0) FROM (SELECT SUM(n) AS n FROM (
                SELECT %s AS v, 1 AS n FROM %s UNION ALL SELECT %s, -1 FROM %s) x GROUP BY v HAVING SUM(n) > 0) y',
            $value($column, $type),
            $copy,
            $value($columnNow, $typeNow),
            $now,
        ));
    }

    private function example(string $copy, string $now, ?string $join, string $column, string $type, string $typeNow): string
    {
        if ($join === null) {
            return '';
        }
        $b = 'b.' . Server::quoteName($column);
        $a = 'a.' . Server::quoteName($column);
        $row = $this->server->rows("SELECT $b AS was, $a AS is_now FROM $copy b JOIN $now a ON $join WHERE NOT (" . $this->same($b, $type, $a, $typeNow) . ') LIMIT 1')[0] ?? null;
        $show = static fn (?string $v): string => $v === null ? 'NULL' : "'" . mb_strimwidth(mb_scrub($v), 0, 40, '...') . "'";

        return $row === null ? '' : ', for example ' . $show($row['was']) . ' became ' . $show($row['is_now']);
    }

    /** An SQL condition: both columns hold the same value, also when their types differ. */
    private function same(string $before, string $type, string $after, string $typeNow): string
    {
        $binary = static fn (string $t): bool => str_contains($t, 'binary') || str_contains($t, 'blob');
        if ($binary($type) || $binary($typeNow)) {
            return "CAST($before AS BINARY) <=> CAST($after AS BINARY)";
        }
        if ($typeNow === 'json' && $type !== 'json') {
            return "CAST($before AS JSON) <=> $after";
        }
        if ($type === $typeNow && $type === 'json') {
            return "$before <=> $after";
        }
        if ($this->isText($type) || $this->isText($typeNow)) {
            return $this->asText($before) . ' <=> ' . $this->asText($after);
        }

        return "$before <=> $after";
    }

    private function asText(string $expression): string
    {
        return "CAST($expression AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_bin";
    }

    private function isText(string $type): bool
    {
        return str_contains($type, 'char') || str_contains($type, 'text') || $type === 'enum' || $type === 'set' || $type === 'json';
    }

    private function isNumber(string $type): bool
    {
        return str_contains($type, 'int') || in_array($type, ['decimal', 'float', 'double', 'bit', 'year'], true);
    }

    private function copyOf(string $table): string
    {
        return Server::quoteName($this->database) . '.' . Server::quoteName($table);
    }
}

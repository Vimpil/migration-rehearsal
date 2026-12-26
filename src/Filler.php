<?php

declare(strict_types=1);

namespace Rehearsal;

/**
 * Fills tables with invented rows. The rows use what the column types allow: the longest text, the largest number,
 * all decimals, NULL, repeated values. A migration that only works on tidy data is meant to fail here.
 *
 * The same structure and the same seed always give the same rows.
 */
final class Filler
{
    private const BATCH = 500;

    private \Random\Randomizer $random;

    public function __construct(private readonly Server $server, private readonly int $rows, int $seed = 1)
    {
        $this->random = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
    }

    /** @return array<string, int> rows for each table afterwards */
    public function fill(): array
    {
        foreach ($this->parentsFirst($this->server->tables()) as $table) {
            $this->fillTable($table);
        }
        $count = [];
        foreach ($this->server->tables() as $table) {
            $count[$table] = (int) $this->server->value('SELECT COUNT(*) FROM ' . Server::quoteName($table));
        }

        return $count;
    }

    private function fillTable(string $table): void
    {
        $columns = [];
        foreach ($this->server->rows(
            "SELECT column_name AS name, data_type AS type, column_type AS full_type, is_nullable, character_set_name AS charset,
                    character_maximum_length AS length, numeric_precision, numeric_scale, extra,
                    COALESCE(generation_expression, '') AS expression
             FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = " . $this->server->db->quote($table) . ' ORDER BY ordinal_position',
        ) as $column) {
            if ($column['expression'] === '' && !str_contains(strtolower((string) $column['extra']), 'auto_increment')) {
                $columns[(string) $column['name']] = $column;
            }
        }
        if ($columns === []) {
            return;
        }

        $parents = $this->parentValues($table);
        $unique = array_flip($this->server->column(
            'SELECT MIN(column_name) FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND non_unique = 0 AND table_name = ' . $this->server->db->quote($table)
            . ' GROUP BY index_name HAVING COUNT(*) = 1',
        ));
        // Rows that the schema file has already inserted stay. New numbers begin well above them.
        $start = 1000 + (int) $this->server->value('SELECT COUNT(*) FROM ' . Server::quoteName($table));

        $into = 'INSERT IGNORE INTO ' . Server::quoteName($table) . ' ('
            . implode(', ', array_map(Server::quoteName(...), array_keys($columns))) . ') VALUES ';
        for ($row = 0; $row < $this->rows; $row += self::BATCH) {
            $values = [];
            for ($i = $row; $i < min($row + self::BATCH, $this->rows); $i++) {
                $cells = [];
                foreach ($columns as $name => $column) {
                    $cells[] = $this->cell($column, $i, $start, isset($unique[$name]), $parents[$name] ?? null);
                }
                $values[] = '(' . implode(', ', $cells) . ')';
            }
            // IGNORE: a combination that breaks a unique key is left out instead of stopping the whole batch.
            $this->server->db->exec($into . implode(', ', $values));
        }
    }

    /**
     * @param array<string, string|null> $column
     * @param list<string>|null $parents
     */
    private function cell(array $column, int $i, int $start, bool $unique, ?array $parents): string
    {
        $nullable = $column['is_nullable'] === 'YES';
        if ($nullable && !$unique && ($i % 9 === 4 || $parents === [])) {
            return 'NULL';
        }
        if ($parents !== null && $parents !== []) {
            return $this->server->db->quote($parents[$unique ? $i % count($parents) : $this->random->getInt(0, count($parents) - 1)]);
        }

        $number = $start + $i;
        $type = strtolower((string) $column['type']);
        $fullType = strtolower((string) $column['full_type']);
        $unsigned = str_contains($fullType, 'unsigned');

        return match (true) {
            isset(self::INTEGERS[$type]) => $this->integer($type, $fullType, $unsigned, $unique, $number, $i),
            $type === 'decimal' => $this->decimal($column, $unsigned, $unique, $number, $i),
            $type === 'float' || $type === 'double' => (string) ($unique ? $number : $this->random->getInt(0, 100000) / 7),
            $type === 'enum' || $type === 'set' => $this->oneOf($fullType, $i),
            $type === 'date' => $this->moment('Y-m-d', $unique ? $number * 1440 : null),
            $type === 'datetime' || $type === 'timestamp' => $this->moment('Y-m-d H:i:s', $unique ? $number : null),
            $type === 'time' => $this->moment('H:i:s', null),
            $type === 'year' => (string) $this->random->getInt(1990, 2030),
            $type === 'json' => $this->server->db->quote('{"n": ' . $number . '}'),
            $type === 'bit' => (string) ($i % 2),
            $type === 'uuid' => 'UUID()',
            str_contains($type, 'binary') || str_contains($type, 'blob') => $this->bytes($column, $number),
            str_contains($type, 'char') || str_contains($type, 'text') => $this->text($column, $unique, $number, $i),
            default => $nullable ? 'NULL' : 'DEFAULT',
        };
    }

    /** The largest number, signed and unsigned. PHP has no larger number than a signed BIGINT. */
    private const INTEGERS = [
        'tinyint' => [127, 255],
        'smallint' => [32_767, 65_535],
        'mediumint' => [8_388_607, 16_777_215],
        'int' => [2_147_483_647, 4_294_967_295],
        'bigint' => [PHP_INT_MAX, PHP_INT_MAX],
    ];

    private function integer(string $type, string $fullType, bool $unsigned, bool $unique, int $number, int $i): string
    {
        if ($unique) {
            return (string) $number;
        }
        if (str_starts_with($fullType, 'tinyint(1)')) {
            return (string) ($i % 2);
        }
        $largest = self::INTEGERS[$type][$unsigned ? 1 : 0] ?? 127;

        return (string) ($i === 7 ? $largest : $this->random->getInt(0, min(100, $largest)));
    }

    /** @param array<string, string|null> $column */
    private function decimal(array $column, bool $unsigned, bool $unique, int $number, int $i): string
    {
        $scale = (int) $column['numeric_scale'];
        $before = (int) $column['numeric_precision'] - $scale;
        $whole = $i === 7 ? str_repeat('9', $before) : (string) ($unique ? $number : $this->random->getInt(0, $before >= 4 ? 9999 : (int) str_repeat('9', $before)));
        $digits = '';
        for ($n = 0; $n < $scale; $n++) {
            $digits .= $this->random->getInt(1, 9);
        }
        $sign = !$unsigned && !$unique && $i % 11 === 3 ? '-' : '';

        return $sign . $whole . ($digits === '' ? '' : '.' . $digits);
    }

    private function oneOf(string $fullType, int $i): string
    {
        preg_match_all("/'(?:[^']|'')*'/", $fullType, $m);

        return $m[0] === [] ? "''" : $m[0][$i % count($m[0])];
    }

    private function moment(string $format, ?int $minutes): string
    {
        $minutes ??= $this->random->getInt(0, 2_000_000);

        return "'" . gmdate($format, 1_600_000_000 + $minutes * 60 + 37) . "'";
    }

    /** @param array<string, string|null> $column */
    private function bytes(array $column, int $number): string
    {
        return '0x' . bin2hex(substr(hash('sha256', (string) $number, true), 0, max(1, min(32, (int) $column['length']))));
    }

    private const WORDS = ['hammer', 'drill', 'saw', 'tent', 'pump', 'sander', 'level', 'anvil', 'wrench', 'chisel'];

    /** @param array<string, string|null> $column */
    private function text(array $column, bool $unique, int $number, int $i): string
    {
        $length = max(1, min(300, (int) $column['length']));
        if ($unique) {
            $digits = base_convert((string) $number, 10, 36);
            $text = $length > strlen($digits) + 8 ? self::WORDS[$i % 10] . '-' . $digits : str_pad($digits, min($length, 6), '0', STR_PAD_LEFT);
        } else {
            // About half as many different values as rows, so that repeated values are certain.
            $text = self::WORDS[$i % 10] . ' ' . $this->random->getInt(1, max(1, intdiv($this->rows, 20)));
            $text = match (true) {
                $i === 5 => '',
                $i === 7 => str_repeat('x', $length),
                $i % 13 === 6 => match ((string) $column['charset']) {
                    'utf8mb4' => 'Müller 🔧 ',
                    'ascii' => '',
                    default => 'Müller ',
                } . $text,
                default => $text,
            };
            $text = mb_substr($text, 0, $length);
        }

        return $this->server->db->quote($text);
    }

    /**
     * Existing values for the columns with a foreign key.
     *
     * @return array<string, list<string>>
     */
    private function parentValues(string $table): array
    {
        $values = [];
        foreach ($this->foreignKeys($table) as $key) {
            $values[$key['name']] = $this->server->column(sprintf(
                'SELECT DISTINCT %1$s FROM %2$s WHERE %1$s IS NOT NULL ORDER BY 1 LIMIT 1000',
                Server::quoteName($key['parent_column']),
                Server::quoteName($key['parent']),
            ));
        }

        return $values;
    }

    /** @return list<array{name: string, parent: string, parent_column: string}> */
    private function foreignKeys(string $table): array
    {
        /** @var list<array{name: string, parent: string, parent_column: string}> $keys */
        $keys = $this->server->rows(
            'SELECT column_name AS name, referenced_table_name AS parent, referenced_column_name AS parent_column
             FROM information_schema.key_column_usage
             WHERE table_schema = DATABASE() AND referenced_table_name IS NOT NULL AND table_name = ' . $this->server->db->quote($table),
        );

        return $keys;
    }

    /**
     * @param list<string> $tables
     * @return list<string>
     */
    private function parentsFirst(array $tables): array
    {
        $sorted = [];
        $visit = function (string $table, array $path) use (&$visit, &$sorted): void {
            if (in_array($table, $sorted, true) || in_array($table, $path, true)) {
                return;
            }
            foreach ($this->foreignKeys($table) as $key) {
                $visit($key['parent'], [...$path, $table]);
            }
            $sorted[] = $table;
        };
        foreach ($tables as $table) {
            $visit($table, []);
        }

        return $sorted;
    }
}

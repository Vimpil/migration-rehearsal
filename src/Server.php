<?php

declare(strict_types=1);

namespace Rehearsal;

use PDO;
use PDOException;

/** A connection to the throwaway server, and the facts about it that matter here. */
final class Server
{
    public readonly PDO $db;
    public readonly string $version;
    public readonly bool $mariaDb;

    /** @param string|null $sqlMode null keeps the setting of the server */
    public function __construct(private readonly string $dsn, string $user, #[\SensitiveParameter] string $password, private readonly ?string $sqlMode = null)
    {
        try {
            $this->db = new PDO($dsn, $user, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_STRINGIFY_FETCHES => true,
            ]);
        } catch (PDOException $e) {
            throw new CannotRehearse('No connection to the server: ' . $e->getMessage(), 0, $e);
        }
        $this->db->exec('SET NAMES utf8mb4');
        if ($sqlMode !== null) {
            $this->db->exec('SET SESSION sql_mode = ' . $this->db->quote($sqlMode));
        }
        $this->version = (string) $this->value('SELECT VERSION()');
        $this->mariaDb = stripos($this->version, 'mariadb') !== false;
    }

    /** The same server and settings, another account. */
    public function as(string $user, #[\SensitiveParameter] string $password): self
    {
        return new self($this->dsn, $user, $password, $this->sqlMode);
    }

    /** MariaDB can do this since version 11.2. */
    public function canCopyWhileOthersWrite(): bool
    {
        return $this->mariaDb && version_compare($this->version, '11.2', '>=');
    }

    /** @return non-empty-string for example "MySQL 8.4.13" */
    public function name(): string
    {
        return ($this->mariaDb ? 'MariaDB ' : 'MySQL ') . preg_replace('/-.*/', '', $this->version);
    }

    /**
     * A rehearsal fills tables, blocks them and drops them. That must never happen next to data somebody needs,
     * so a server that holds any other database is refused.
     */
    public function refuseUnlessEmpty(): void
    {
        $others = $this->column(
            "SELECT schema_name FROM information_schema.schemata
             WHERE schema_name NOT IN ('mysql', 'information_schema', 'performance_schema', 'sys')
               AND schema_name NOT LIKE 'rehearsal\\_%'
               AND EXISTS (SELECT 1 FROM information_schema.tables t WHERE t.table_schema = schema_name)",
        );
        if ($others !== []) {
            throw new CannotRehearse(sprintf(
                'This server holds other data (%s). Use an empty throwaway server, or add --shared-server if you are sure.',
                implode(', ', array_slice($others, 0, 5)),
            ));
        }
    }

    /**
     * Runs any statement, also one with a result that nobody reads.
     *
     * @return int changed rows
     */
    public function run(string $sql): int
    {
        $statement = $this->query($sql);
        $changed = $statement->rowCount();
        while ($statement->columnCount() > 0 && $statement->nextRowset()) {
            // A stored procedure can return several results.
        }
        $statement->closeCursor();

        return $changed;
    }

    public function value(string $sql): string|null
    {
        $value = $this->query($sql)->fetchColumn();

        return $value === false || $value === null ? null : (string) $value;
    }

    /** @return list<string> */
    public function column(string $sql): array
    {
        /** @var list<string> $values */
        $values = $this->query($sql)->fetchAll(PDO::FETCH_COLUMN);

        return $values;
    }

    /** @return list<array<string, string|null>> */
    public function rows(string $sql): array
    {
        /** @var list<array<string, string|null>> $rows */
        $rows = array_map(static fn (array $row): array => array_change_key_case($row), $this->query($sql)->fetchAll());

        return $rows;
    }

    /** @return list<string> the tables of the current database */
    public function tables(): array
    {
        return $this->column(
            "SELECT table_name FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name",
        );
    }

    /** @return list<string> without generated columns when $onlyStored is set */
    public function columnsOf(string $table, bool $onlyStored = false): array
    {
        return $this->column(
            'SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '
            . $this->db->quote($table) . ($onlyStored ? " AND COALESCE(generation_expression, '') = ''" : '')
            . ' ORDER BY ordinal_position',
        );
    }

    /** @return list<string> */
    public function primaryKeyOf(string $table): array
    {
        return $this->column(
            "SELECT column_name FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND index_name = 'PRIMARY' AND table_name = "
            . $this->db->quote($table) . ' ORDER BY seq_in_index',
        );
    }

    /** The structure as text, without the counter that changes with every row. */
    public function structureOf(string $table): string
    {
        $row = $this->query('SHOW CREATE TABLE ' . self::quoteName($table))->fetch(PDO::FETCH_NUM);

        return preg_replace('/ AUTO_INCREMENT=\d+/', '', is_array($row) ? (string) $row[1] : '') ?? '';
    }

    /** InnoDB gives a table a new number when it is written again from the start. */
    public function innodbId(string $table): ?string
    {
        $view = $this->mariaDb ? 'INNODB_SYS_TABLES' : 'INNODB_TABLES';
        $name = $this->value('SELECT DATABASE()') . '/' . $table;

        return $this->value("SELECT TABLE_ID FROM information_schema.$view WHERE NAME = " . $this->db->quote($name));
    }

    public static function quoteName(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    private function query(string $sql): \PDOStatement
    {
        $statement = $this->db->query($sql);
        assert($statement !== false);

        return $statement;
    }
}

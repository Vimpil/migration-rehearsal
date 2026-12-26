<?php

declare(strict_types=1);

namespace Rehearsal;

use PDOException;

/** Runs a migration once, statement by statement, and writes down what each statement does to everybody else. */
final class Rehearsal
{
    /** The server cannot use the requested method, and has changed nothing. */
    private const REFUSED = [
        1064, // a clause does not fit this kind of statement
        1800, // unknown ALGORITHM
        1845, 1846, // not supported for this change
        4092, // MySQL: no more INSTANT changes possible for this table
    ];

    /** @var list<Finding> */
    private array $findings = [];

    /** @var list<array{sql: string, method: ?string, writes: ?string, rebuilt: bool}> */
    private array $steps = [];

    /** @var list<string> tables that the running release cannot know, because the migration itself creates them */
    private array $new = [];

    /** Everything after the preparation runs here, with an account that can only reach the databases of this rehearsal. */
    private Server $server;

    public function __construct(
        private readonly Server $owner,
        private readonly int $rows = 5000,
        private readonly int $seed = 1,
    ) {
    }

    /**
     * @param list<array{name: ?string, sql: string}> $schema
     * @param list<string>|\Closure(\PDO): list<string> $migration
     * @param list<array{name: ?string, sql: string}> $queries
     * @param list<string>|\Closure(\PDO): list<string> $back
     */
    public function run(array $schema, array|\Closure $migration, array $queries = [], array|\Closure $back = []): Report
    {
        $this->findings = [];
        $this->steps = [];
        $this->new = [];
        $place = new Place($this->owner);
        try {
            $this->server = $place->open();
            $db = $this->server->db;
            $before = new Contents($this->server, $place->name . '_before');
            $original = new Contents($this->server, $place->name . '_original');

            $others = OtherDatabases::on($this->owner, $place);
            $others->refuse([...array_column($schema, 'sql'), ...array_column($queries, 'sql')]);
            foreach ($schema as $statement) {
                try {
                    $this->server->run($statement['sql']);
                } catch (PDOException $e) {
                    throw new CannotRehearse('The schema does not load: ' . RunningRelease::message($e) . ' in: ' . Statement::of($statement['sql'])->short(), 0, $e);
                }
            }
            $filled = (new Filler($this->server, $this->rows, $this->seed))->fill();
            foreach ($filled as $table => $count) {
                if ($count === 0) {
                    $this->findings[] = new Finding(Finding::NOTE, "$table has no rows: nothing can be said about its data");
                }
            }
            $structures = [];
            foreach (array_keys($filled) as $table) {
                $original->keep($table);
                $structures[$table] = $this->server->structureOf($table);
            }

            $release = new RunningRelease($this->server, $queries);
            $up = $migration instanceof \Closure ? $migration($db) : $migration;
            // Laravel computes the way back from the names in the file, so it can be asked for before the way there.
            $down = $back instanceof \Closure ? $back($db) : $back;
            $others->refuse([...$up, ...$down]);

            $finished = true;
            foreach ($up as $index => $sql) {
                if (!$this->step($index + 1, Statement::of($sql), $before, count($up))) {
                    $finished = false;
                    break;
                }
                $release->checkAfter($index + 1);
            }
            array_push($this->findings, ...$release->findings());
            if ($finished && $down !== []) {
                $this->goBack($down, $original, $structures);
            }

            return new Report($this->server->name(), $filled, $release->count(), $this->steps, $this->findings, $down !== []);
        } finally {
            $place->remove();
        }
    }

    /** @return bool false when the migration cannot go on */
    private function step(int $number, Statement $statement, Contents $before, int $of): bool
    {
        $table = $statement->table;
        $tables = $this->rowsInTables();
        $ids = [];
        foreach (array_keys($tables) as $name) {
            $ids[$name] = $this->server->innodbId($name);
        }
        $known = $table !== null && isset($tables[$table]);
        if ($known && $statement->changesStructure()) {
            $before->keep($table);
        }

        try {
            $method = null;
            if ($statement->changesStructure()) {
                $method = $this->change($statement);
            } elseif ($statement->kind === 'rows') {
                $this->changeRows($number, $statement, $tables);
            } else {
                $this->server->run($statement->sql);
            }
        } catch (PDOException $e) {
            $done = $number - 1;
            $this->steps[] = ['sql' => $statement->sql, 'method' => null, 'writes' => null, 'rebuilt' => false];
            $this->findings[] = new Finding(Finding::STOPS, RunningRelease::message($e)
                . ($done > 0 ? sprintf('. %d of %d statements are already in the database, and the server does not take them back', $done, $of) : ''), $number);

            return false;
        }

        $now = $this->rowsInTables();
        $appeared = array_keys(array_diff_key($now, $tables));
        $renamedTo = [];
        foreach (array_diff_key($tables, $now) as $name => $rows) {
            $new = $ids[$name] === null ? false : array_search($ids[$name], array_map($this->server->innodbId(...), array_combine(array_keys($now), array_keys($now))), true);
            if ($new !== false) {
                $renamedTo[$name] = $new;
                $this->findings[] = new Finding(Finding::NOTE, "$name is called $new now", $number);
            } else {
                $this->findings[] = new Finding(Finding::LOSES, sprintf('the table %s is gone, with %s rows', $name, number_format($rows)), $number);
            }
        }

        array_push($this->new, ...array_diff($appeared, $renamedTo));

        $rebuilt = false;
        if ($known && $statement->changesStructure()) {
            $name = $renamedTo[$table] ?? $table;
            if (isset($now[$name])) {
                $rebuilt = $this->server->innodbId($name) !== $ids[$table];
                $result = $before->compare($name, $table);
                foreach ($result['lost'] as $text) {
                    $this->findings[] = new Finding(Finding::LOSES, "$table.$text", $number);
                }
                foreach ($result['renamed'] as $from => $to) {
                    $this->findings[] = new Finding(Finding::NOTE, "$table.$from is called $to now, with the same values", $number);
                }
            }
        } else {
            foreach ($now as $name => $rows) {
                if ($rows < ($tables[$name] ?? 0)) {
                    $this->findings[] = new Finding(Finding::LOSES, sprintf('%s of %s rows of %s are gone', number_format($tables[$name] - $rows), number_format($tables[$name]), $name), $number);
                }
            }
        }

        $writes = null;
        if ($statement->changesStructure() && !in_array($table, $this->new, true)) {
            $writes = $method === null ? 'unknown' : ($method->writesGoOn() ? 'go on' : 'wait');
            if ($method === null) {
                $this->findings[] = new Finding(Finding::BLOCKS, 'the server accepts no ALGORITHM clause here, so whether writes go on is unknown. Assume that they wait', $number);
            } elseif (!$method->writesGoOn()) {
                $this->findings[] = new Finding(Finding::BLOCKS, sprintf(
                    'writes to %s wait until the whole %s. The server uses %s%s',
                    $table,
                    $rebuilt ? 'table is copied' : 'change is finished',
                    $method->clause(),
                    $method->algorithm !== 'COPY' && $statement->algorithm === null && $this->server->canCopyWhileOthersWrite()
                        ? '. Try to demand ALGORITHM=COPY, LOCK=NONE' : '',
                ), $number);
            }
        }
        $this->steps[] = ['sql' => $statement->sql, 'method' => $method?->clause(), 'writes' => $writes, 'rebuilt' => $rebuilt];

        return true;
    }

    /** Changes a table with the most harmless method that the server accepts. */
    private function change(Statement $statement): ?Method
    {
        foreach (Method::inOrder($this->server, $statement) as $method) {
            try {
                $this->server->run($statement->with($method));

                return $method;
            } catch (PDOException $e) {
                if (!in_array($e->errorInfo[1] ?? 0, self::REFUSED, true)) {
                    throw $e;
                }
            }
        }
        $this->server->run($statement->sql);

        return null;
    }

    /** @param array<string, int> $tables */
    private function changeRows(int $number, Statement $statement, array $tables): void
    {
        $db = $this->server->db;
        $db->exec('START TRANSACTION');
        try {
            $changed = $this->server->run($statement->sql);
            // The server refreshes this view at most ten times a second.
            usleep(150_000);
            $locked = (int) $this->server->value('SELECT trx_rows_locked FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id = CONNECTION_ID()');
            $db->exec('COMMIT');
        } catch (PDOException $e) {
            $db->exec('ROLLBACK');
            throw $e;
        }

        $rows = $tables[$statement->table ?? ''] ?? 0;
        $isInsert = preg_match('/^(?:INSERT|REPLACE)/i', $statement->sql) === 1;
        if (!$isInsert && $rows >= 100 && $locked >= $rows / 2) {
            $this->findings[] = new Finding(Finding::BLOCKS, sprintf(
                'changes %s of %s rows, but locks %s until it is finished. Work in small batches%s',
                number_format($changed),
                number_format($rows),
                $locked >= $rows ? 'all of them' : 'about ' . number_format($locked),
                $changed < $rows / 2 ? ', and give the condition an index' : '',
            ), $number);
        } else {
            $this->findings[] = new Finding(Finding::NOTE, sprintf('%s rows %s', number_format($changed), $isInsert ? 'inserted' : 'changed'), $number);
        }
    }

    /**
     * @param list<string> $down
     * @param array<string, string> $structures
     */
    private function goBack(array $down, Contents $original, array $structures): void
    {
        foreach ($down as $sql) {
            try {
                $this->server->run($sql);
            } catch (PDOException $e) {
                $this->findings[] = new Finding(Finding::NO_RETURN, 'the way back stops at "' . Statement::of($sql)->short(60) . '": ' . RunningRelease::message($e));

                return;
            }
        }
        $now = $this->server->tables();
        foreach (array_diff($now, array_keys($structures)) as $table) {
            $this->findings[] = new Finding(Finding::NO_RETURN, "$table is still there after the way back");
        }
        foreach ($structures as $table => $structure) {
            if (!in_array($table, $now, true)) {
                $this->findings[] = new Finding(Finding::NO_RETURN, "$table is missing after the way back");
                continue;
            }
            foreach ($original->compare($table)['lost'] as $text) {
                $this->findings[] = new Finding(Finding::NO_RETURN, "$table.$text after the way back");
            }
            $was = array_map(static fn (string $l): string => trim($l, " ,\r"), explode("\n", $structure));
            $is = array_map(static fn (string $l): string => trim($l, " ,\r"), explode("\n", $this->server->structureOf($table)));
            foreach (array_diff($was, $is) as $line) {
                $this->findings[] = new Finding(Finding::NO_RETURN, "$table is not the same after the way back. It had: $line");
            }
            foreach (array_diff($is, $was) as $line) {
                $this->findings[] = new Finding(Finding::NO_RETURN, "$table has something new after the way back: $line");
            }
        }
    }

    /** @return array<string, int> */
    private function rowsInTables(): array
    {
        $count = [];
        foreach ($this->server->tables() as $table) {
            $count[$table] = (int) $this->server->value('SELECT COUNT(*) FROM ' . Server::quoteName($table));
        }

        return $count;
    }
}

<?php

declare(strict_types=1);

namespace Rehearsal;

use PDOException;

/**
 * Three new databases for one rehearsal, and an account that can reach nothing else.
 *
 * The files of a rehearsal may contain any SQL. Whether a statement leaves the rehearsal is therefore decided by the
 * server when it runs, and not by this tool when it reads the text.
 */
final class Place
{
    public readonly string $name;

    /** @var list<string> only what this object has created itself */
    private array $databases = [];

    private ?string $account = null;

    public function __construct(private readonly Server $owner)
    {
        $this->name = 'rehearsal_' . bin2hex(random_bytes(6));
    }

    /** @return Server the same server, seen by the account of the rehearsal, in its main database */
    public function open(): Server
    {
        $db = $this->owner->db;
        // As the server sees us. An account for every host would lose against a nameless account for this one.
        $host = $db->quote((string) $this->owner->value("SELECT SUBSTRING_INDEX(USER(), '@', -1)"));
        $password = bin2hex(random_bytes(12)) . '-Aa1';
        try {
            foreach (['', '_before', '_original'] as $suffix) {
                $db->exec("CREATE DATABASE `$this->name$suffix` CHARACTER SET utf8mb4");
                $this->databases[] = $this->name . $suffix;
            }
            $account = "'$this->name'@$host";
            $db->exec("CREATE USER $account IDENTIFIED BY " . $db->quote($password));
            $this->account = $account;
            // Only for looking: which rows are locked, and whether a table was written again.
            $db->exec("GRANT PROCESS ON *.* TO $account");
            foreach ($this->databases as $database) {
                // In a grant, _ stands for any character.
                $db->exec('GRANT ALL PRIVILEGES ON `' . self::literally($database) . "`.* TO $account");
            }
        } catch (PDOException $e) {
            throw new CannotRehearse('The account in REHEARSAL_USER must be able to create databases and accounts, like root on a throwaway server: ' . RunningRelease::message($e), 0, $e);
        }
        $inside = $this->owner->as($this->name, $password);
        // The server only shows databases in which this account may do something. More than ours means: rights for everybody.
        $more = array_diff($inside->column('SELECT schema_name FROM information_schema.schemata'), $this->databases, ['information_schema', 'performance_schema']);
        if ($more !== []) {
            throw new CannotRehearse('On this server every account has rights in: ' . implode(', ', $more) . '. The rehearsal could change it. Use another server, or take these rights away.');
        }
        // Rights that are not active yet count too: a file could switch them on with SET ROLE.
        $expected = implode('|', array_map(static fn (string $d): string => preg_quote(self::literally($d), '/'), $this->databases));
        foreach ($inside->column('SHOW GRANTS') as $grant) {
            if (preg_match("/^GRANT (?:(?:USAGE|PROCESS) ON \\*\\.\\*|ALL PRIVILEGES ON `(?:$expected)`\\.\\*) TO /", $grant) !== 1) {
                throw new CannotRehearse("On this server every account gets more than it needs: $grant. The rehearsal could use it. Use another server, or take this away.");
            }
        }
        $inside->db->exec("USE `$this->name`");

        return $inside;
    }

    /** @throws CannotRehearse when something is left on the server */
    public function remove(): void
    {
        $db = $this->owner->db;
        // A file may have left locks or an open transaction behind, and dropping would wait for them.
        if ($this->account !== null) {
            foreach ($this->owner->column('SELECT id FROM information_schema.processlist WHERE user = ' . $db->quote($this->name)) as $id) {
                try {
                    $db->exec('KILL ' . (int) $id);
                } catch (PDOException) {
                    // It has ended by itself.
                }
            }
        }
        $wait = (int) $this->owner->value('SELECT @@SESSION.lock_wait_timeout');
        $db->exec('SET SESSION lock_wait_timeout = 15');
        $left = [];
        foreach ($this->databases as $database) {
            try {
                $db->exec("DROP DATABASE IF EXISTS `$database`");
            } catch (PDOException $e) {
                $left[] = "the database $database (" . RunningRelease::message($e) . ')';
            }
        }
        if ($this->account !== null) {
            try {
                $db->exec("DROP USER $this->account");
            } catch (PDOException $e) {
                $left[] = "the account $this->account (" . RunningRelease::message($e) . ')';
            }
        }
        $db->exec("SET SESSION lock_wait_timeout = $wait");
        if ($left !== []) {
            throw new CannotRehearse('Remove by hand, this could not be removed: ' . implode(', ', $left));
        }
    }

    private static function literally(string $database): string
    {
        return addcslashes($database, '_%');
    }
}

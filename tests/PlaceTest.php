<?php

declare(strict_types=1);

namespace Rehearsal\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use Rehearsal\CannotRehearse;
use Rehearsal\Rehearsal;

/**
 * The files of a rehearsal may hold any SQL. OtherDatabases reads the text and misses all of these on purpose here:
 * the server itself has to refuse them, because the account of the rehearsal has no rights elsewhere.
 */
final class PlaceTest extends RehearsalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['CREATE DATABASE IF NOT EXISTS precious', 'CREATE TABLE IF NOT EXISTS precious.t (id INT)', 'DELETE FROM precious.t', 'INSERT INTO precious.t VALUES (1), (2)'] as $sql) {
            $this->server->db->exec($sql);
        }
    }

    protected function tearDown(): void
    {
        $this->server->db->exec('DROP DATABASE IF EXISTS precious');
    }

    /** @param list<string> $migration */
    #[TestWith([['DROP TABLE precious/**/.t']])]
    #[TestWith([['DROP TABLE `precious` /* x */ .t']])]
    #[TestWith([["DROP TABLE precious -- x\n.t"]])]
    #[TestWith([['/**/ USE precious', 'DROP TABLE t']])]
    #[TestWith([['DROP /**/ DATABASE precious']])]
    #[TestWith([["SET SESSION sql_mode = 'ANSI_QUOTES'", 'DROP TABLE "precious".t']])]
    #[TestWith([["SET @s = CONCAT('DROP TABLE prec', 'ious.t')", 'PREPARE p FROM @s', 'EXECUTE p']])]
    #[TestWith([["SELECT CONCAT('DELETE FROM prec', 'ious.t') INTO @s", 'PREPARE p FROM @s', 'EXECUTE p']])]
    #[TestWith([["CREATE PROCEDURE p() BEGIN SET @s = CONCAT('DROP TABLE prec', 'ious.t'); PREPARE q FROM @s; EXECUTE q; END", 'CALL p()']])]
    #[TestWith([['ALTER TABLE tools RENAME TO precious/**/.tools']])]
    #[TestWith([['CREATE VIEW v AS SELECT * FROM precious/**/.t']])]
    #[TestWith([['GRANT ALL ON *.* TO CURRENT_USER()']])]
    #[TestWith([['SET GLOBAL max_connections = 77']])]
    #[TestWith([["CREATE USER left_behind@localhost IDENTIFIED BY 'Left-behind-1'"]])]
    #[TestWith([['CREATE DATABASE/**/precious_too']])]
    #[TestWith([["SELECT 1 INTO OUTFILE '/tmp/rehearsal-left-behind'"]])]
    public function testTheServerRefusesWhatLeavesTheRehearsal(array $migration): void
    {
        $before = $this->outside();
        try {
            $report = (new Rehearsal($this->server, 5))->run([['name' => null, 'sql' => rtrim(self::TOOLS, ';')]], $migration);
            $this->assertProblems(['stops'], $report);
        } catch (CannotRehearse) {
            // Also good, for example when the text already shows it.
        }
        $this->assertSame($before, $this->outside());
    }

    /** The structure and the queries run with the same account as the migration. */
    public function testTheOtherFilesCannotLeaveItEither(): void
    {
        $before = $this->outside();
        foreach (['schema', 'queries', 'back'] as $file) {
            $sql = ['schema' => self::TOOLS, 'queries' => '', 'back' => ''];
            $sql[$file] .= "SET @s = CONCAT('DROP TABLE prec', 'ious.t'); PREPARE p FROM @s; EXECUTE p;";
            try {
                $report = $this->rehearse('ALTER TABLE tools ADD COLUMN a INT NULL', $sql['queries'], $sql['back'], $sql['schema']);
                $this->assertFinding('no-return', 'denied', $report);
            } catch (CannotRehearse $e) {
                $this->assertStringContainsString('denied', $e->getMessage());
            }
        }
        $this->assertSame($before, $this->outside());
    }

    public function testRefusesAServerWhereEverybodyHasRights(): void
    {
        $db = $this->server->db;
        if ($this->server->mariaDb) {
            if (version_compare($this->server->version, '10.11', '<')) {
                $this->markTestSkipped('MariaDB can give rights to everybody (PUBLIC) since 10.11');
            }
            [$give, $take, $why] = [['GRANT ALL ON precious.* TO PUBLIC'], ['REVOKE ALL ON precious.* FROM PUBLIC'], 'precious'];
        } else {
            // MySQL has no PUBLIC. A mandatory role is the same thing, and its rights are not active at first.
            [$give, $take, $why] = [
                ['CREATE ROLE everyone', 'GRANT ALL ON precious.* TO everyone', "SET GLOBAL mandatory_roles = 'everyone'"],
                ["SET GLOBAL mandatory_roles = ''", 'DROP ROLE everyone'],
                'everyone',
            ];
        }
        array_map($db->exec(...), $give);
        $before = $this->outside();
        try {
            $report = (new Rehearsal($this->server, 5))->run([['name' => null, 'sql' => rtrim(self::TOOLS, ';')]], ['SET ROLE ALL', 'DROP TABLE precious/**/.t']);
            $this->fail("The rehearsal must refuse this server:\n" . $report->text());
        } catch (CannotRehearse $e) {
            $this->assertStringContainsString($why, $e->getMessage());
            $this->assertSame($before, $this->outside());
        } finally {
            array_map($db->exec(...), $take);
        }
    }

    /**
     * A file may leave locks behind. Cleaning up must not wait for them.
     *
     * @param list<string> $migration
     */
    #[TestWith([['LOCK TABLES tools WRITE']])]
    #[TestWith([['SET autocommit = 0', "UPDATE tools SET remark = 'x'"]])]
    #[TestWith([["XA START 'open'", "UPDATE tools SET remark = 'x'"]])]
    public function testLeavesNothingBehindWhenAFileKeepsALock(array $migration): void
    {
        $this->server->db->exec('SET SESSION lock_wait_timeout = 5');
        $before = $this->leftOver();

        (new Rehearsal($this->server, 5))->run([['name' => null, 'sql' => rtrim(self::TOOLS, ';')]], $migration);

        $this->assertSame($before, $this->leftOver());
    }

    /** A prepared XA transaction outlives its connection. Nothing may end it, so the tool says what is left. */
    public function testSaysWhatItCouldNotRemove(): void
    {
        $before = $this->leftOver();
        try {
            (new Rehearsal($this->server, 5))->run(
                [['name' => null, 'sql' => rtrim(self::TOOLS, ';')]],
                ["CREATE PROCEDURE p() BEGIN XA START 'kept'; UPDATE tools SET remark = 'x'; XA END 'kept'; XA PREPARE 'kept'; END", 'CALL p()'],
            );
            $this->fail('A prepared transaction keeps its locks');
        } catch (CannotRehearse $e) {
            $this->assertStringContainsString('Remove by hand', $e->getMessage());
        } finally {
            $this->server->db->exec("XA ROLLBACK 'kept'");
            foreach (array_diff($this->leftOver(), $before) as $name) {
                str_contains($name, 'rehearsal') && $this->server->db->exec("DROP DATABASE IF EXISTS `$name`");
                $hosts = $this->server->column('SELECT host FROM mysql.user WHERE user = ' . $this->server->db->quote($name));
                foreach ($hosts as $host) {
                    $this->server->db->exec('DROP USER ' . $this->server->db->quote($name) . '@' . $this->server->db->quote($host));
                }
            }
        }
    }

    /** In a grant, _ stands for any character, unless it is escaped. */
    public function testCannotMakeADatabaseBesideItsOwn(): void
    {
        $migration = ["SET @s = CONCAT('CREATE DATA', 'BASE `', REPLACE(DATABASE(), '_', 'Q'), '`')", 'PREPARE p FROM @s', 'EXECUTE p'];
        $before = $this->leftOver();

        $report = (new Rehearsal($this->server, 5))->run([['name' => null, 'sql' => rtrim(self::TOOLS, ';')]], $migration);

        $this->assertProblems(['stops'], $report);
        $this->assertSame($before, $this->leftOver());
    }

    /** @return list<string> databases and accounts of rehearsals */
    private function leftOver(): array
    {
        return [
            ...$this->server->column("SELECT schema_name FROM information_schema.schemata WHERE schema_name LIKE 'rehearsal%' ORDER BY 1"),
            ...$this->server->column("SELECT user FROM mysql.user WHERE user LIKE 'rehearsal%' ORDER BY 1"),
        ];
    }

    /** Such a right shows in no list of databases, only in the grants of the account. */
    public function testRefusesAServerWhereEveryAccountMayDoMore(): void
    {
        $db = $this->server->db;
        if ($this->server->mariaDb) {
            if (version_compare($this->server->version, '10.11', '<')) {
                $this->markTestSkipped('MariaDB can give rights to everybody (PUBLIC) since 10.11');
            }
            [$give, $take] = [['GRANT RELOAD ON *.* TO PUBLIC'], ['REVOKE RELOAD ON *.* FROM PUBLIC']];
        } else {
            [$give, $take] = [
                ['CREATE ROLE reloaders', 'GRANT RELOAD ON *.* TO reloaders', "SET GLOBAL mandatory_roles = 'reloaders'"],
                ["SET GLOBAL mandatory_roles = ''", 'DROP ROLE reloaders'],
            ];
        }
        array_map($db->exec(...), $give);
        try {
            $this->rehearse('ALTER TABLE tools ADD COLUMN a INT NULL');
            $this->fail('The rehearsal must refuse this server');
        } catch (CannotRehearse $e) {
            $this->assertStringContainsString('every account gets more than it needs', $e->getMessage());
        } finally {
            array_map($db->exec(...), $take);
        }
    }

    /** SHOW GRANTS does not list what the account without a name may do, although every account may do it too. */
    public function testRefusesAServerWhereTheNamelessAccountHasRights(): void
    {
        $db = $this->server->db;
        $nameless = "''@" . $db->quote((string) $this->server->value("SELECT SUBSTRING_INDEX(USER(), '@', -1)"));
        $db->exec("CREATE USER $nameless IDENTIFIED BY 'Nameless-password-1'");
        $db->exec("GRANT ALL PRIVILEGES ON precious.* TO $nameless");
        try {
            $this->rehearse('ALTER TABLE tools ADD COLUMN a INT NULL');
            $this->fail('The rehearsal must refuse this server');
        } catch (CannotRehearse $e) {
            $this->assertStringContainsString('every account has rights in: precious', $e->getMessage());
        } finally {
            $db->exec("DROP USER $nameless");
        }
    }

    public function testSaysWhichRightsAreMissing(): void
    {
        $db = $this->server->db;
        $host = $db->quote((string) $this->server->value("SELECT SUBSTRING_INDEX(USER(), '@', -1)"));
        $db->exec("CREATE USER 'weak'@$host IDENTIFIED BY 'Weak-password-1'");
        $db->exec("GRANT ALL PRIVILEGES ON `rehearsal\\_%`.* TO 'weak'@$host");
        $before = $this->outside();
        try {
            (new Rehearsal($this->server->as('weak', 'Weak-password-1'), 5))->run([['name' => null, 'sql' => rtrim(self::TOOLS, ';')]], []);
            $this->fail('This account cannot create accounts');
        } catch (CannotRehearse $e) {
            $this->assertStringContainsString('must be able to create databases and accounts', $e->getMessage());
            $this->assertSame($before, $this->outside(), 'what was already created is gone again');
        } finally {
            $db->exec("DROP USER 'weak'@$host");
        }
    }

    /** @return list<string> everything on the server that a rehearsal must leave as it was. Other rehearsals may run beside this one */
    private function outside(): array
    {
        return [
            ...$this->server->column("SELECT schema_name FROM information_schema.schemata WHERE schema_name NOT LIKE 'rehearsal\\_%' OR schema_name IN (SELECT DISTINCT table_schema FROM information_schema.tables WHERE table_name = 'tools') ORDER BY 1"),
            ...$this->server->column("SELECT CONCAT(user, '@', host) FROM mysql.user ORDER BY 1"),
            ...$this->server->column("SELECT table_name FROM information_schema.tables WHERE table_schema = 'precious' ORDER BY 1"),
            (string) $this->server->value('SELECT COUNT(*) FROM precious.t'),
            (string) $this->server->value('SELECT @@GLOBAL.max_connections'),
        ];
    }
}

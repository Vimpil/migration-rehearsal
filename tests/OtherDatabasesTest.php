<?php

declare(strict_types=1);

namespace Rehearsal\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Rehearsal\CannotRehearse;
use Rehearsal\OtherDatabases;

final class OtherDatabasesTest extends RehearsalTestCase
{
    /** @return iterable<string, array{string}> */
    public static function outside(): iterable
    {
        yield 'use' => ['USE shop'];
        yield 'use in a dump' => ['/*!40000 DROP DATABASE IF EXISTS `shop`*/'];
        yield 'create database' => ['CREATE DATABASE /*!32312 IF NOT EXISTS*/ `other`'];
        yield 'create schema' => ['create schema other'];
        yield 'table with its database' => ['ALTER TABLE shop.tools DROP COLUMN remark'];
        yield 'quoted' => ['DROP TABLE `shop` . `tools`'];
        yield 'other case' => ['DELETE FROM SHOP.tools'];
        yield 'second table' => ['UPDATE tools t JOIN shop.tools s ON s.id = t.id SET s.price = 0'];
        yield 'behind a version comment' => ['CREATE TABLE a (id INT) /*!50100 UNION=(shop.tools) */'];
        yield 'inside prepared SQL' => ["SET @sql = 'DROP TABLE shop.tools'"];
        yield 'inside a trigger' => ['CREATE TRIGGER t AFTER INSERT ON tools FOR EACH ROW DELETE FROM shop.tools'];
    }

    #[DataProvider('outside')]
    public function testRefuses(string $sql): void
    {
        $this->expectException(CannotRehearse::class);
        (new OtherDatabases(['mysql', 'shop']))->refuse(['SELECT 1', $sql]);
    }

    public function testLeavesTheRestAlone(): void
    {
        $this->expectNotToPerformAssertions();
        (new OtherDatabases(['mysql', 'shop']))->refuse([
            'ALTER TABLE tools ADD COLUMN shop INT NULL',
            "INSERT INTO tools (label) VALUES ('see shop.example, then USE it')",
            'SELECT workshop.id FROM tools workshop JOIN t.shop',
            'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()',
            "ALTER TABLE tools COMMENT 'CREATE DATABASE shop'",
            'SELECT * FROM tools FORCE INDEX (used)',
        ]);
    }

    public function testNothingOutsideIsTouched(): void
    {
        $db = $this->server->db;
        $ours = fn (): array => $this->server->column("SHOW DATABASES LIKE 'rehearsal\\_%'");
        $before = $ours();
        $db->exec('CREATE DATABASE IF NOT EXISTS somebody_needs_this');
        $db->exec('CREATE OR REPLACE VIEW somebody_needs_this.v AS SELECT 1');
        try {
            foreach ([
                ['ALTER TABLE tools ADD COLUMN a INT NULL', 'DROP VIEW somebody_needs_this.v', '', ''],
                ['ALTER TABLE tools ADD COLUMN a INT NULL', '', 'DROP VIEW somebody_needs_this.v', ''],
                ['ALTER TABLE tools ADD COLUMN a INT NULL', '', '', 'DROP VIEW somebody_needs_this.v;'],
                ['ALTER TABLE tools ADD COLUMN a INT NULL; DROP VIEW somebody_needs_this.v', '', '', ''],
            ] as [$migration, $queries, $back, $schema]) {
                try {
                    $this->rehearse($migration, $queries, $back, $schema . self::TOOLS);
                    $this->fail('The rehearsal must refuse this');
                } catch (CannotRehearse $e) {
                    $this->assertStringContainsString('somebody_needs_this', $e->getMessage());
                }
            }
            $this->assertSame('1', $this->server->value('SELECT * FROM somebody_needs_this.v'));
            $this->assertSame($before, $ours());
        } finally {
            $db->exec('DROP DATABASE somebody_needs_this');
        }
    }

    public function testADumpCannotChooseItsDatabase(): void
    {
        try {
            $this->rehearse('ALTER TABLE tools ADD COLUMN a INT NULL', schema: 'CREATE DATABASE chosen_by_a_dump; USE chosen_by_a_dump;' . self::TOOLS);
            $this->fail('The rehearsal must refuse this');
        } catch (CannotRehearse $e) {
            $this->assertStringContainsString('without --databases', $e->getMessage());
        }
        $this->assertSame([], $this->server->column("SHOW DATABASES LIKE 'chosen_by_a_dump'"));
    }
}

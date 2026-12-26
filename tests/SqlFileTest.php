<?php

declare(strict_types=1);

namespace Rehearsal\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rehearsal\SqlFile;
use Rehearsal\Statement;

final class SqlFileTest extends TestCase
{
    public function testSplitsOnlyWhereAStatementEnds(): void
    {
        $sql = <<<'SQL'
            -- a comment; with a semicolon
            INSERT INTO a VALUES ('one; two', "three; four", 'it''s; fine', 'back\'; slash'); # and; here
            /* also; here */ SELECT `odd;name` FROM a;
            /*!80013 SET @x = 1 */;
            SELECT 1 - -1
            SQL;

        $this->assertSame([
            "INSERT INTO a VALUES ('one; two', \"three; four\", 'it''s; fine', 'back\\'; slash')",
            'SELECT `odd;name` FROM a',
            '/*!80013 SET @x = 1 */',
            'SELECT 1 - -1',
        ], array_column(SqlFile::split($sql), 'sql'));
    }

    public function testKnowsNamesAndDelimiters(): void
    {
        $statements = SqlFile::split("-- name: first one\nSELECT 1;\nDELIMITER //\nCREATE TRIGGER t BEFORE INSERT ON a FOR EACH ROW BEGIN SET NEW.b = 1; END//\nDELIMITER ;\nSELECT 2;");

        $this->assertSame(['first one', null, null], array_column($statements, 'name'));
        $this->assertStringEndsWith('SET NEW.b = 1; END', $statements[1]['sql']);
        $this->assertSame('SELECT 2', $statements[2]['sql']);
    }

    /** @return iterable<string, array{string, string, ?string}> */
    public static function statements(): iterable
    {
        yield 'alter' => ['ALTER TABLE tools ADD a INT', 'alter', 'tools'];
        yield 'quoted' => ['alter table `odd ``name` drop a', 'alter', 'odd `name'];
        yield 'with a database' => ['ALTER TABLE club.tools ADD a INT', 'alter', 'tools'];
        yield 'quoted with a database' => ['ALTER TABLE `club`.`tools` ADD a INT', 'alter', 'tools'];
        yield 'index' => ['CREATE UNIQUE INDEX one ON tools (label)', 'index', 'tools'];
        yield 'drop index' => ['DROP INDEX one ON tools', 'drop index', 'tools'];
        yield 'update' => ["UPDATE tools SET label = 'x'", 'rows', 'tools'];
        yield 'delete' => ['DELETE FROM tools', 'rows', 'tools'];
        yield 'insert' => ['INSERT IGNORE INTO tools SELECT * FROM old', 'rows', 'tools'];
        yield 'create' => ['CREATE TABLE tools (id INT)', 'other', null];
    }

    #[DataProvider('statements')]
    public function testRecognizesStatements(string $sql, string $kind, ?string $table): void
    {
        $statement = Statement::of($sql);

        $this->assertSame([$kind, $table], [$statement->kind, $statement->table]);
    }

    public function testDoesNotTakeACommentForAClause(): void
    {
        $statement = Statement::of("ALTER TABLE tools ADD a INT COMMENT 'ALGORITHM=COPY, LOCK=SHARED'");
        $this->assertNull($statement->algorithm);
        $this->assertNull($statement->lock);

        $statement = Statement::of('ALTER TABLE tools ADD a INT, ALGORITHM=INPLACE, LOCK=NONE');
        $this->assertSame(['INPLACE', 'NONE'], [$statement->algorithm, $statement->lock]);
    }
}

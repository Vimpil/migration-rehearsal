<?php

declare(strict_types=1);

namespace Rehearsal\Tests;

use PHPUnit\Framework\TestCase;
use Rehearsal\Finding;
use Rehearsal\Rehearsal;
use Rehearsal\Report;
use Rehearsal\Server;
use Rehearsal\SqlFile;

/** These tests need a real server: its answers are the subject. */
abstract class RehearsalTestCase extends TestCase
{
    protected const TOOLS = "CREATE TABLE tools (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, label VARCHAR(60) NOT NULL,
        price DECIMAL(10, 4) NOT NULL, status ENUM('free', 'lent', 'lost') NOT NULL, remark VARCHAR(200) NULL, seen DATETIME NOT NULL);";

    protected Server $server;

    protected function setUp(): void
    {
        $this->server = self::connect();
    }

    protected static function connect(?string $sqlMode = null): Server
    {
        return new Server((string) getenv('REHEARSAL_DSN'), (string) getenv('REHEARSAL_USER'), (string) getenv('REHEARSAL_PASSWORD'), $sqlMode);
    }

    protected function rehearse(string $migration, string $queries = '', string $back = '', string $schema = self::TOOLS, int $rows = 600): Report
    {
        return (new Rehearsal($this->server, $rows))->run(
            SqlFile::split($schema),
            array_column(SqlFile::split($migration), 'sql'),
            SqlFile::split($queries),
            array_column(SqlFile::split($back), 'sql'),
        );
    }

    /** @param list<string> $kinds of all problems, in this order */
    protected function assertProblems(array $kinds, Report $report): void
    {
        $this->assertSame($kinds, array_map(static fn (Finding $f): string => $f->kind, $report->problems()), $report->text());
    }

    protected function assertFinding(string $kind, string $text, Report $report, ?int $statement = null): void
    {
        foreach ($report->of($kind) as $finding) {
            if (str_contains($finding->text, $text) && ($statement === null || $finding->statement === $statement)) {
                $this->addToAssertionCount(1);

                return;
            }
        }
        $this->fail("No finding \"$kind\" with \"$text\" in:\n" . $report->text());
    }
}

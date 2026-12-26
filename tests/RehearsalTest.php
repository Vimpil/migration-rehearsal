<?php

declare(strict_types=1);

namespace Rehearsal\Tests;

use Rehearsal\CannotRehearse;
use Rehearsal\Finding;

final class RehearsalTest extends RehearsalTestCase
{
    public function testAHarmlessChangeIsSilent(): void
    {
        $report = $this->rehearse(
            "ALTER TABLE tools ADD COLUMN colour VARCHAR(20) NULL; CREATE INDEX by_seen ON tools (seen);",
            "-- name: new tool\nINSERT INTO tools (label, price, status, seen) VALUES ('saw', 1, 'free', NOW());",
            'DROP INDEX by_seen ON tools; ALTER TABLE tools DROP COLUMN colour;',
        );

        $this->assertProblems([], $report);
        $this->assertSame(['go on', 'go on'], array_column($report->steps, 'writes'));
        $this->assertSame('ALGORITHM=INSTANT', $report->steps[0]['method']);
        $this->assertStringContainsString('No problem found.', $report->text());
    }

    public function testSeesThatWritesWait(): void
    {
        // MariaDB can copy a table while others write since 11.2. The other servers cannot.
        $online = $this->server->canCopyWhileOthersWrite();
        $report = $this->rehearse('ALTER TABLE tools MODIFY id BIGINT NOT NULL AUTO_INCREMENT;');

        $this->assertTrue($report->steps[0]['rebuilt']);
        $this->assertSame($online ? 'go on' : 'wait', $report->steps[0]['writes']);
        $this->assertProblems($online ? [] : [Finding::BLOCKS], $report);
    }

    public function testRespectsTheMethodTheAuthorDemands(): void
    {
        $report = $this->rehearse('ALTER TABLE tools ADD COLUMN colour INT NULL, ALGORITHM=COPY, LOCK=SHARED;');
        $this->assertSame('ALGORITHM=COPY, LOCK=SHARED', $report->steps[0]['method']);
        $this->assertProblems([Finding::BLOCKS], $report);

        // The server refuses to do this one in an instant. That is an error in production too.
        $report = $this->rehearse('ALTER TABLE tools MODIFY id BIGINT NOT NULL AUTO_INCREMENT, ALGORITHM=INSTANT;');
        $this->assertProblems([Finding::STOPS], $report);
    }

    public function testReportsWhatTheServerDoesByItselfAndNotWhatItCouldDo(): void
    {
        $online = $this->server->canCopyWhileOthersWrite();
        $report = $this->rehearse('ALTER TABLE tools ADD FULLTEXT INDEX words (label);');
        $this->assertSame('ALGORITHM=INPLACE, LOCK=SHARED', $report->steps[0]['method']);
        $this->assertSame($online, str_contains($report->text(), 'Try to demand ALGORITHM=COPY, LOCK=NONE'));

        // The advice must be true.
        $report = $this->rehearse('ALTER TABLE tools ADD FULLTEXT INDEX words (label), ALGORITHM=COPY, LOCK=NONE;');
        $this->assertProblems($online ? [] : [Finding::STOPS], $report);
    }

    public function testAssumesTheWorstWhenTheServerDoesNotSay(): void
    {
        $report = $this->rehearse('ALTER TABLE tools PARTITION BY HASH (id) PARTITIONS 4;');

        $this->assertSame('unknown', $report->steps[0]['writes']);
        $this->assertFinding(Finding::BLOCKS, 'Assume that they wait', $report, 1);
    }

    public function testATableThatNobodyKnowsYetCannotBlockAnybody(): void
    {
        // Laravel writes a new table with a foreign key in exactly this way.
        $report = $this->rehearse(
            'CREATE TABLE photos (id INT AUTO_INCREMENT PRIMARY KEY, tool_id INT NOT NULL);
             ALTER TABLE photos ADD CONSTRAINT photo_of FOREIGN KEY (tool_id) REFERENCES tools (id);',
        );

        $this->assertProblems([], $report);
    }

    public function testFindsQueriesOfTheRunningReleaseThatBreak(): void
    {
        $report = $this->rehearse(
            'ALTER TABLE tools ADD COLUMN owner INT NOT NULL; ALTER TABLE tools DROP COLUMN remark;',
            "-- name: new tool\nINSERT INTO tools (label, price, status, seen) VALUES ('saw', 1, 'free', NOW());
             -- name: one tool\nSELECT * FROM tools WHERE id = {tools.id};
             -- name: remarks\nSELECT remark FROM tools;
             -- name: labels\nSELECT label FROM tools;",
        );

        $this->assertFinding(Finding::BREAKS, '"new tool": Field \'owner\'', $report, 1);
        $this->assertFinding(Finding::BREAKS, '"one tool": the result has no "remark" any more', $report, 2);
        $this->assertFinding(Finding::BREAKS, '"remarks": Unknown column', $report, 2);
        $this->assertCount(3, $report->of(Finding::BREAKS));
    }

    public function testNoticesATimeInWhichAQueryDoesNotWork(): void
    {
        $report = $this->rehearse(
            'RENAME TABLE tools TO tools_old; CREATE TABLE tools LIKE tools_old;',
            "-- name: count\nSELECT COUNT(label) AS n FROM tools;",
        );

        $this->assertFinding(Finding::BREAKS, '(works again after statement 2)', $report, 1);
        $this->assertFinding(Finding::NOTE, 'tools is called tools_old now', $report, 1);
        $this->assertCount(0, $report->of(Finding::LOSES), $report->text());
    }

    public function testFindsLostValues(): void
    {
        $report = $this->rehearse(
            'ALTER TABLE tools MODIFY price DECIMAL(10, 2) NOT NULL; ALTER TABLE tools MODIFY seen DATE NOT NULL; ALTER TABLE tools DROP COLUMN remark; DELETE FROM tools WHERE id <= 5;',
        );

        $this->assertFinding(Finding::LOSES, 'tools.price: 600 of 600 values are different now', $report, 1);
        $this->assertFinding(Finding::LOSES, 'tools.seen: 600 of 600 values are different now', $report, 2);
        $this->assertFinding(Finding::LOSES, 'tools.remark: the column is gone, with 533 values', $report, 3);
        $this->assertFinding(Finding::LOSES, '5 of 600 rows of tools are gone', $report, 4);
    }

    public function testMoreRoomIsNotALoss(): void
    {
        $report = $this->rehearse(
            "ALTER TABLE tools MODIFY price DECIMAL(14, 6) NOT NULL; ALTER TABLE tools MODIFY label TEXT NOT NULL;
             ALTER TABLE tools MODIFY status VARCHAR(20) NOT NULL; ALTER TABLE tools MODIFY id BIGINT NOT NULL AUTO_INCREMENT;",
        );

        $this->assertCount(0, $report->of(Finding::LOSES), $report->text());
    }

    public function testRecognizesARenamedColumnByItsValues(): void
    {
        $report = $this->rehearse('ALTER TABLE tools CHANGE remark comment_text VARCHAR(200) NULL;');

        $this->assertFinding(Finding::NOTE, 'tools.remark is called comment_text now', $report, 1);
        $this->assertProblems([], $report);
    }

    public function testShowsHowFarAFailedMigrationCame(): void
    {
        $report = $this->rehearse('ALTER TABLE tools ADD COLUMN a INT NULL; ALTER TABLE tools ADD UNIQUE KEY one_label (label); ALTER TABLE tools ADD COLUMN b INT NULL;');

        $this->assertProblems([Finding::STOPS], $report);
        $this->assertFinding(Finding::STOPS, 'Duplicate entry', $report, 2);
        $this->assertFinding(Finding::STOPS, '1 of 3 statements are already in the database', $report, 2);
        $this->assertCount(2, $report->steps);
    }

    public function testWithoutStrictModeTheSameChangeLosesDataSilently(): void
    {
        $shorten = "ALTER TABLE tools MODIFY label VARCHAR(8) NOT NULL;";
        $this->assertProblems([Finding::STOPS], $this->rehearse($shorten));

        $this->server = self::connect('');
        $this->assertFinding(Finding::LOSES, 'tools.label:', $this->rehearse($shorten), 1);
    }

    public function testSeesAnUpdateThatLocksMoreThanItChanges(): void
    {
        $update = "UPDATE tools SET remark = 'old' WHERE label = 'no such label' OR label LIKE 'saw%';";
        $report = $this->rehearse($update);
        $this->assertFinding(Finding::BLOCKS, 'changes 55 of 600 rows, but locks all of them', $report, 1);

        $report = $this->rehearse("UPDATE tools SET remark = 'old' WHERE id BETWEEN 10 AND 20;");
        $this->assertProblems([], $report);
    }

    public function testTriesTheWayBack(): void
    {
        $drop = 'ALTER TABLE tools DROP COLUMN remark;';
        $report = $this->rehearse($drop, back: 'ALTER TABLE tools ADD COLUMN remark VARCHAR(200) NULL AFTER status;');
        $this->assertFinding(Finding::NO_RETURN, 'tools.remark: 533 of 600 values are different now', $report);

        $report = $this->rehearse('ALTER TABLE tools ADD COLUMN a INT NULL;', back: 'ALTER TABLE tools DROP COLUMN b;');
        $this->assertFinding(Finding::NO_RETURN, 'the way back stops at', $report);

        $report = $this->rehearse('ALTER TABLE tools MODIFY label VARCHAR(80) NOT NULL;', back: 'ALTER TABLE tools MODIFY label VARCHAR(60) NULL;');
        $this->assertFinding(Finding::NO_RETURN, 'tools is not the same after the way back', $report);

        $report = $this->rehearse('CREATE TABLE more (id INT PRIMARY KEY);', back: 'SELECT 1;');
        $this->assertFinding(Finding::NO_RETURN, 'more is still there', $report);
    }

    public function testComparesTablesWithoutAPrimaryKey(): void
    {
        $schema = 'CREATE TABLE notes (words VARCHAR(50) NULL, amount DECIMAL(8, 3) NOT NULL);';
        $report = $this->rehearse('ALTER TABLE notes MODIFY amount DECIMAL(12, 5) NOT NULL;', schema: $schema);
        $this->assertCount(0, $report->of(Finding::LOSES), $report->text());

        $report = $this->rehearse('ALTER TABLE notes MODIFY amount DECIMAL(8, 1) NOT NULL;', schema: $schema);
        $this->assertFinding(Finding::LOSES, 'notes.amount:', $report, 1);
    }

    public function testFillsRelatedTables(): void
    {
        $schema = self::TOOLS . 'CREATE TABLE loans (id INT AUTO_INCREMENT PRIMARY KEY, tool INT NOT NULL, FOREIGN KEY (tool) REFERENCES tools (id));';
        $report = $this->rehearse('ALTER TABLE tools DROP COLUMN id;', schema: $schema);

        $this->assertSame(['loans' => 600, 'tools' => 600], $report->tables);
        $this->assertProblems([Finding::STOPS], $report);
    }

    public function testInventedDataIsRepeatable(): void
    {
        $text = fn (): string => $this->rehearse('ALTER TABLE tools MODIFY price DECIMAL(10, 1) NOT NULL;')->text();

        $this->assertSame($text(), $text());
    }

    public function testQueriesLeaveNoTrace(): void
    {
        $report = $this->rehearse(
            "INSERT INTO tools (label, price, status, seen) VALUES ('one more', 1, 'free', NOW());",
            "-- name: empty the table\nDELETE FROM tools;",
        );

        $this->assertFinding(Finding::NOTE, 'changes 601 rows instead of 600', $report, 1);
        $this->assertCount(0, $report->of(Finding::LOSES), $report->text());
    }

    public function testRefusesQueriesThatNeverWorked(): void
    {
        $this->expectException(CannotRehearse::class);
        $this->expectExceptionMessage('does not work before the migration either');
        $this->rehearse('ALTER TABLE tools ADD a INT NULL;', 'SELECT nothing FROM tools;');
    }

    public function testLeavesNothingBehind(): void
    {
        $count = fn (): ?string => $this->server->value("SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name LIKE 'rehearsal\\_%'");
        $before = $count();
        $this->rehearse('ALTER TABLE tools ADD a INT NULL;');
        try {
            $this->rehearse('SELECT 1;', schema: 'CREATE TABLE broken (');
            $this->fail('A broken schema must be refused');
        } catch (CannotRehearse) {
        }

        $this->assertSame($before, $count());
    }
}

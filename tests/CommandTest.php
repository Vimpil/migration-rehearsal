<?php

declare(strict_types=1);

namespace Rehearsal\Tests;

/** The program itself, as a build server would call it. */
final class CommandTest extends RehearsalTestCase
{
    private const EXAMPLE = __DIR__ . '/../examples/tool-library';

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->files);
    }

    public function testReportsProblemsWithExitCodeOne(): void
    {
        [$code, $output] = $this->command('--schema=' . self::EXAMPLE . '/schema.sql', '--migration=' . self::EXAMPLE . '/tidy-up.sql', '--queries=' . self::EXAMPLE . '/queries.sql', '--rows=500', '--format=json');

        $this->assertSame(1, $code, $output);
        $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $kinds = array_unique(array_column($report['findings'], 'kind'));
        foreach (['breaks', 'loses', 'blocks', 'stops'] as $kind) {
            $this->assertContains($kind, $kinds);
        }
    }

    public function testAllowedFindingsDoNotFailTheBuild(): void
    {
        $migration = $this->file('ALTER TABLE members DROP COLUMN phone;');
        $arguments = ['--schema=' . self::EXAMPLE . '/schema.sql', "--migration=$migration", '--rows=200'];

        $this->assertSame(1, $this->command(...$arguments)[0]);
        [$code, $output] = $this->command('--allow=loses', ...$arguments);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('(loses, allowed)', $output);
    }

    public function testWrongInputIsNotAVerdict(): void
    {
        $this->assertSame(2, $this->command('--schema=nowhere.sql', '--migration=nowhere.sql')[0]);
        $this->assertSame(2, $this->command('--schema=' . self::EXAMPLE . '/schema.sql')[0]);
        $this->assertSame(2, $this->command('--schema=' . self::EXAMPLE . '/schema.sql', '--migration=' . self::EXAMPLE . '/tidy-up.sql', '--allow=everything')[0]);
        $this->assertSame(0, $this->command('--help')[0]);
    }

    public function testRefusesAServerWithOtherData(): void
    {
        $this->server->db->exec('CREATE DATABASE IF NOT EXISTS somebody_needs_this');
        $this->server->db->exec('CREATE TABLE IF NOT EXISTS somebody_needs_this.data (id INT)');
        try {
            [$code, $output] = $this->command('--schema=' . self::EXAMPLE . '/schema.sql', '--migration=' . self::EXAMPLE . '/tidy-up.sql');
        } finally {
            $this->server->db->exec('DROP DATABASE somebody_needs_this');
        }

        $this->assertSame(2, $code);
        $this->assertStringContainsString('somebody_needs_this', $output);
    }

    /** @return array{int, string} */
    private function command(string ...$arguments): array
    {
        $command = implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, __DIR__ . '/../bin/rehearse', ...array_values($arguments)]));
        exec("$command 2>&1", $lines, $code);

        return [$code, implode("\n", $lines)];
    }

    private function file(string $sql): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'rehearse');
        file_put_contents($file, $sql);

        return $this->files[] = $file;
    }
}

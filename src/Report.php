<?php

declare(strict_types=1);

namespace Rehearsal;

final class Report implements \JsonSerializable
{
    /**
     * @param array<string, int> $tables
     * @param list<array{sql: string, method: ?string, writes: ?string, rebuilt: bool}> $steps
     * @param list<Finding> $findings
     */
    public function __construct(
        public readonly string $server,
        public readonly array $tables,
        public readonly int $queries,
        public readonly array $steps,
        public readonly array $findings,
        public readonly bool $wayBack,
    ) {
    }

    /** @return list<Finding> */
    public function of(string $kind): array
    {
        return array_values(array_filter($this->findings, static fn (Finding $f): bool => $f->kind === $kind));
    }

    /**
     * @param list<string> $allowed kinds of findings that are accepted
     * @return list<Finding>
     */
    public function problems(array $allowed = []): array
    {
        return array_values(array_filter(
            $this->findings,
            static fn (Finding $f): bool => $f->kind !== Finding::NOTE && !in_array($f->kind, $allowed, true),
        ));
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'server' => $this->server,
            'tables' => $this->tables,
            'queries' => $this->queries,
            'wayBack' => $this->wayBack,
            'statements' => $this->steps,
            'findings' => $this->findings,
        ];
    }

    /** @param list<string> $allowed */
    public function text(array $allowed = []): string
    {
        $lines = [sprintf(
            '%s, %s, %s of the running release',
            $this->server,
            implode(', ', array_map(static fn (string $t, int $n): string => number_format($n) . " rows in $t", array_keys($this->tables), $this->tables)),
            $this->queries === 1 ? '1 query' : $this->queries . ' queries',
        ), ''];

        foreach ($this->steps as $index => $step) {
            $lines[] = ($index + 1) . '. ' . Statement::of($step['sql'])->short(110);
            if ($step['method'] !== null && $step['writes'] === null) {
                $lines[] = '   a table that this migration creates, so nobody waits for it';
            } elseif ($step['method'] !== null) {
                $lines[] = sprintf('   writes %s: %s%s', $step['writes'], $step['method'], $step['rebuilt'] ? ', whole table written again' : '');
            }
            foreach ($this->findings as $finding) {
                if ($finding->statement === $index + 1) {
                    $lines[] = '   ' . $this->line($finding, $allowed);
                }
            }
        }
        $whole = array_filter($this->findings, static fn (Finding $f): bool => $f->statement === null);
        if ($whole !== []) {
            $lines[] = '';
            foreach ($whole as $finding) {
                $lines[] = $this->line($finding, $allowed);
            }
        }

        $problems = count($this->problems($allowed));
        $lines[] = '';
        $lines[] = $problems === 0 ? 'No problem found.' : ($problems === 1 ? '1 problem.' : "$problems problems.");
        if (!$this->wayBack) {
            $lines[] = 'No way back was given, so none was tried.';
        }

        return implode("\n", $lines) . "\n";
    }

    /** @param list<string> $allowed */
    private function line(Finding $finding, array $allowed): string
    {
        return match (true) {
            $finding->kind === Finding::NOTE => '- ' . $finding->text,
            in_array($finding->kind, $allowed, true) => '(' . $finding->kind . ', allowed) ' . $finding->text,
            default => strtoupper($finding->kind) . ' ' . $finding->text,
        };
    }
}

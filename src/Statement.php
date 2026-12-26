<?php

declare(strict_types=1);

namespace Rehearsal;

/** What one statement of a migration is, as far as the rehearsal needs to know. */
final class Statement
{
    private const NAME = '((?:`(?:[^`]|``)+`|[\w$]+)(?:\s*\.\s*(?:`(?:[^`]|``)+`|[\w$]+))?)';

    /** @param 'alter'|'index'|'drop index'|'rows'|'other' $kind */
    private function __construct(
        public readonly string $sql,
        public readonly string $kind,
        public readonly ?string $table,
        public readonly ?string $algorithm,
        public readonly ?string $lock,
        private readonly string $withoutClauses,
    ) {
    }

    public static function of(string $sql): self
    {
        $kind = 'other';
        $table = null;
        $patterns = [
            'alter' => '/^ALTER\s+(?:ONLINE\s+|IGNORE\s+)*TABLE\s+(?:IF\s+EXISTS\s+)?' . self::NAME . '/i',
            'index' => '/^CREATE\s+(?:OR\s+REPLACE\s+)?(?:UNIQUE\s+|FULLTEXT\s+|SPATIAL\s+)?INDEX\s.+?\sON\s+' . self::NAME . '/is',
            'drop index' => '/^DROP\s+INDEX\s.+?\sON\s+' . self::NAME . '/is',
            'rows' => '/^(?:UPDATE\s+(?:LOW_PRIORITY\s+|IGNORE\s+)*|DELETE\s+(?:LOW_PRIORITY\s+|QUICK\s+|IGNORE\s+)*FROM\s+|INSERT\s+(?:IGNORE\s+)?(?:INTO\s+)?|REPLACE\s+(?:INTO\s+)?)' . self::NAME . '/i',
        ];
        foreach ($patterns as $candidate => $pattern) {
            if (preg_match($pattern, $sql, $m)) {
                $kind = $candidate;
                $parts = preg_split('/\s*\.\s*(?=[^`]*(?:`[^`]*`)?$)/', $m[1]) ?: [$m[1]];
                $table = trim(str_replace('``', '`', trim((string) end($parts), '`')));
                break;
            }
        }

        // Strings and quoted names are hidden first, so that a comment text such as 'LOCK=NONE' is not taken for a clause.
        $hidden = [];
        $masked = preg_replace_callback(
            '/\'(?:[^\'\\\\]|\\\\.|\'\')*+\'|"(?:[^"\\\\]|\\\\.|"")*+"|`(?:[^`]|``)*+`/s',
            static function (array $m) use (&$hidden): string {
                $hidden[] = $m[0];

                return "\x01" . (count($hidden) - 1) . "\x01";
            },
            $sql,
        ) ?? $sql;
        $algorithm = preg_match('/\bALGORITHM\s*=?\s*(DEFAULT|INSTANT|NOCOPY|INPLACE|COPY)\b/i', $masked, $m) ? strtoupper($m[1]) : null;
        $lock = preg_match('/\bLOCK\s*=?\s*(DEFAULT|NONE|SHARED|EXCLUSIVE)\b/i', $masked, $m) ? strtoupper($m[1]) : null;
        $without = preg_replace(
            ['/,?\s*\b(?:ALGORITHM\s*=?\s*(?:DEFAULT|INSTANT|NOCOPY|INPLACE|COPY)|LOCK\s*=?\s*(?:DEFAULT|NONE|SHARED|EXCLUSIVE))\b/i', '/^(ALTER\s+TABLE\s+\S+)\s*,/i'],
            ['', '$1 '],
            $masked,
        ) ?? $masked;
        $without = preg_replace_callback('/\x01(\d+)\x01/', static fn (array $m): string => $hidden[(int) $m[1]], $without) ?? $sql;

        return new self(
            $sql,
            $kind,
            $table,
            $algorithm === 'DEFAULT' ? null : $algorithm,
            $lock === 'DEFAULT' ? null : $lock,
            $without,
        );
    }

    /** Does the server have to say how it will do this one? */
    public function changesStructure(): bool
    {
        return $this->kind === 'alter' || $this->kind === 'index' || $this->kind === 'drop index';
    }

    public function with(Method $method): string
    {
        $glue = $this->kind === 'alter' ? ', ' : ' ';
        $clause = 'ALGORITHM=' . $method->algorithm . ($method->lock === null ? '' : $glue . 'LOCK=' . $method->lock);

        return rtrim($this->withoutClauses) . $glue . $clause;
    }

    public function short(int $length = 100): string
    {
        $line = trim(preg_replace('/\s+/', ' ', $this->sql) ?? $this->sql);

        return mb_strlen($line) > $length ? mb_substr($line, 0, $length - 3) . '...' : $line;
    }
}

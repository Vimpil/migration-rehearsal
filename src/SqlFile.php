<?php

declare(strict_types=1);

namespace Rehearsal;

/** Splits an SQL file into statements. Knows strings, comments, `-- name:` lines and DELIMITER. */
final class SqlFile
{
    /** @return list<array{name: ?string, sql: string}> */
    public static function read(string $path): array
    {
        $text = is_file($path) ? file_get_contents($path) : false;
        if ($text === false) {
            throw new CannotRehearse("Cannot read $path");
        }

        return self::split($text);
    }

    /** @return list<array{name: ?string, sql: string}> */
    public static function split(string $text): array
    {
        $statements = [];
        $sql = '';
        $name = null;
        $delimiter = ';';
        $length = strlen($text);

        $finish = static function () use (&$statements, &$sql, &$name): void {
            if (trim($sql) !== '') {
                $statements[] = ['name' => $name, 'sql' => trim($sql)];
            }
            $sql = '';
            $name = null;
        };

        for ($i = 0; $i < $length;) {
            $lineStart = $i === 0 || $text[$i - 1] === "\n";
            if ($lineStart && preg_match('/\GDELIMITER[ \t]+(\S+)[^\n]*(?:\n|\z)/i', $text, $m, 0, $i)) {
                $finish();
                $delimiter = $m[1];
                $i += strlen($m[0]);
            } elseif (preg_match('/\G(?:--(?=\s|\z)|#)([^\n]*)/', $text, $m, 0, $i)) {
                if (trim($sql) === '' && preg_match('/^\s*name:\s*(.+?)\s*$/', $m[1], $n)) {
                    $name = $n[1];
                }
                $i += strlen($m[0]);
            } elseif (preg_match('~\G/\*(?!M?!).*?(?:\*/|\z)~s', $text, $m, 0, $i)) {
                // A normal comment. The other kind, /*!80013 ... */, is code and stays.
                $sql .= ' ';
                $i += strlen($m[0]);
            } elseif (preg_match('/\G(?:\'(?:[^\'\\\\]|\\\\.|\'\')*+\'|"(?:[^"\\\\]|\\\\.|"")*+"|`(?:[^`]|``)*+`)/s', $text, $m, 0, $i)) {
                $sql .= $m[0];
                $i += strlen($m[0]);
            } elseif (substr_compare($text, $delimiter, $i, strlen($delimiter)) === 0) {
                $finish();
                $i += strlen($delimiter);
            } else {
                $sql .= $text[$i++];
            }
        }
        $finish();

        return $statements;
    }
}

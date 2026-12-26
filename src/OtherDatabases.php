<?php

declare(strict_types=1);

namespace Rehearsal;

/**
 * Explains before anything runs why a file does not fit: a dump with USE, or a table written as shop.tools.
 *
 * This is no protection. It reads the text, and SQL has many ways to hide a name. The protection is the account in Place.
 * It is also too careful: an alias with the name of another database is refused.
 */
final readonly class OtherDatabases
{
    /** @param list<string> $names databases on this server that are not part of the rehearsal */
    public function __construct(private array $names)
    {
    }

    public static function on(Server $server, Place $place): self
    {
        // Migrations read information_schema to find out what is there. Nobody can write to it.
        return new self(array_values(array_diff(
            $server->column('SELECT schema_name FROM information_schema.schemata'),
            ['information_schema', 'performance_schema', $place->name],
        )));
    }

    /**
     * @param list<string> $statements
     * @throws CannotRehearse before anything runs
     */
    public function refuse(array $statements): void
    {
        foreach ($statements as $sql) {
            // /*!40101 ... */ is code for the server, so it is code here.
            $code = preg_replace('~/\*M?!\d*|\*/~', ' ', $sql) ?? $sql;
            // SQL that is put together from texts hides names in them. Elsewhere a text is only a text.
            if (preg_match('/^\s*(?:SET\s+@|PREPARE\b|EXECUTE\b|CREATE\b.*?\b(?:PROCEDURE|FUNCTION|TRIGGER|EVENT)\b)/is', $code) !== 1) {
                $code = preg_replace('/\'(?:[^\'\\\\]|\\\\.|\'\')*+\'|"(?:[^"\\\\]|\\\\.|"")*+"/s', "''", $code) ?? $code;
            }
            $short = Statement::of($sql)->short(70);
            if (preg_match('/^\s*USE\s|\b(?:CREATE|DROP|ALTER)\s+(?:OR\s+REPLACE\s+)?(?:DATABASE|SCHEMA)\b/i', $code) === 1) {
                throw new CannotRehearse("This would leave the rehearsal: $short. Take it out. For a dump, use mysqldump without --databases.");
            }
            foreach ($this->names as $name) {
                $quoted = preg_quote($name, '/');
                if (preg_match("/(?<![\\w$`.])(?:`$quoted`|$quoted)\\s*\\./i", $code) === 1) {
                    throw new CannotRehearse("This names the database $name, which does not belong to the rehearsal: $short. Take the name out.");
                }
            }
        }
    }
}

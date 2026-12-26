<?php

declare(strict_types=1);

namespace Rehearsal;

/** One way in which a server can carry out a change of a table. */
final class Method
{
    public function __construct(
        public readonly string $algorithm,
        public readonly ?string $lock = null,
    ) {
    }

    /**
     * In the order in which a server chooses by itself. It refuses a method that it cannot use for a change, and
     * leaves the table as it was. So the first one it accepts is the one that a plain statement would get.
     *
     * This is not always the most harmless one. MariaDB prefers INPLACE to COPY even where INPLACE blocks writes and
     * COPY would not. experiments/measure.php found that.
     *
     * @return list<self>
     */
    public static function inOrder(Server $server, Statement $statement): array
    {
        $all = $server->mariaDb
            ? [
                new self('INSTANT'),
                new self('NOCOPY', 'NONE'),
                new self('INPLACE', 'NONE'),
                new self('NOCOPY', 'SHARED'),
                new self('INPLACE', 'SHARED'),
                new self('COPY', 'NONE'),
                new self('COPY', 'SHARED'),
            ]
            : [
                new self('INSTANT'),
                new self('INPLACE', 'NONE'),
                new self('INPLACE', 'SHARED'),
                new self('COPY', 'SHARED'),
            ];

        // What the author of the migration has already decided is respected.
        return array_values(array_filter($all, static fn (self $m): bool => ($statement->algorithm === null || $m->algorithm === $statement->algorithm)
            && ($statement->lock === null || $m->lock === $statement->lock)));
    }

    public function writesGoOn(): bool
    {
        return $this->algorithm === 'INSTANT' || $this->lock === 'NONE';
    }

    public function clause(): string
    {
        return 'ALGORITHM=' . $this->algorithm . ($this->lock === null ? '' : ', LOCK=' . $this->lock);
    }
}

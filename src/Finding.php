<?php

declare(strict_types=1);

namespace Rehearsal;

final class Finding implements \JsonSerializable
{
    public const STOPS = 'stops';
    public const BLOCKS = 'blocks';
    public const BREAKS = 'breaks';
    public const LOSES = 'loses';
    public const NO_RETURN = 'no-return';
    public const NOTE = 'note';

    /** Everything except a note makes the rehearsal fail, unless the caller allows it. */
    public const KINDS = [
        self::STOPS => 'the migration fails on the way',
        self::BLOCKS => 'other sessions have to wait while it runs',
        self::BREAKS => 'a query of the running release stops working',
        self::LOSES => 'data is destroyed or changed',
        self::NO_RETURN => 'the way back does not restore what was there',
    ];

    public function __construct(
        public readonly string $kind,
        public readonly string $text,
        /** The number of the statement, counted from 1. Null: the migration as a whole. */
        public readonly ?int $statement = null,
    ) {
    }

    /** @return array{kind: string, statement: ?int, text: string} */
    public function jsonSerialize(): array
    {
        return ['kind' => $this->kind, 'statement' => $this->statement, 'text' => $this->text];
    }
}

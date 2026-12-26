<?php

declare(strict_types=1);

namespace Rehearsal;

/** The rehearsal itself is impossible: wrong input, wrong server. It says nothing about the migration. */
final class CannotRehearse extends \RuntimeException
{
}

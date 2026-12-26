<?php

declare(strict_types=1);

// The same index as in changes.php, but this time the statement demands the method. Needs MariaDB 11.2 or newer.
return [
    'add a fulltext index, ALGORITHM=COPY, LOCK=NONE demanded' => 'ALTER TABLE items ADD FULLTEXT INDEX words (name), ALGORITHM=COPY, LOCK=NONE',
];

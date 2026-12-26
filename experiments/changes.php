<?php

declare(strict_types=1);

// Common changes of the table "items", as they are written in migrations: without ALGORITHM and LOCK.
return [
    'add a nullable column' => 'ALTER TABLE items ADD COLUMN colour VARCHAR(20) NULL',
    'add a column with a default' => 'ALTER TABLE items ADD COLUMN active TINYINT NOT NULL DEFAULT 1',
    'add a column in the middle' => 'ALTER TABLE items ADD COLUMN colour VARCHAR(20) NULL AFTER name',
    'add a stored generated column' => 'ALTER TABLE items ADD COLUMN total DECIMAL(14, 2) AS (qty * price) STORED',
    'drop a column' => 'ALTER TABLE items DROP COLUMN note',
    'rename a column' => 'ALTER TABLE items RENAME COLUMN note TO remark',
    'change a default' => "ALTER TABLE items ALTER COLUMN code SET DEFAULT ''",
    'lengthen VARCHAR(50) to 60' => 'ALTER TABLE items MODIFY name VARCHAR(60) NOT NULL',
    'lengthen VARCHAR(50) to 100' => 'ALTER TABLE items MODIFY name VARCHAR(100) NOT NULL',
    'lengthen VARCHAR(100) to 200' => 'ALTER TABLE items MODIFY note VARCHAR(200) NULL',
    'shorten VARCHAR(100) to 90' => 'ALTER TABLE items MODIFY note VARCHAR(90) NULL',
    'INT to BIGINT' => 'ALTER TABLE items MODIFY owner BIGINT NOT NULL',
    'more decimals' => 'ALTER TABLE items MODIFY price DECIMAL(12, 4) NOT NULL',
    'NULL to NOT NULL' => "ALTER TABLE items MODIFY note VARCHAR(100) NOT NULL",
    'NOT NULL to NULL' => 'ALTER TABLE items MODIFY code CHAR(8) NULL',
    'add a value at the end of an ENUM' => "ALTER TABLE items MODIFY status ENUM('new', 'used', 'broken') NOT NULL",
    'add a value in the middle of an ENUM' => "ALTER TABLE items MODIFY status ENUM('new', 'good', 'used') NOT NULL",
    'add an index' => 'CREATE INDEX by_owner ON items (owner)',
    'add a unique index' => 'ALTER TABLE items ADD UNIQUE INDEX one_code (code)',
    'add a fulltext index' => 'ALTER TABLE items ADD FULLTEXT INDEX words (name)',
    'drop an index' => 'ALTER TABLE items DROP INDEX by_name',
    'add a foreign key' => 'ALTER TABLE items ADD CONSTRAINT has_owner FOREIGN KEY (owner) REFERENCES owners (id)',
    'change the character set' => 'ALTER TABLE items CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_bin',
    'change the primary key' => 'ALTER TABLE items DROP PRIMARY KEY, ADD PRIMARY KEY (id, owner)',
    'write the table again' => 'ALTER TABLE items ENGINE = InnoDB',
];

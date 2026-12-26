-- Looks harmless, and passes on an empty database.
ALTER TABLE members ADD COLUMN newsletter TINYINT(1) NOT NULL;
ALTER TABLE members CHANGE phone mobile VARCHAR(40) NULL;
ALTER TABLE tools MODIFY price DECIMAL(10, 2) NOT NULL;
UPDATE tools SET status = 'broken' WHERE status = 'lost';
ALTER TABLE tools MODIFY status ENUM('free', 'lent', 'broken') NOT NULL DEFAULT 'free';
ALTER TABLE members ADD UNIQUE KEY one_account (email);

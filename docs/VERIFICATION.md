# What was checked

Last local run: 26 December 2026, Linux. The current source and tests (80 tests) ran with these versions, not in every combination:

| PHP | MariaDB 10.11 | MariaDB 11.4 | MySQL 8.0 | MySQL 8.4 |
|---|---|---|---|---|
| 8.3 | passed | passed | passed | passed |
| 8.4 | passed | not run | not run | passed |
| 8.5 | not run | passed | passed | not run |

| Check | Result |
|---|---|
| `composer test` | 80 tests pass in the combinations above (MariaDB 10.11.14 and 11.4.13, MySQL 8.0.46 and 8.4.13 with PHP 8.3) |
| `composer analyse` | PHPStan level 8, no errors, with one ignored line: a call of a Laravel facade |
| `composer sabotage` | 30 of 30 deliberate defects noticed, on MariaDB 11.4. Other servers do not have what two of the defects are about |
| Blocking answers against a second program that writes | 25 changes, 4 servers, 3 runs each. 53 of the 100 combinations took long enough to judge: see [RESULTS.md](RESULTS.md) |
| Laravel | A real migration file, SQL taken from Laravel's own `pretend` mode, version 12 |
| Doctrine | A real migration class, SQL written by Doctrine's own command, version 3 |

## Defects found on the way

- **Possible is not the same as chosen.** For a fulltext index on MariaDB 11.4 the tool said that writes go on. The second program waited 416 ms of 418 ms. The server had chosen another method by itself. Corrected, and covered by a test and a sabotage.
- **False alarm for new tables.** A foreign key on a table from the same migration was reported as blocking, although nobody can use that table yet. Corrected.
- **A result that nobody reads** (`SELECT` inside a migration) made the next statement fail. Corrected.
- **Doctrine:** `--write-sql` without `--dry-run` runs the migration. The first version of the test did exactly that. The README warns about it.

- **A dump could choose its own database.** With `USE shop` in the schema, the tool filled and changed tables in `shop`. With `ALTER TABLE shop.tools` in the migration, it changed that table and reported no problem. Both are now refused before anything runs, with an explanation.
- **Reading the text was not enough.** A later review walked around it in eleven ways, for example with a comment before the dot, with quotation marks for names, or with a name put together from two texts. Nine times something in another database was gone, twice an account or a setting of the server had changed. Now the files run with an account that has no rights outside. The same attempts are tests, and the server refuses all of them.
- **The account could get rights that the tool never gave.** On MySQL with a mandatory role, `SET ROLE ALL` followed by a disguised `DROP TABLE` removed a table in another database, and the report said "no problem". Now such a server is refused.
- **Cleaning up waited for the rehearsal's own locks.** After `LOCK TABLES`, `SET autocommit = 0` or `XA START` in a file, the tool waited and left its databases and account behind. Now it ends those sessions first.
- **A grant is a pattern.** `_` stands for any character, so a file could create a database with a similar name, which stayed behind. The names are escaped now.

## Known wrong or missing answers

Found by trying statements that no test had covered. They are in the README under "Limits".

| Statement | The tool says | True |
|---|---|---|
| `OPTIMIZE TABLE`, `CREATE TABLE ... SELECT`, `INSERT ... SELECT` | Nothing about waiting | Not examined |
| `UPDATE` that overwrites every value | Locks only | The old values are gone |
| `UPDATE` of 40% of the rows | Only a note, because the warning starts at half | A matter of opinion |
| `ALTER TABLE ... DROP INDEX` that a query needs | No problem | The query becomes slow |
| Dropped column that a view or trigger uses | No problem, unless a listed query uses it | The view or the next write fails |
| `DROP INDEX ... ON ...` on MariaDB | Unknown, assume that writes wait | Took 3 to 13 ms |
| `ALTER ONLINE TABLE ... ADD FULLTEXT` on MariaDB 11.4 | Writes wait | They went on, longest wait 12 ms |
| `ADD CHECK`, or a smaller number type | Can stop at an invented value | Depends on your rows |

## Not checked

- GitHub's own machines. The workflow has not run on GitHub. On the current code, one of its jobs (PHP 8.3, MariaDB 11.4) was run in containers with the program `act`. Jobs for PHP 8.4 and 8.5 were run with `act` only on an earlier version that had 54 tests.
- Tables with spatial columns. Partitions and triggers only by hand, see above.
- Very large tables. The measurement used 100,000 rows.
- Use on real work. None is recorded.

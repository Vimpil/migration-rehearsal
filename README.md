# Migration rehearsal

[![tests](https://github.com/Vimpil/migration-rehearsal/actions/workflows/tests.yml/badge.svg)](https://github.com/Vimpil/migration-rehearsal/actions/workflows/tests.yml)

Runs a MySQL or MariaDB schema change on a throwaway server and tells you, before production does:

- **blocks**: will other sessions have to wait while it runs?
- **breaks**: will the release that is still running stop working?
- **loses**: will data be destroyed, rounded or cut off?
- **stops**: does it fail on real-looking data, and what is already changed by then?
- **no-return**: does the way back restore what was there?

It does not guess from the text of the SQL. It fills the tables with invented rows, runs every statement on a server of your version, and looks at what happened.

It is meant for the moment when a migration looks fine and passes on an empty test database, whether a person or an AI tool wrote it.

## An example

[tidy-up.sql](examples/tool-library/tidy-up.sql) has six short statements and works on an empty database. The rehearsal on MySQL 8.4:

```text
MySQL 8.4.13, 5,000 rows in loans, 5,000 rows in members, 5,000 rows in tools, 5 queries of the running release

1. ALTER TABLE members ADD COLUMN newsletter TINYINT(1) NOT NULL
   writes go on: ALGORITHM=INSTANT
   BREAKS "new member": Field 'newsletter' doesn't have a default value
   - "one member" also returns "newsletter" now
2. ALTER TABLE members CHANGE phone mobile VARCHAR(40) NULL
   writes go on: ALGORITHM=INSTANT
   - members.phone is called mobile now, with the same values
   BREAKS "one member": the result has no "phone" any more
3. ALTER TABLE tools MODIFY price DECIMAL(10, 2) NOT NULL
   writes wait: ALGORITHM=COPY, LOCK=SHARED, whole table written again
   LOSES tools.price: 5,000 of 5,000 values are different now, for example '6139.1682' became '6139.17'
   BLOCKS writes to tools wait until the whole table is copied. The server uses ALGORITHM=COPY, LOCK=SHARED
4. UPDATE tools SET status = 'broken' WHERE status = 'lost'
   BLOCKS changes 1,250 of 5,000 rows, but locks all of them until it is finished. Work in small batches, and give the condition an index
5. ALTER TABLE tools MODIFY status ENUM('free', 'lent', 'broken') NOT NULL DEFAULT 'free'
   writes wait: ALGORITHM=COPY, LOCK=SHARED, whole table written again
   BLOCKS writes to tools wait until the whole table is copied. The server uses ALGORITHM=COPY, LOCK=SHARED
   BREAKS "report a tool as lost": Data truncated for column 'status' at row 1
6. ALTER TABLE members ADD UNIQUE KEY one_account (email)
   STOPS Duplicate entry 'chisel 130' for key 'members.one_account'. 5 of 6 statements are already in the database, and the server does not take them back

8 problems.
No way back was given, so none was tried.
```

The rows are invented. Which duplicate value the server names in step 6 can differ between runs.

## Try it

You need PHP 8.3 or newer with `pdo_mysql` and `mbstring`, Composer, and an empty server of the version you use in production. Docker can provide one:

```bash
composer install
```

```bash
docker compose up -d --wait
```

```bash
REHEARSAL_DSN='mysql:host=127.0.0.1;port=3308' REHEARSAL_PASSWORD=root bin/rehearse --schema=examples/tool-library/schema.sql --migration=examples/tool-library/tidy-up.sql --queries=examples/tool-library/queries.sql
```

Port 3308 is MySQL 8.4, port 3307 is MariaDB 11.4. Compare the two answers: MariaDB can copy a table while others write to it, MySQL cannot.

Exit code 0 means no problem, 1 means problems, 2 means that the rehearsal itself was not possible. `--allow=loses` accepts one kind of finding, for example when a column is dropped on purpose. `--format=json` is for programs. `bin/rehearse --help` lists the rest.

## What you give it

| Option | Content |
|---|---|
| `--schema` | The structure before the change. `mysqldump --no-data` of production, or your own file |
| `--migration` | An SQL file, or a Laravel migration (`.php`) |
| `--queries` | Queries that the running release sends. This is what finds broken queries, so it is worth the work. `{tools.id}` becomes the id of an existing tool |
| `--back` | SQL for the way back. A Laravel migration brings its own `down()` |

**Doctrine** writes the SQL file itself. Use both options: since version 3 of Doctrine Migrations, `--write-sql` alone also runs the migration.

```bash
bin/console doctrine:migrations:migrate --dry-run --write-sql=/tmp/migration.sql
```

**In a pull request**: [examples/github-actions.yml](examples/github-actions.yml) rehearses each new migration on the structure and with the queries of the main branch. An AI agent that writes migrations gets the same answer from the same command. The exit code is not a protection against the migration itself: a Laravel migration file is PHP that runs inside the tool's process, so it can end that process with any exit code, also 0. Read such a file before you trust the answer about it. The example assumes that your project already installs this tool with Composer; it is not published as a package.

## How it works

```mermaid
flowchart LR
    F[Schema, migration, queries] --> C{Would it leave<br>the rehearsal?}
    C -- yes --> X[Refused, exit code 2]
    C -- no --> D[New database with<br>invented rows]
    D --> S[Run one statement]
    S --> B[Blocks? Ask for the most<br>harmless method first]
    B --> L[Loses? Compare all values]
    L --> Q[Breaks? Send the queries<br>of the running release]
    Q -- next statement --> S
    Q -- end --> R[Report, database dropped]
```

**Blocking.** For each change of a table, the tool demands one method after the other, beginning with `ALGORITHM=INSTANT`, in the order in which the server would choose. A server refuses a method that it cannot use and leaves the table as it was. So the answer comes from the server itself, for this version and this table. No list of rules has to be kept up to date.

**Data.** The invented rows use what the types allow: the longest text, the largest number, all decimals, `NULL`, repeated values. Before and after each change the values are compared column by column. A column whose values reappear under another name counts as renamed, not as lost.

**The running release.** Its queries run before the migration and again after every statement, each in a transaction that is rolled back. A query that fails only between statements 2 and 4 is reported too, because users are there at that moment as well.

**Updates.** For `UPDATE` and `DELETE` the tool reads how many rows InnoDB has locked, which can be far more than the number that changes.

More about the decisions: [docs/DECISIONS.md](docs/DECISIONS.md).

## Is the blocking answer true?

To check it, a second program kept writing to a table of 100,000 rows while 25 common changes ran on four servers, three times each.

Six of them. Each cell: what the tool said, the longest wait of the second program, the time of the change. Where the time is under 150 ms, the measurement is too short to judge the answer.

| Change | MariaDB 10.11.14 | MariaDB 11.4.13 | MySQL 8.0.46 | MySQL 8.4.13 |
|---|---|---|---|---|
| add a nullable column | go on, 5 ms of 6 ms | go on, 7 ms of 9 ms | go on, 18 ms of 19 ms | go on, 9 ms of 10 ms |
| lengthen VARCHAR(50) to 60 | go on, 6 ms of 9 ms | go on, 7 ms of 9 ms | go on, 5 ms of 5 ms | go on, 4 ms of 4 ms |
| lengthen VARCHAR(50) to 100 | **wait**, 487 ms of 489 ms | go on, 15 ms of 405 ms | **wait**, 735 ms of 737 ms | **wait**, 637 ms of 638 ms |
| INT to BIGINT | **wait**, 398 ms of 399 ms | go on, 12 ms of 364 ms | **wait**, 700 ms of 701 ms | **wait**, 611 ms of 612 ms |
| add an index | go on, 7 ms of 84 ms | go on, 11 ms of 93 ms | go on, 5 ms of 103 ms | go on, 7 ms of 98 ms |
| add a fulltext index | **wait**, 431 ms of 434 ms | **wait**, 440 ms of 442 ms | **wait**, 1103 ms of 1104 ms | **wait**, 1069 ms of 1070 ms |

**100 combinations of change and server were measured, and 53 of them can judge the tool.** The measurement counts writes as blocked only when the change takes more than 150 ms. In the 53 combinations that took longer, the tool and the second program agreed: in 28 the writes had to wait, in 25 they did not. The other 47 finished sooner. There the measurement could not have contradicted the tool, so they confirm nothing. The first version of the tool was wrong for the fulltext index on MariaDB 11.4, and this measurement found it.

All numbers and how to repeat them: [docs/RESULTS.md](docs/RESULTS.md).

## Limits

- "Writes go on" does not mean "nobody notices". Every change needs a short moment alone with the table. When a long transaction holds the table at that moment, the change waits for it, and everybody else waits behind the change. Set `lock_wait_timeout` low and try again.
- It cannot say how long a change takes on your server. That depends on your data and your hardware.
- Invented rows are not your rows. They find what the types allow. They do not find what is only true for your data.
- It knows only the queries that you give it.
- It does not measure queries. A migration that drops an index which a query needs passes, although the page becomes slow.
- `UPDATE` is judged by its locks only. `UPDATE tools SET price = 0` is not reported as a loss.
- `OPTIMIZE TABLE`, `CREATE TABLE ... SELECT` and `INSERT ... SELECT` get no answer about waiting. The report shows them without a finding, which does not mean that they are harmless.
- Laravel's `pretend` mode reads nothing. Code behind `if (Schema::hasColumn(...))` or in a loop over rows may be missing from the report. Compare the list of statements with your file.
- `DROP INDEX name ON table` is reported as unknown on MariaDB. `ALTER TABLE table DROP INDEX name` gets a real answer.
- Replication, triggers, views and partitions are not examined. Replicas can fall behind during a long change that blocks nothing on the primary server.
- One migration at a time, on the structure from one file.

**Safety.** The SQL from your files runs with a temporary account that has rights only in the three new databases `rehearsal_...`. So the server itself refuses what would touch another database, however the SQL is written. A server that gives every account more than that is refused, also when the rights come from a role that is not active yet. Before that, the tool reads the text and explains the usual cases, such as `USE` in a dump. It refuses a server that holds other data, and one where every account has rights in some database. MariaDB installs such a database, `test`, on some systems: `DROP DATABASE test` helps.

What this means for you:

- `REHEARSAL_USER` must be able to create accounts, like root on a throwaway server.
- A dump with `DEFINER=...` in a trigger or view needs more rights than the temporary account has. Take the `DEFINER` out.
- MySQL with a binary log does not let the temporary account create triggers. Start it with `--skip-log-bin`, as `compose.yaml` does.
- **A Laravel migration is a PHP program, and the temporary account does not contain it.** It runs with your user's rights, so its code can write files, open another connection with the password of `REHEARSAL_USER`, or end the tool with an exit code of its choice. Only rehearse migrations that you trust.
- Never point the tool at production. If it is killed half way, or a file leaves a prepared XA transaction, databases or the account stay behind. Both are called `rehearsal_...`, and you can drop them.

## Tests

80 tests run against MariaDB 10.11 and 11.4 and MySQL 8.0 and 8.4. `composer sabotage` breaks the tool in 30 ways, one after the other, and expects the tests to notice each one. It needs MariaDB 11.2 or newer, because one of the defects shows only there. Database settings are in `phpunit.xml.dist`; the variables above replace them.

```bash
composer test
```

```bash
composer analyse
```

```bash
composer sabotage
```

What was checked, and what was not: [docs/VERIFICATION.md](docs/VERIFICATION.md).

## Related tools

- [Eugene](https://github.com/kaaveland/eugene) runs migrations and traces their locks, for PostgreSQL.
- [Atlas](https://atlasgo.io) and [doctrine-safe-migrations](https://github.com/egircys/doctrine-safe-migrations) examine migrations by rules, without running them.
- [gh-ost](https://github.com/github/gh-ost) and [pt-online-schema-change](https://docs.percona.com/percona-toolkit/pt-online-schema-change.html) carry out a change that would block. They are the next step when this tool says that writes wait.

## Background

The example database and its rows are synthetic, written for this project. The behaviour of the servers is described in the [MySQL manual on online DDL](https://dev.mysql.com/doc/refman/8.4/en/innodb-online-ddl-operations.html) and the [MariaDB documentation on ALTER TABLE](https://mariadb.com/docs/server/reference/sql-statements/data-definition/alter/alter-table).

[MIT license](LICENSE)

## License

[MIT](LICENSE)

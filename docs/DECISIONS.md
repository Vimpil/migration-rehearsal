# Decisions

**Ask the server instead of keeping rules.** What can run without blocking depends on the product, the version, the character set, and sometimes the length of a column: on a `utf8mb4` table, MySQL lengthens `VARCHAR(50)` to 60 at once, but copies the whole table for 100, because the length then needs a second byte. A list of such rules would be long and soon wrong. Demanding a method costs nothing when the server refuses it. The price: the tool needs a running server, and it must be the right version.

**Try the methods in the order of the server, not from good to bad.** The first version of this tool tried the most harmless method first. The measurement showed the mistake: MariaDB 11.4 can add a fulltext index while others write, but only if the statement demands it. Without a demand it chooses a method that blocks, and the tool had said that writes go on. Now it reports what a plain statement will do, and adds the demand as advice. When the author already demands a method, only that one is tried. `NOCOPY` exists only in MariaDB, and `COPY` with `LOCK=NONE` works there from version 11.2.

**When there is no answer, assume the worst.** `PARTITION BY` accepts no such clause. The tool then reports that writes may wait. A tool of this kind must not be silent about what it does not know.

**A table that the migration creates cannot block anybody.** Laravel creates a table and adds its foreign keys in a second statement, which copies the table. Reporting this would be correct and useless.

**Run the change with small tables.** Whether a change blocks does not depend on the number of rows. How long it blocks does, and that cannot be known here. So 5,000 rows are enough, and a rehearsal takes seconds.

**Compare values, not statements.** `MODIFY price DECIMAL(10, 2)` is harmless or not, depending on what is in the column. The tool keeps a copy of the table and compares each value. Text is compared byte by byte, so that a change of upper and lower case also counts.

**Rows are matched by primary key.** Without one, or when the change removes it, the tool compares how often each value occurs. This finds lost values but not swapped ones.

**The queries of the old release are an input.** They could be collected from a log, but a log contains real data. A file in the repository can be reviewed, and it documents what must keep working.

**Roll back every query.** Otherwise the queries would change the data that the comparison relies on.

**`IGNORE` when inventing rows.** A row that violates a unique key is left out. The tables can therefore end up with fewer rows than asked for. The report shows the real number.

**Refuse servers with other data.** The option `--shared-server` exists, but a mistake with an environment variable must not be enough to reach a real database.

**Rights instead of reading.** Whether a statement stays inside the rehearsal cannot be seen in its text: `PREPARE` runs SQL that is put together at that moment. So the files run with a temporary account without rights elsewhere. The price: the owner of the throwaway server must be able to create accounts, and dumps with a foreign `DEFINER` are refused. Giving the account the right to set a `DEFINER` would open the way out again.

**The account's grants are read back.** A server can give every account more than the tool gave: `PUBLIC` on MariaDB, mandatory roles on MySQL. A role counts even while it is not active, because a file can switch it on. So anything in `SHOW GRANTS` beyond the expected lines refuses the server.

**End the sessions before removing.** A file can leave a lock or an open transaction behind, and dropping would wait for it, for up to a year by default. So the sessions of the temporary account are ended first, and dropping gives up after 15 seconds and says what is left. A prepared XA transaction survives this. The tool does not end it, because it cannot know whose it is.

## Considered and not built

- **Reading locks from `performance_schema`.** It shows which metadata locks were taken, but not whether a write would have waited for long. The demanded method answers this directly.
- **A list of advice for each finding.** Good advice depends on the application. The report states what happened.
- **PostgreSQL.** It takes statements back when a migration fails and has other kinds of locks. Eugene exists for it.

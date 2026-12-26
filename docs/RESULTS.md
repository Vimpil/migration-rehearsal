# Does the tool tell the truth about blocking?

Measured on 25 December 2026. For each of 25 common changes, on each of four servers:

1. The tool was asked, on a small table.
2. The same statement ran exactly as it is written in a migration, on a table with 100,000 rows. Meanwhile a second program changed one random row after the other and noted how long each write took. Three times.

**Reading a cell:** what the tool said, then the longest wait of the second program, then the time that the change took. Middle of three runs. When a change takes more than 150 ms and the wait is as long as the change, writes were blocked. Shorter changes are too quick to tell.

| Change | MariaDB 10.11.14 | MariaDB 11.4.13 | MySQL 8.0.46 | MySQL 8.4.13 |
|---|---|---|---|---|
| add a nullable column | go on, 5 ms of 6 ms | go on, 7 ms of 9 ms | go on, 18 ms of 19 ms | go on, 9 ms of 10 ms |
| add a column with a default | go on, 6 ms of 7 ms | go on, 7 ms of 9 ms | go on, 17 ms of 17 ms | go on, 8 ms of 8 ms |
| add a column in the middle | go on, 9 ms of 10 ms | go on, 6 ms of 9 ms | go on, 19 ms of 19 ms | go on, 8 ms of 8 ms |
| add a stored generated column | **wait**, 411 ms of 415 ms | go on, 13 ms of 513 ms | **wait**, 727 ms of 728 ms | **wait**, 640 ms of 640 ms |
| drop a column | go on, 4 ms of 7 ms | go on, 6 ms of 9 ms | go on, 18 ms of 18 ms | go on, 7 ms of 9 ms |
| rename a column | go on, 8 ms of 10 ms | go on, 6 ms of 7 ms | go on, 16 ms of 18 ms | go on, 8 ms of 10 ms |
| change a default | go on, 2 ms of 4 ms | go on, 2 ms of 4 ms | go on, 4 ms of 6 ms | go on, 5 ms of 5 ms |
| lengthen VARCHAR(50) to 60 | go on, 6 ms of 9 ms | go on, 7 ms of 9 ms | go on, 5 ms of 5 ms | go on, 4 ms of 4 ms |
| lengthen VARCHAR(50) to 100 | **wait**, 487 ms of 489 ms | go on, 15 ms of 405 ms | **wait**, 735 ms of 737 ms | **wait**, 637 ms of 638 ms |
| lengthen VARCHAR(100) to 200 | go on, 59 ms of 63 ms | go on, 6 ms of 8 ms | go on, 5 ms of 6 ms | go on, 7 ms of 9 ms |
| shorten VARCHAR(100) to 90 | **wait**, 456 ms of 460 ms | go on, 11 ms of 485 ms | **wait**, 717 ms of 718 ms | **wait**, 565 ms of 566 ms |
| INT to BIGINT | **wait**, 398 ms of 399 ms | go on, 12 ms of 364 ms | **wait**, 700 ms of 701 ms | **wait**, 611 ms of 612 ms |
| more decimals | **wait**, 464 ms of 467 ms | go on, 14 ms of 344 ms | **wait**, 734 ms of 735 ms | **wait**, 559 ms of 560 ms |
| NULL to NOT NULL | go on, 17 ms of 152 ms | go on, 11 ms of 174 ms | go on, 39 ms of 632 ms | go on, 45 ms of 500 ms |
| NOT NULL to NULL | go on, 20 ms of 161 ms | go on, 13 ms of 144 ms | go on, 35 ms of 693 ms | go on, 44 ms of 483 ms |
| add a value at the end of an ENUM | go on, 2 ms of 4 ms | go on, 3 ms of 5 ms | go on, 4 ms of 6 ms | go on, 3 ms of 4 ms |
| add a value in the middle of an ENUM | **wait**, 380 ms of 382 ms | go on, 18 ms of 391 ms | **wait**, 692 ms of 693 ms | **wait**, 580 ms of 582 ms |
| add an index | go on, 7 ms of 84 ms | go on, 11 ms of 93 ms | go on, 5 ms of 103 ms | go on, 7 ms of 98 ms |
| add a unique index | go on, 5 ms of 100 ms | go on, 13 ms of 112 ms | go on, 6 ms of 158 ms | go on, 7 ms of 154 ms |
| add a fulltext index | **wait**, 431 ms of 434 ms | **wait**, 440 ms of 442 ms | **wait**, 1103 ms of 1104 ms | **wait**, 1069 ms of 1070 ms |
| drop an index | go on, 3 ms of 6 ms | go on, 1 ms of 3 ms | go on, 5 ms of 7 ms | go on, 5 ms of 7 ms |
| add a foreign key | **wait**, 515 ms of 517 ms | go on, 18 ms of 444 ms | **wait**, 1004 ms of 1005 ms | **wait**, 886 ms of 887 ms |
| change the character set | **wait**, 381 ms of 383 ms | go on, 11 ms of 375 ms | **wait**, 574 ms of 576 ms | **wait**, 541 ms of 542 ms |
| change the primary key | go on, 21 ms of 154 ms | go on, 13 ms of 152 ms | go on, 33 ms of 609 ms | go on, 39 ms of 519 ms |
| write the table again | go on, 18 ms of 144 ms | go on, 13 ms of 161 ms | go on, 41 ms of 554 ms | go on, 38 ms of 484 ms |

**Result: 300 runs, 100 combinations of change and server. 53 combinations can judge the tool, and in all 53 it agreed with the second program (28 blocked, 25 not).** "Blocked" means here that one single write waited for more than 80% of a change that took over 150 ms, in at least two of three runs.

The other 47 combinations took 150 ms or less. By this rule they can never count as blocked, so they could not have disagreed with a tool that said "writes go on", which it did in all of them. In 27 of the 47 the longest wait was clearly shorter than the change (80% of it or less). In 20 it was about as long, and the measurement says nothing.

## The first attempt was wrong once

The first version of the tool disagreed with the measurement in one combination. The exception was the fulltext index on MariaDB 11.4. The tool said "writes go on", and the second program waited 416 ms of 418 ms.

MariaDB 11.4 can add this index while others write, but it does so only when the statement demands it. The tool had tried methods from harmless to harmful and reported the first that worked. A plain statement gets another one. Now the tool follows the order of the server, and mentions the better method.

With the demand, the longest wait was 15 ms (middle of three runs), but the change took 767 ms instead of 442 ms.

The table above contains the repeated measurement for MariaDB 11.4. The first one is kept in `experiments/results/mariadb-11.4-first-version.jsonl`.

## What the numbers do not say

- They come from one virtual machine with four processor cores, where two of the servers were measured at the same time. **Do not compare the speed of the servers.** Only the relation between wait and change matters.
- Waits of a few milliseconds are the short moment that every change needs alone with the table. With a long open transaction this moment can become long. That was not measured.
- 100,000 rows are few. With more rows, the long times grow.
- Foreign keys were added with the checks of the server switched on, which is the default. With `foreign_key_checks` off, servers have other methods.

## Repeat it

```bash
php experiments/measure.php 100000 3 > experiments/results/my-server.jsonl
```

```bash
php experiments/table.php experiments/results/my-server.jsonl
```

The connection is in `REHEARSAL_DSN`, `REHEARSAL_USER` and `REHEARSAL_PASSWORD`. One server takes about two and a half minutes.

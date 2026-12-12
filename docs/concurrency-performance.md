# Concurrency & performance — phase 20

## Reproducible checks

Run the [Database compatibility workflow](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/database-compatibility.yml). The six MySQL 8.4 / MariaDB 11.4 / PostgreSQL 18 jobs (DBAL 3.10 and 4.x) use independent PHP processes and a start barrier; the fixture database is disposable, loopback-only, empty at setup, and explicitly opted in. Eight children establish their own connections before each contested operation. They have a bounded timeout, are terminated on failure, and report only synthetic scenario state. The first four scenarios repeat for three fresh rounds.

| Scenario | Required invariant |
| --- | --- |
| First presence write and competing timestamps | One row; the largest fixture timestamp survives. |
| Concurrent identical risk findings | One alert and one successful insertion. |
| Session end versus touch of a previously active record | Revocation survives; subsequent lookup fails even after purge. |
| Competing outbox claims | One lease winner per due receipt, one attempt; expiry allows another lease to claim it. |
| Mixed recovery request IDs and duplicate issuance messages | One real ORM token, one deliverable encrypted payload, one receipt per distinct request. |
| Concurrent redemption | Exactly one successful credential change, its password remains stored, the token is consumed. |

The recovery fixture implements the host's required serialization contract with a row lock on the single synthetic account, before resolving current token/account state. This is not a generic locking policy for hosts with arbitrary identity stores. Other hosts must serialize password and identity writes with recovery and lifecycle changes using their own verified transaction boundary. These tests are bounded races, not a proof over all possible interleavings. Revocation does not cancel requests that already passed authorization. The recovery worker now checks the result of outbox completion: a reclaimed lease cannot be reported as a committed acknowledgement. Ambiguous SMTP outcomes may resend the same link; no exactly-once delivery guarantee.

## Directory workload

The default fixture uses 10,000 synthetic accounts on SQLite and 100,000 on each server. Fixture inserts are outside the measured interval. Twenty samples per scenario are taken after a warm-up: first page, deepest page, literal substring search and descending email sort with status filtering. Pages contain up to 100 records. The test measures actual executed statements via DBAL logging middleware without storing queries or parameter values. It includes the single batched activity presence read, verifies totals and identities, checks the ORM UnitOfWork remains empty and enforces a 16 MiB incremental PHP-memory ceiling. Exact ID lookup uses one statement. Numbered multi-page results plus presence use three statements. For numbered first-page searches, the fixture checks one directory statement for 0, 10 and 100 matches, and two for 999 matches. Nonempty pages add one presence statement. The keyset_deep scenario uses the actual Doctrine adapter with a known exclusive ID boundary and batched presence, enforcing two statements and verifying the first and last IDs.

The NOVORA_SUMMARY line measures only the account section of the authorized Security Center. The Doctrine adapter must execute one statement. The retention fixture refreshes one of 501 expired presence rows just before the first delete using a second connection on server databases. Three batched deletes must leave the refreshed identity intact.

The NOVORA_PERF lines in CI report median and p95 elapsed milliseconds and incremental PHP peak memory. Timing is observational, not a portable latency SLA or a hard timing threshold on shared runners. The baseline fixture has only the account primary key. The indexed comparison below temporarily adds one secondary index to the disposable table. Leading-wildcard case-insensitive search and exact counts may scan large tables, and deep offset pagination has a growing database cost. Use a host-specific directory adapter with appropriate indexes/search/pagination strategy if the measured workload requires it.

These are service/ORM measurements, not end-to-end HTTP throughput or full production load tests. They exclude browser rendering, network RTT, password hashing at production cost, optional avatar/provider I/O, host voters and arbitrary integrations. The Doctrine history fixture checks two statements for 100 distinct actors (history plus scoped IDs) and one for an empty history. Adapters without batch support still require one scoped lookup per unique actor. Full lifecycle races, multi-node session handlers, provider latency, large retention datasets, and production resource sizing require separate host-specific validation. No runtime dependency or database schema change is introduced.

## Active accounts sorted by email

Compare `sorted_active` and `sorted_active_indexed` within the same job. Both read the first 100 active accounts using the Doctrine adapter, including the exact count and batched presence. Half the synthetic accounts are active. The second run adds a fixture-only B-tree on `(enabled, email DESC, id ASC)`. The equality filter comes first, followed by the requested sort and the ascending ID tie-breaker. Both runs verify all 100 IDs in order. A separate test checks tied emails across a page boundary. Server jobs refresh table statistics before each sort scenario. Index creation, removal and statistics collection are outside the measured intervals.

The extended server benchmark prints `NOVORA_SORT` for equivalent standalone count and page queries, including their EXPLAIN plans, median and p95 over 20 warm reads. Inspect the chosen key and sort operation for the page separately from the count. A fast ordered read can still leave an expensive exact count. The baseline runs first, so caching, statistics and concurrent maintenance can affect timings. The test makes no timing or planner assertions.

### Applying the result in a host

- Check the actual mapped names, collation, existing indexes, active fraction, tenant restrictions and frequent sort directions. Compare plans on representative staging data. A leading tenant equality condition may call for a different index.
- Test the mixed direction explicitly. Reversing a scan also reverses the ID tie-breaker. An unfiltered email sort or a leading-wildcard search has a different access pattern.
- Measure writes, disk use, build time, locking and replication lag before adopting an index. The host owns the migration and rollback. Review online build support for the deployed engine and version, and retain a way to remove just the new index if the workload regresses. The bundle never applies this fixture DDL to a host.

## Million-account comparison

Manual Database compatibility runs and pull requests from branches starting with `benchmark/` enable the comparison on DBAL 4 for each server. DBAL 3.10 keeps the normal compatibility workload. Each comparison creates a fresh 100,000-row fixture followed by a fresh 1,000,000-row fixture on the same runner. The fixed substring matches the first 999 accounts at both sizes. Compare `substring` with `keyset_substring` to see the cost of retaining an exact total when matches occur early. The `search_last` and `search_absent` numbered searches measure a single match at the final ID and no matches respectively. Both still require scanning the fixture. Presence is sparse (100 accounts). The last page advances from offset 99,900 to 999,900.

Alongside the ORM scenarios, `NOVORA_SQL` reports standalone DBAL reads for the exact count and the last page using OFFSET or a known ID cursor. Both page queries return the same five fields and must yield the same 100 ordered IDs. Each scenario has one warm-up and 20 timed samples with alternating execution order. The median averages samples 10 and 11 after sorting, and p95 is sample 19. The cursor comparison assumes sequential navigation in ascending ID order. It excludes total counting, cursor discovery, ORM hydration and presence. It does not measure arbitrary page jumps or filtered sorts.

To repeat the comparison, use the disposable server setup below with `NOVORA_MILLION_ACCOUNTS=1` added to the PHPUnit command. Allow for the database storage, transaction logs and temporary sort space required by one million synthetic rows.

To reproduce the fixture checks on a disposable service configured as in the workflow:

```bash
NOVORA_TEST_DATABASE=mysql NOVORA_DISPOSABLE_DATABASE=1 vendor/bin/phpunit --filter DirectoryPerformanceTest
NOVORA_TEST_DATABASE=mysql NOVORA_DISPOSABLE_DATABASE=1 php tests/database-concurrency.php
```

Never use a production database for these commands.

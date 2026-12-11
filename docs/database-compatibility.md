# Database compatibility — phase 19

The database compatibility workflow replaces the previous PostgreSQL-only directory job. It uses disposable local database services, not production connections.

## Target matrix

| Engine | Versions | Doctrine DBAL |
| --- | --- | --- |
| MySQL | 8.4 LTS | 3.10.x, 4.x |
| MariaDB | 11.4 LTS | 3.10.x, 4.x |
| PostgreSQL | 18 | 3.10.x, 4.x |
| SQLite | PHP bundled driver | Existing normal compatibility and Quality workflows |

The server jobs print the actual database version, DBAL version and detected platform, verify Unicode case conversion, and refuse a non-empty fixture database. The MySQL/MariaDB fixture uses utf8mb4 with utf8mb4_unicode_ci; PostgreSQL uses a UTF-8 C.UTF-8 locale. Results are specific to those tested versions and configurations. Arbitrary host collations, custom types, replication topologies, and other versions are not certified.

## Acceptance checks

- Directory: integer, string and guid IDs (native PostgreSQL uuid), boolean and JSON projection, pagination, sorting, literal wildcard escaping, Cyrillic search, exact canonical lookup, and invalid input.
- Activity: retention and purge, source isolation, password summaries, scoped actor visibility, monotonic presence and storage error handling.
- Managed sessions: registration, subject/source isolation, idle and absolute expiry, revocation and transaction separation.
- Risk and Security Center: correlation, deduplication, retention, bounded aggregates, authorization and partial data availability.
- Recovery outbox: encryption, rollback, receipt deduplication, independent connection visibility, stale lease rejection, retry and expiry.
- Real recovery persistence: actual SymfonyCasts token repository with ORM entities, issuance and redemption, database primary-key violation rolling back token and outbox, and rollback of credential flush and token removal. The fixture host owns the transaction; these are sequential correctness tests, not concurrent write stress tests.

Tests reuse the existing regression suite where possible. SQLite-specific full Unicode folding is not asserted for server collations. Stable ID lookups must match the exact canonical ID returned by the directory; the database's case/accent/space equivalence is not a substitute for identity equality. Existing installations must use their canonical IDs (including UUID casing). NUL is not accepted in stable IDs or search terms.

## Safety and verification

The fixture requires an explicit disposable-database opt-in for server tests, fixed loopback connection parameters, an empty dedicated database and a restricted list of fixture-owned tables for teardown. Never point it at real account data. Only a disposable database's encoding/collation is configured by the preflight. There is no production migration.

Run the existing normal PHPUnit suite for SQLite and consult the [database workflow](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/database-compatibility.yml) for all six server jobs. A passing run verifies the listed store and ORM scenarios, not every host-specific HTTP integration on every engine. The installed demo remains SQLite-based. Full host authorization, concurrency, performance and deployment verification are separate release gates.

The subsequent [concurrency and performance checks](concurrency-performance.md) run in every server database matrix job. They verify the specified independent-process scenarios and record query count, memory and timing observations on synthetic data.

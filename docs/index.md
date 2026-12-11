# Architecture and integration

The host application owns users, business rules, validation, authentication, and access scope. UserCenter owns presentation and optional security activity metadata. No `BaseUser`, traits, or extra interfaces are required on the host entity.

## Directory contract

`UserDirectoryInterface::search(DirectoryQuery): DirectoryPage` returns a page of projected `UserRecord` values, with a matching count. `find(string $id): ?UserRecord` returns the same projection or null. Use an immutable, stable identifier, not a mutable login/email when a database key is available. The read-only default ORM adapter obtains the actual identifier name from Doctrine metadata, projects only configured scalar fields, and uses two bounded queries for a list (count + rows). It does not load arbitrary associations or serialize entities. Sorting falls back to identifier order; ties have deterministic identifier ordering. On SQLite, the default adapter uses a connection-local function named `novora_uc_unicode_fold` and a query-local Doctrine output walker to fold both the search value and the mapped text to Unicode case-folded strings. It requires `ext-mbstring` and a supported native SQLite connection (PDO SQLite or SQLite3). It does not replace SQL `LOWER`, `LIKE`, collations or the host's ORM configuration. Reserve that function name; use a custom adapter if the host requires a different output walker. This is case folding, not accent removal or Unicode normalization. Other database platforms use their own LOWER/collation behavior; verify your actual database and collation. DBAL `guid` fields are converted to text in the search expression so native UUID columns can be searched without calling LOWER directly on a UUID. Literal percent, underscore and exclamation mark are escaped.

With custom logic, configure `adapter: App\User\MyDirectory` instead of `user_class` and implement the interface as a Symfony service. The adapter can use any source, but must enforce the host's authorization and tenant scope in both methods and in the matching count. The adapter must supply only safe, explicitly allowed display values. It must not pass through arbitrary objects, credentials, or raw user records. Only the default global-administrator, single-directory model is targeted initially; no general multi-tenant guarantee is made.

## Columns

Each key is a stable public grid column name. `field` is the mapped Doctrine property, not the database column. It defaults to the key. `label` is required. `type` is `text`, `boolean`, `datetime`, or `list` (list of strings, e.g. roles). Enable `searchable`/`sortable` explicitly. Searchable columns must be mapped text-like fields. The optional `status_column` references a boolean column key. For additional fields or derived values such as a concatenated name, relation or online status, use a custom adapter (or a cell template for rendering an already-projected value). Credential-like field names are rejected as defense in depth; the host must still review every field for sensitivity.

## Security boundary

The directory exposes read-only GET routes; separately enabled account actions are protected by CSRF and host-specific policies. Every action requires full authentication, a dedicated configured role and no active impersonation. The default adapter grants an authorized administrator access to the whole selected user directory; use a scoped custom adapter for per-user/per-tenant limits. Disable or omit route import until configured. No HTTP cache, password hashes, token data, or sensitive automatic discovery.

## Activity boundary

The optional [activity module](wiki/Activity-and-Presence.md) requires an explicit stable identity resolver and DBAL connection. It records only configured authentication events and recent authenticated presence, without touching host user tables. The directory uses one batched presence lookup for a page. Viewing requires a dedicated role, and the host must maintain matching source and tenant scope.

## Security Center boundary

The optional [Security Center](wiki/Security-Center.md) is a source-wide, read-only view over the existing directory and optional activity, risk and session stores. The explicit global security role and separate section permissions are required; selected account access remains scoped by the directory and session policy. Aggregates use bounded-time, source-filtered SQL, while the directory totals use its existing matching-count contract. No dashboard-specific persistence or new account mutation path is introduced.

## Roadmap

See [roadmap](roadmap.md) for staged implementation and acceptance gates.

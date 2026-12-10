# Architecture and integration

The host application owns users, business rules, validation, authentication, and access scope. UserCenter owns presentation and, in later milestones, optional security metadata. No `BaseUser`, traits, or extra interfaces are required on the host entity.

## Directory contract

`UserDirectoryInterface::search(DirectoryQuery): DirectoryPage` returns a page of projected `UserRecord` values, with a matching count. `find(string $id): ?UserRecord` returns the same projection or null. Use an immutable, stable identifier, not a mutable login/email when a database key is available. The read-only default ORM adapter obtains the actual identifier name from Doctrine metadata, projects only configured scalar fields, and uses two bounded queries for a list (count + rows). It does not load arbitrary associations or serialize entities. Sorting falls back to identifier order; ties have deterministic identifier ordering. Case-insensitive search depends on the database's LOWER/collation support. Literal percent and underscore are escaped.

With custom logic, configure `adapter: App\User\MyDirectory` instead of `user_class` and implement the interface as a Symfony service. The adapter can use any source, but must enforce the host's authorization and tenant scope in both methods and in the matching count. The adapter must supply only safe, explicitly allowed display values. It must not pass through arbitrary objects, credentials, or raw user records. Only the default global-administrator, single-directory model is targeted initially; no general multi-tenant guarantee is made.

## Columns

Each key is a stable public grid column name. `field` is the mapped Doctrine property, not the database column. It defaults to the key. `label` is required. `type` is `text`, `boolean`, `datetime`, or `list` (list of strings, e.g. roles). Enable `searchable`/`sortable` explicitly. Searchable columns must be mapped text-like fields. The optional `status_column` references a boolean column key. For additional fields or derived values such as a concatenated name, relation or online status, use a custom adapter (or a cell template for rendering an already-projected value). Credential-like field names are rejected as defense in depth; the host must still review every field for sensitivity.

## Security boundary

The initial directory exposes GET routes only. Every action requires full authentication, a dedicated configured role and no active impersonation. The default adapter grants an authorized administrator access to the whole selected user directory; use a scoped custom adapter for per-user/per-tenant limits. Disable or omit route import until configured. No HTTP cache, password hashes, token data, or sensitive automatic discovery.

## Roadmap (proposals, not implemented)

See [roadmap](roadmap.md) for staged implementation and acceptance gates.

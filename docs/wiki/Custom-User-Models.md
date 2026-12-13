# Custom user models

No inheritance, custom trait, extra user interface or modification to the host user table is required by the read-only directory.

The default adapter uses Doctrine metadata to resolve the mapped identifier and configured scalar fields. Single integer, string and guid identifiers are supported. UUIDs and ULIDs stored as ordinary strings are supported; native custom DBAL identifier types, composite keys, associations and derived values need a custom adapter.

For a nonstandard source, create an application service implementing [UserDirectoryInterface](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/src/Directory/UserDirectoryInterface.php) and configure its service ID:

```yaml
novora_user_center:
    adapter: App\User\MyDirectory
    access_role: ROLE_USER_CENTER_ADMIN
    columns:
        name:
            label: Name
            searchable: true
```

Implement `search(DirectoryQuery): DirectoryPage` and `find(string $id): ?UserRecord`. Use a stable identifier and return only explicit scalar display values, supported dates and lists of strings. Never return the raw entity or credentials.

The adapter must enforce the same authorization scope for list, count and detail lookup. A global role alone is insufficient for tenant-specific or department-specific access. The default adapter is intentionally global. The Security Center has a separate source-wide authorization boundary and must not be granted to tenant-local administrators merely because their directory is scoped.

## Adapter acceptance checklist

- Return matching, scoped totals after literal search and optional status filtering, before pagination. Use DirectoryQuery's validated public properties, not raw request parameters. Map its sort key to an explicit trusted field; use a stable identifier tie-breaker. Never concatenate untrusted SQL/DQL or permit arbitrary external query syntax.
- Clamp the requested page to DirectoryPage::pageCountFor(total, pageSize) before computing the offset, including empty results (page 1 of 1). DirectoryQuery accepts pages up to DirectoryPage::pageCountFor(PHP_INT_MAX, pageSize). Invalid or unrepresentable page numbers fall back to page 1. Return at most pageSize rows with the same stable identifiers and projected fields as find(). Treat IDs as exact, case-sensitive strings, not necessarily integers or login identifiers.
- Ensure find() returns null for missing or unauthorized IDs and does not leak rows from another viewer's scope. Protect all derived fields and lists; never include credential material or an ORM entity in UserRecord values. Keep authorization inside the host adapter and write policies, not in Twig.
- Test one authorized account, a denied account, an out-of-scope account, literal wildcard search, status filtering, page bounds and tied sort keys. If using a remote source, define failure behavior and bound requests; an outage is not an empty directory.

For working ORM integration with a string primary key and different login identifier, see the [existing Employee host fixture](https://github.com/alkinbg/NovoraUserCenterBundle/tree/main/examples/minimal-host). The [full demo](https://github.com/alkinbg/NovoraUserCenterBundle/tree/main/examples/demo) contains host-owned write and identity resolver implementations. Neither example is a generic multi-tenant adapter.

See [architecture and integration](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/docs/index.md) and [fixture models](https://github.com/alkinbg/NovoraUserCenterBundle/tree/main/tests/Fixtures).

[Back to home](Home.md)

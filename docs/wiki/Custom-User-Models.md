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

The adapter must enforce the same authorization scope for list, count and detail lookup. A global role alone is insufficient for tenant-specific or department-specific access. The default adapter is intentionally global.

See [architecture and integration](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/docs/index.md) and [fixture models](https://github.com/alkinbg/NovoraUserCenterBundle/tree/main/tests/Fixtures).

[Back to home](Home.md)

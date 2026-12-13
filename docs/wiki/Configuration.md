# Configuration reference

The configuration key is `novora_user_center`. Configure explicitly allowed display columns; the bundle never automatically exposes all properties of a user.

```yaml
novora_user_center:
    user_class: App\Entity\Employee
    access_role: ROLE_USER_CENTER_ADMIN
    page_size: 25
    status_column: enabled
    columns:
        number:
            field: personnelNumber
            label: Employee number
            searchable: true
            sortable: true
        name:
            field: displayName
            label: Name
            sortable: true
        enabled:
            field: active
            label: Account status
            type: boolean
    design:
        theme: auto
        title: directory.title
        layout: '@NovoraUserCenter/layout.html.twig'
```

| Key | Meaning |
| --- | --- |
| enabled | Default true for existing manual configurations. The Flex recipe explicitly sets false for an unconfigured installation; no directory mapping or enabled modules are allowed in inactive mode, and no routes may be imported. |
| user_class | Doctrine ORM entity class, for the default adapter |
| adapter | Host service ID implementing UserDirectoryInterface, instead of user_class |
| access_role | Dedicated privileged role; ROLE_USER is rejected |
| page_size | Integer from 1 to 100 |
| keyset_pagination | Optional boolean, default false. Navigate by ID without a total in the default order. |
| status_column | Optional key of a configured boolean column |
| columns | Required nonempty mapping of allowed column definitions when enabled |
| columns.*.field | Mapped property name, defaulting to the column key |
| columns.*.label | Required label or translation key |
| columns.*.type | text, boolean, datetime or list |
| columns.*.searchable | Explicit opt-in; text columns only |
| columns.*.sortable | Explicit opt-in; list columns are not sortable |
| columns.*.template | Optional trusted Twig cell template |
| editing.handler | Optional host service implementing UserEditHandlerInterface; disabled by default |
| impersonation.adapter | Optional host service implementing ImpersonationAdapterInterface; Symfony 8.2+ only |
| impersonation.landing_route | Trusted route to show after entering impersonation; required with an adapter |
| activity.identity_resolver | Optional host identity resolver; disabled by default |
| activity.source | Stable source namespace |
| activity.connection | Explicit DBAL connection service |
| activity.firewalls | Explicit list of monitored firewall names |
| activity.online_window | Recent activity threshold in seconds (default 300) |
| activity.write_interval | Minimum seconds between presence writes (default 60) |
| activity.retention_days | Retention in days (default 30) |
| activity.history_limit | Maximum events displayed (default 25) |
| password.min_length | Minimum Unicode codepoints (default 15) |
| password.max_length | Maximum Unicode codepoints (default 128; hard byte limit 4096) |
| password.min_strength | Symfony PasswordStrength score 1–4 (default 3) |
| password.check_compromised | Explicit opt-in external breach check, default false |
| password.additional_constraints | Optional host constraint provider service |
| password.change_handler | Optional host password change service |
| password.rate_limiter | Required limiter service when change handler is enabled |
| password.login_route | Required trusted login route after a successful change |
| sessions.identity_resolver | Optional host SessionIdentityResolverInterface service; disabled by default |
| sessions.connection | Independent committed DBAL connection to the session registry |
| sessions.source | Unique stable namespace for this application/firewall |
| sessions.firewall | Single security-enabled stateful interactive firewall |
| sessions.login_route | Trusted local sign-in route |
| sessions.admin_policy | Optional host SessionAccessPolicyInterface service; administrative access is disabled without it |
| sessions.idle_timeout | Idle expiry in seconds (default 3600) |
| sessions.maximum_lifetime | Absolute maximum lifetime in seconds (default 604800; maximum 2592000) |
| sessions.write_interval | Minimum seconds between registry touches (default 60; 10–3600, must be below idle timeout) |
| sessions.list_limit | Maximum displayed active sessions (default 50, maximum 100) |
| security_center.enabled | Enable the read-only, source-wide Security Center (default false) |
| security_center.list_limit | Maximum displayed recent alerts and activity events per section (default 50, maximum 100) |
| risk.identity_resolver | Optional ActivityIdentityResolverInterface service; disabled by default |
| risk.connection | Independent committed DBAL connection to risk tables |
| risk.source | Stable namespace for a single identity domain |
| risk.secret | Dedicated high-entropy secret of at least 32 bytes, provided through the host secret system |
| risk.firewalls | Explicit observed interactive firewall names |
| risk.retention_days | Retained observation and alert history (default 30; 1–365) |
| risk.geolocation_provider | Optional host GeoLocationProviderInterface service |
| risk.custom_detectors | Optional distinct list of trusted detector service IDs |
| risk.rules | Named rule configuration: enabled, score and rule-specific thresholds/windows |
| recovery.handler | Optional host RecoveryAccountHandlerInterface service; disabled by default |
| recovery.public_origin | Fixed HTTPS origin without path or trailing slash |
| recovery.sender | Sender email address |
| recovery.login_route | Trusted local login route after success |
| recovery.locale | Email translation locale (default en) |
| recovery.request_transport | Explicit durable asynchronous Messenger transport service |
| recovery.outbox_connection | Exact same DBAL connection service used for host token/password transactions |
| recovery.outbox_source | Unique non-empty source namespace (lowercase letters, digits, dot, underscore, hyphen; maximum 64 characters) |
| recovery.outbox_key | Dedicated base64-encoded random 32-byte encryption key from a secret store; never share with other sources |
| recovery.request_limiter | Required limiter service for requests |
| recovery.completion_limiter | Required limiter service for token handling |
| recovery.delivery_transport | Required dedicated synchronous TransportInterface service ID; ordinary MailerInterface is not accepted |
| recovery.token_repository | Required RecoveryTokenRepositoryInterface service, used directly by the token helper |
| recovery.token_lifetime | Token lifetime in seconds (default 3600) |
| recovery.token_throttle | Account-level issuance throttle in seconds (default 300; cannot exceed token lifetime) |
| avatar.name_column | Opt-in avatar display on a configured text column |
| avatar.provider | Optional host AvatarProviderInterface service |
| avatar.gravatar_email_column | Explicit email column for Gravatar; disabled by default |
| avatar.storage_directory | Private absolute storage directory, required for local uploads |
| avatar.source | Stable source namespace for local storage |
| avatar.identity_resolver | Host AvatarIdentityResolverInterface service for self-service |
| avatar.rate_limiter | Required limiter service for avatar writes |
| lifecycle.handler | Optional host UserLifecycleHandlerInterface command handler |
| lifecycle.form | Required UserLifecycleFormInterface HTTP adapter when lifecycle operations are enabled |
| lifecycle.operations | Explicit enabled operations: create, roles, enable, disable, delete (default empty) |
| design.theme | auto, light or dark |
| design.layout | Trusted Twig layout with a body block |
| design.title | Directory title or translation key |

Use `php bin/console config:dump-reference novora_user_center` for the installed version's complete configuration definition (including all risk rule parameters). The source definition takes precedence over this overview. Use `debug:config novora_user_center` only in a controlled environment and do not publish configuration output: configured secrets and service details may be sensitive. Configuration can compile before the default ORM adapter validates actual mapped property types; exercise list and detail queries as part of your integration test.

See [Activity and Presence](Activity-and-Presence.md) and [Account Actions](Account-Actions.md) for role, form and firewall requirements.

See [Password Management](Password-Management.md) for the separate password route and recovery hooks. See [Password Recovery](Password-Recovery.md) for complete recovery, token persistence and worker setup.

See [Avatar Management](Avatar-Management.md) for upload and provider requirements.

See [User Lifecycle and Roles](User-Lifecycle.md) for transactional write policies and permissions.

See [Session Management](Session-Management.md) for revocation, firewall compatibility and rollout requirements.

See [Risk Detection](Risk-Detection.md) for rule defaults, privacy, trusted proxies, GeoIP and custom detectors.

See [Security Center](Security-Center.md) for route import, global operator permissions and section-specific visibility.

## Directory and recovery input handling

The directory accepts up to 200 Unicode code points after trimming whitespace. Malformed or oversized searches return HTTP 400 with a translated message and skip the directory lookup. An empty search still clears the filter.

For a nonempty search on the first numbered page, the Doctrine adapter requests one extra row. If all matches fit, their count is already known. Otherwise the adapter runs a separate filtered count for the exact total. Later pages still count first to clamp the page number. A literal substring search can still scan the entire table, even when there are no matches.

On MySQL and MariaDB, map unsigned integer identifiers with Doctrine's `options: ['unsigned' => true]`. The directory preserves unsigned BIGINT identifiers as decimal strings, including values above PHP_INT_MAX. Host adapters must preserve the same exact IDs.

Recovery settings such as `public_origin` and `sender` accept Symfony environment placeholders. The RecoverySettings constructor validates the resolved values when the service is instantiated. Exercise recovery in deployment checks even if cache warmup succeeds.

[Back to home](Home.md)

## Optional keyset pagination

Set `keyset_pagination: true` in the bundle configuration (as a child of `novora_user_center`). The default Doctrine directory uses ascending ID order, fetching up to `page_size + 1` rows without a count or offset. Exclusive `after` and `before` parameters contain stable IDs already used in profile URLs. Every read applies current ORM filters, search and status. Navigation reflects live data. A deleted boundary need not exist, and a stale empty page offers a first-page link.

In this mode, the default order ignores numeric page requests. The UI omits exact totals and page numbers. Explicit column sorting and adapters without `KeysetDirectoryInterface` retain numbered pagination. Clear the sort to resume ID navigation. Custom templates must support `DirectorySlice` (items, previous and next) before opting in. Custom adapters implementing `slice()` must enforce the same visibility and filters as `search()` and reject invalid boundaries. The existing `search()` contract is unchanged. Disable the option to restore numbered navigation.

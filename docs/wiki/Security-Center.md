# Security Center

The Security Center is a read-only administrative dashboard over the existing directory, optional activity, managed-session and risk stores. It does not replace authentication or introduce a new write path. No new database table, user entity field, mandatory frontend framework or package dependency is required.

## Enable the dashboard

```yaml
novora_user_center:
    security_center:
        enabled: true
        list_limit: 50
```

Import the route with the same prefix as the directory routes, behind the existing security-enabled firewall:

```yaml
novora_security_center:
    resource: '@NovoraUserCenterBundle/config/security_center_routes.php'
    prefix: /admin/user-center
```

Open `/admin/user-center/security` (or your own configured prefix). The directory header and account profile display links only when the dashboard is enabled and authorized. Install the optional module tables before enabling their corresponding modules; the dashboard does not install them.

## Authorization and scope

The dashboard is disabled by default. Access requires full authentication, the configured directory administrator role, ROLE_USER_CENTER_SECURITY, and no active impersonation. ROLE_USER_CENTER_SECURITY explicitly grants eligibility for **source-wide** security visibility. Grant it only to trusted global security operators, not tenant-local or delegated directory administrators. The following additional roles are independently checked before reading the corresponding enabled stores:

| Section | Required additional permission |
| --- | --- |
| Account counts and allowed selected account fields | Base dashboard access |
| Presence and activity | ROLE_USER_CENTER_ACTIVITY |
| Managed-session aggregate counts | ROLE_USER_CENTER_SESSIONS_VIEW |
| Account-specific session counts and link | ROLE_USER_CENTER_SESSIONS_VIEW and the existing host SessionAccessPolicyInterface |
| Risk observations and alerts | ROLE_USER_CENTER_RISK |

An unauthorized or disabled section is omitted and is not queried. An authorized section whose read fails is marked unavailable; its exception details are not rendered. This is a read-only interface: no role changes, session revocation, alert dismissal or account state changes are performed by its controller. Existing mutation routes and policies remain in force.

The directory totals reflect the adapter's own scope; account drill-down uses its scoped find method and exact stable ID. Telemetry counts and source-wide lists reflect the explicitly configured namespaces of the respective stores, which may include deleted accounts or unknown submitted identifiers. They are **not** automatically joined to, or tenant-filtered by, the directory adapter. Use a single compatible identity domain and a global operator policy for all configured sources. For tenant-specific security dashboards, build host-owned scoped read models; do not grant the bundled global role as a substitute.

## Reading the dashboard

- Account counts use the adapter's matching totals, including separate active/disabled totals only when a boolean status column is configured. The default Doctrine adapter computes all three counts in one query. A null status contributes only to the overall total. Custom adapters may implement DirectorySummaryInterface using the same scope as search(). Existing adapters retain the search-based fallback. Account status is not a guarantee of valid credentials or current access.
- Recent presence counts identities observed within the configured presence window. Managed-session counts reflect registered, unrevoked, non-expired browser sign-ins, not live browser connections or API credentials.
- Risk observations include accepted interactive sign-ins, failed interactive authentications (including unknown identifiers) and admitted recovery requests. Activity is the known-account observational history; those numbers can legitimately differ. The dashboard does not add them together.
- Period filters are 24 hours, 7 days and 30 days, ending at the request's timestamp. The actual history start is clipped independently to each store's retention. Current account/presence/session totals are not filtered by the historical period.
- Severity labels group scores 1–39 (low), 40–69 (medium), 70–100 (high). These are display bands, not probabilities or automatic actions. The severity filter affects only the bounded recent alert list, not the overall risk counts. Latest lists are capped at list_limit (1–100); totals count the selected retained scope, not the displayed rows.
- The selected account view is reached from its directory profile, or by supplying an exact stable directory ID as the id query parameter. It shows only known account-linked activity and alerts. Recovery requests and network-level alerts without an account association remain in the global view, not falsely attributed to that account.
- Alerts show translated rule labels, severity, observed/threshold values when supplied, optional country context and timestamps in UTC. The dashboard does not reverse hashes into accounts, expose subject/correlation keys or expose registry/session references. Consequently, global account-linked alerts do not include an inferred name or direct profile link; start at a known directory account for drill-down.

A zero count means zero matching retained records were read successfully, not proof that the system was secure or continuously observed. Counts are best-effort independent reads and may change between queries; there is no cross-database atomic snapshot. Account totals, presence and session counts may differ in scope. Use the existing deployment health and operational monitoring for collector availability.

## Privacy and performance

The dashboard uses private, no-store, no-referrer and noindex responses. Keep it behind the host's trusted authentication and authorization boundaries, redact query strings as appropriate in operational logs, and disable production profiling. Matched bundle error responses receive the same headers from the response listener. Protect pre-routing errors and host/proxy responses separately. The page renders only explicitly projected account fields and minimal alert/event data. No secret keys, raw IP addresses, reset links, session IDs, credentials or raw user-agent strings are displayed by this module.

Aggregate queries use the existing source/time indexes, server-side counts and grouped summaries. Account counts reuse the directory search contract (bounded page and matching count); no full directory scan is used to infer identities from hashes. Lists fetch at most the configured limit. No automatic refresh or polling is installed. Test the actual database, retention volume, query plans, proxy configuration and host authorization before production.

## Design

Use the existing design.layout and design.theme configuration. Override `security_center/index.html.twig`, `summary.html.twig`, `alerts.html.twig` and `activity.html.twig` within `templates/bundles/NovoraUserCenterBundle/security_center/` (the first path is relative to that override directory as `index.html.twig`). The index exposes `security_center_summary`, `security_center_alerts` and `security_center_activity` blocks. The CSS uses the existing theme tokens and uc-sc-* components, including additional severity background/text tokens. English and Bulgarian labels are included. Custom detectors may supply risk.CODE translations. Preserve the role gates, data minimization, accessible severity text and bounded reads when overriding.

See the [local demo](https://github.com/alkinbg/NovoraUserCenterBundle/tree/main/examples/demo) for a disposable installation with synthetic accounts. Production integration, performance, multi-node behavior and visual/accessibility testing remain release gates.

[Back to home](Home.md)

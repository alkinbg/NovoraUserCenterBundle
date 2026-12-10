# Suspicious authentication activity

The risk engine is optional and alert-only. It observes selected Symfony interactive sign-in events and syntactically valid built-in recovery requests admitted by the IP limiter. It does not replace authentication, login throttling, MFA, a WAF, SIEM or a general HTTP traffic monitor. It does not block accounts or revoke sessions because of a heuristic finding. Missing alerts do not establish that an account is safe.

## Enable and configure

```yaml
novora_user_center:
    risk:
        identity_resolver: App\Security\ActivityIdentityResolver
        connection: doctrine.dbal.security_connection
        source: accounts-web
        secret: '%env(NOVORA_RISK_SECRET)%'
        firewalls: [main]
        retention_days: 30
        # geolocation_provider: App\Security\LocalGeoLocationProvider
        custom_detectors: []
        rules:
            brute_force:
                enabled: true
                threshold: 5
                window: 300
                score: 65
            failed_client: { enabled: true, threshold: 20, window: 300, score: 60 }
            password_spraying: { enabled: true, threshold: 10, window: 600, score: 75 }
            recovery_requests: { enabled: true, threshold: 5, window: 1800, score: 55 }
            recovery_target: { enabled: true, threshold: 5, window: 1800, score: 55 }
            unfamiliar_client: { enabled: true, score: 35 }
            new_country: { enabled: true, score: 50 }
            impossible_travel:
                enabled: false
                minimum_distance_km: 500
                maximum_speed_kmh: 900
                window: 86400
                score: 80
```

All shown values are defaults except the explicit host settings. The module is disabled unless an identity resolver is configured. Implement the existing ActivityIdentityResolverInterface even when the activity module is disabled. Return the exact stable directory ID for known users, and null for unknown/out-of-scope identities. Resolve failed logins without exposing submitted values to logs. Use a single identity domain per source, including across configured firewalls.

Generate a dedicated high-entropy secret (for example with `openssl rand -hex 32`) and store it in the host's secret system. At least 32 bytes are required. Never commit it, reuse a public value or expose it through configuration/debug output. Rotation changes correlation keys and their history; coordinate rotation with retention/cleanup. It is not the application authentication secret.

Configure the DBAL connection to read committed current data and to write independently of application transactions. It may be shared with the independent activity connection. Review a host migration from RiskSchema::tables(), or create the missing tables with:

```bash
php bin/console novora:risk:maintenance install
```

The installer creates missing tables only and does not change existing schemas.

## Signals and interpretation

| Rule | Observation | Default score |
| --- | --- | ---: |
| brute_force | Failed interactive authentications for the same resolved account or normalized submitted identifier, including across IP addresses | 65 |
| failed_client | Failed interactive authentications from one correlated client IP | 60 |
| password_spraying | Distinct failed targets from one correlated client IP | 75 |
| recovery_requests | Admitted valid recovery requests from one correlated client IP | 55 |
| recovery_target | Admitted valid recovery requests for one normalized submitted identifier | 55 |
| unfamiliar_client | Accepted interactive sign-in with a previously unobserved coarse browser/platform/device combination, after a known baseline | 35 |
| new_country | Accepted interactive sign-in with a previously unobserved IP-derived country, after a known baseline; requires a provider | 50 |
| impossible_travel | Conservative lower-bound travel speed between consecutive located accepted sign-ins exceeds a configurable threshold; opt-in and requires a provider | 80 |

Thresholds count the current observation plus matching retained prior observations inside the configured sliding time window, inclusive at the current second. Password spraying is a multi-target failure heuristic; the engine does not inspect passwords or establish that the same password was tried. Failed authentication events can include invalid CSRF, account-status errors and other authentication failures. A known account's involvement does not imply wrongdoing by that user. Network-level alerts deliberately have no subject account. Recovery monitoring is before identifier admission/account lookup, so it includes known and unknown submitted identifiers without account enumeration or claiming an email was sent. It excludes requests rejected by the IP limiter, malformed forms and invalid CSRF. Custom recovery controllers may call RiskListener::recoveryRequested after equivalent admission/validation.

The score is an operator-configured severity hint from 1 to 100, **not a probability of compromise**, combined risk score or authorization decision. Findings contain a stable detector code, score, timestamp, optional subject pseudonym, and applicable observed value and threshold; location findings can include country codes. The new-client rule recognizes coarse user-agent combinations, not actual unique physical devices. No active browser fingerprinting, canvas probing or client-side scripts are used. A missing profile/location or first observation creates no novelty alert. The novelty baseline is retained successful history, not a permanent trusted-device list.

Alert deduplication is by source, detector, scope and fixed time bucket. Threshold rules use their configured window, novelty rules use a one-day bucket per new context, and travel uses its configured window. The first alert within a bucket is kept; subsequent observations still enter retained history. Bucket boundaries can produce adjacent alerts. Concurrent observations are best-effort and can miss a threshold crossing or see the same prior history; the unique alert key deduplicates inserts. No exact distributed rate limiting, guaranteed delivery, incident-state workflow or notification delivery is provided. Use Symfony's login throttling and upstream abuse protection independently.

## Optional geolocation

Implement GeoLocationProviderInterface::locate(string ip): ?RiskLocation with a maintained, licensed local IP database if possible. No bundled GeoIP database, network geolocation dependency or external service call is configured by default. The provider is invoked only on accepted interactive sign-ins with a global IP address, not on failures or recovery requests. Return null for unknown or unsuitable data. For country novelty, supply an uppercase two-letter country code. For travel, supply a latitude, longitude and defensible accuracy radius in kilometers. Coordinates are reduced to one decimal degree and the uncertainty radius is increased when rounding changes the position. Coordinate persistence is disabled unless impossible travel is enabled.

The travel rule compares the latest prior successful observation within its configured window; it skips missing coordinates, identical client IP keys and insufficient lower-bound distance. It subtracts both uncertainty radii from the great-circle distance before estimating speed. The result is a heuristic about IP-derived estimates, not evidence that a person physically traveled. VPNs, mobile gateways, corporate NAT/proxies, changing geolocation databases, spoofable client headers and clock discrepancies cause false positives or missed signals. Do not treat impossible travel as proof. If prior sign-ins share a timestamp, ordering is deterministic but cannot establish their real sequence.

Configure Symfony trusted proxies and headers accurately, and enforce the real network boundary. The module uses Request::getClientIp(), not direct untrusted forwarded headers. It normalizes IPv4/IPv6 and mapped IPv4 addresses for HMAC correlation. It cannot discover a client behind an incorrectly configured proxy, identify a person from a shared IP or prevent distributed attacks. A custom provider that calls a network service exposes IP data to that provider and adds latency; the host must review its privacy, licensing and timeout policy.

## Extensions and read model

Implement RiskDetectorInterface in a trusted host service and add the service ID to custom_detectors. The detector receives a validated, pseudonymous RiskObservation and a source-scoped RiskHistoryInterface exposing bounded-time query methods. Return null or a RiskFinding with a unique rule code, a score, a 64-character lowercase hex scope key, optional subject key and a deduplication window. Do not make authentication decisions, store raw secrets or perform unbounded/external work in the detector. Custom rules are synchronous trusted application code and need their own tests. The built-in threshold and context detectors are registered through normal Symfony dependency injection.

RiskStore::recentAlerts(now, limit, subjectId) returns up to 100 retained alerts; the subject filter is optional. This is a read model for a separately authorized host security interface, **not** an authorization API. Do not expose it directly to regular users or unscoped tenants. The optional [Security Center](Security-Center.md) provides an authorized read-only overview and account-filtered view; aggregate alerts remain source-wide. English/Bulgarian message keys use risk.CODE; provide translations for custom codes.

Monitoring deliberately fails open: detector, lookup or risk-storage failures are logged with sanitized exception type and do not deny sign-ins. Invalid configuration or custom service construction failures must be caught during deployment validation. This is different from managed-session enforcement, which fails closed. Watch monitoring health and keep the independent DBAL connection fast. Each observed authentication/recovery event performs indexed history queries and a write; apply throttling, retention, capacity testing and infrastructure monitoring. No per-page-visit tracking is added.

## Privacy and maintenance

The risk tables store no raw IP addresses, submitted login names, raw user-agent strings, passwords, reset tokens, cookies or authentication tokens. IP, target and client-profile correlation keys use a source/domain-separated HMAC. The known subject key follows the existing SHA-256 directory pseudonym, so it may be guessable for small numeric IDs. These data are pseudonymous personal/security data, not anonymized records. Country and optional coarse coordinates also require a lawful purpose, restricted access and appropriate retention. Protect the database, secret, application logs, proxies and observability system separately.

```bash
php bin/console novora:risk:maintenance purge
php bin/console novora:risk:maintenance forget USER_ID
```

Purge removes observations and alerts older than the configured retention; history reads exclude expired observations even before purge. Schedule purge according to the host's retention policy. Forget removes known account-linked observations and alerts for that stable ID within the configured source. It does not link anonymous submitted-identifier events or aggregate network alerts to that person; those are removed by retention or a host-owned erasure process. Never reuse stable IDs. Do not interpret absence of historic records as absence of past incidents.

The demo exercises SQLite and standard Symfony form login with synthetic accounts, including risk storage failure. Geographic decisions use synthetic location fixtures in tests, not a live IP database. Real host integration, parallel event volume, production MySQL/PostgreSQL performance, independent security review and actual GeoIP accuracy remain verification gates.

## Further reading

- [OWASP Logging Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Logging_Cheat_Sheet.html)
- [OWASP Credential Stuffing Prevention Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Credential_Stuffing_Prevention_Cheat_Sheet.html)

[Back to home](Home.md)

# Novora UserCenter: local Symfony demo

This is a separate Symfony application that installs the bundle from the surrounding checkout using a Composer path repository. It demonstrates real form authentication, an existing Doctrine user model, a customized layout and synthetic SQLite data. It requires PHP 8.4+, Composer 2, GD and PDO SQLite. It is not a production deployment template.

The demo starts in English by default. Bulgarian is available for localization testing by setting NOVORA_DEMO_LOCALE=bg before first container compilation in a fresh disposable checkout. For public screenshots use the English configuration. See the [English showcase](../../docs/screenshots.md) and [internationalization guide](../../docs/wiki/Internationalization.md).

## Run locally

From the repository root:

```bash
cd examples/demo
composer install
export APP_SECRET="$(php -r 'echo bin2hex(random_bytes(32));')"
export NOVORA_RECOVERY_OUTBOX_KEY="$(php -r 'echo base64_encode(random_bytes(32));')"
read -r -s -p 'Local demo password (at least 12 characters): ' DEMO_PASSWORD
echo
export DEMO_PASSWORD
php bin/console demo:seed
php bin/console novora:activity:maintenance install
php bin/console novora:sessions:maintenance install
php bin/console novora:risk:maintenance install
php bin/console messenger:setup-transports
php bin/console novora:recovery:outbox install
unset DEMO_PASSWORD
php bin/console assets:install public
php -S 127.0.0.1:8080 -t public
```

Open [http://127.0.0.1:8080/](http://127.0.0.1:8080/). Use the password you supplied during setup:

| Account | Expected access |
| --- | --- |
| admin@example.test | Directory, profile editing and (Symfony 8.2+) native impersonation |
| viewer@example.test | Authenticated, but directory access denied |

The demo is intentionally limited to the PHP development server and loopback requests. Do not bind it to a public interface, expose it through a proxy, or import real user data. The seed command never drops tables or changes existing passwords. To start over, use a fresh disposable checkout rather than overwriting an existing database.

## What to explore

- A real independent user model: `src/Entity/DemoAccount.php`.
- A host-owned login and role configuration: `src/Kernel.php`.
- Search, sorting, pagination, status filtering and a date field.
- A custom name cell template and host layout.
- CSS overrides in `public/demo.css`, with automatic dark mode.
- Anonymous and regular-user access denial.

Open the profile for `viewer@example.test` (ID 2) as the administrator to edit its name/department or, on Symfony 8.2+, impersonate the viewer. The host policy protects administrator accounts and rejects disabled impersonation targets. The banner on the account page provides a POST-only exit. The separate lifecycle module now manages ordinary accounts. Administrative passwords remain outside its scope. Presence and authentication activity are stored in a separate SQLite database and are visible only to administrators with the activity role. Own-password changes now use the bundle's shared policy, Symfony Forms, a rate limiter and a host-owned compare-and-swap handler. The demo exposes a Change password link for authenticated users. Password history is recorded in the existing activity database. Local avatar self-service is enabled, with private files under `var/avatars`. The complete recovery UI is enabled for eligible synthetic regular accounts. The alert-only risk engine is enabled for the synthetic main firewall.

The demo requires a fresh synthetic database to seed the new administrator roles (including lifecycle permissions) and its lifecycle sequence; it deliberately does not update an existing database.

## HTTP regression test

Run `bash tests/http-smoke.sh` in a fresh disposable demo checkout with its Composer dependencies installed. The script creates synthetic accounts and a random local-only password, starts the PHP development server, performs real CSRF-protected logins, and checks directory access, search and profile rendering. It refuses to overwrite an existing SQLite database. GitHub Actions runs this check on every change.

The HTML-only preview in the parent directory is a design mockup. This application exercises actual Symfony routes and templates.

The activity database is `var/activity.sqlite`, separate from `var/demo.sqlite`. Sign in as `directory@example.test` with the supplied demo password to verify that ordinary directory administrators cannot see security activity. Sign in as the full administrator to see recorded events. Run `php bin/console novora:activity:maintenance purge` to delete expired rows in the configured source.

The password change route is `/account/password`. The current password, confirmation and policy must pass; a successful change signs out the current session. Sign in with the new password. The demo deliberately limits submissions to six per account per ten minutes. Never run this demo with real accounts, or enable request-body logging/profiling on password routes.

Use the Manage avatar link to upload a JPEG or PNG or remove your local avatar. The directory uses initials until a photo is available. The demo does not contact Gravatar or other external providers. Local files are stored outside `public/`; ordinary users cannot download another account's avatar through the administrative route.

## User lifecycle

The full administrator can create a regular user with an initial password satisfying the shared policy. New accounts are disabled until explicitly enabled. The only delegatable role is `ROLE_DEMO_REPORTS`; the demo does not grant administrator permissions. All privileged accounts and the acting administrator are protected. Deletion is allowed only for disabled ordinary accounts, with explicit confirmation. SQLite lifecycle writes serialize on a dedicated sequence row, allocate non-reused numeric IDs and recheck fresh account state inside the transaction. The firewall checker rejects disabled logins, and the demo's security equality check invalidates refreshed sessions when status, roles or the password change. This is demo-specific, not a universal session-revocation mechanism. Deletion retains separate avatar files and activity history until the host's cleanup/retention process runs. Never use real accounts in the demo.

## Password recovery

Use Forgot your password? on the signed-out login page and request a link for `viewer@example.test`. In another terminal, with the same APP_SECRET and NOVORA_RECOVERY_OUTBOX_KEY, run `php bin/console messenger:consume novora_recovery --limit=1 --time-limit=15` and then `php bin/console novora:recovery:outbox deliver`. The first command commits the token and encrypted outbox payload; the second sends the link. Run the delivery command regularly for bounded retries. The demo never sends network mail; it writes the HTML and text bodies into a private `var/mailbox/message-*` fixture. Read the local text body and use the `/reset-password/verify?token=...` path on your loopback server instead of the synthetic configured origin `https://demo.example.test`. Do not publish mailbox files, links or request logs. The reset token is one-time, expires after one hour and is bound to the account's current credential/address state. Administrator accounts are excluded by demo policy. Request rows, outbox and password writes use the exact same DBAL connection and the SQLite lifecycle guard. The installed demo tests inject failures into the actual token and outbox INSERTs and verify both tables remain empty. The private mailbox implements the synchronous transport contract; general application mail configuration is untouched. The smoke test exercises the real issuance worker, token/outbox transaction, a simulated temporary mail failure, retry of the same committed token in another process, and reset routes. The demo itself does not send SMTP; the Quality workflow separately exercises the actual Symfony SMTP transport against a disposable loopback server, including temporary rejection and retry. Production mail delivery remains host-specific. For a fresh demo, seed and set up transports before using the workflow; do not overwrite an existing demo database.

## Managed sessions

The demo enables the registry for its interactive main firewall. Open My sessions while signed in, or Managed sessions on a user profile as the full administrator. Sign in using two independent browser profiles to exercise individual or bulk revocation. A revoked managed browser is signed out and redirected to the local sign-in route on its next request. The demo policy permits administrative revocation only for ordinary accounts. The current session is protected from its own revocation controls; use the normal logout link instead. Registry storage lives in the activity SQLite database, on a connection independent of account writes. Install the table before starting the application, and use a fresh disposable checkout after updating demo fixtures. Run novora:sessions:maintenance purge to remove ended/expired records. The registry does not store raw session IDs, IP addresses, or complete user-agent strings. The device labels are untrusted approximations, not unique physical device fingerprints.

## Authentication risk monitoring

The synthetic demo enables risk monitoring on `main` with lower fixture thresholds than the package defaults, and uses the demo application secret for keyed correlation. Production applications should use a separate dedicated risk secret. The demo has no GeoIP provider and never calls a network geolocation service. The real HTTP smoke test verifies repeated login failures, distinct-target failure bursts, new client profiles, recovery requests, pseudonymous storage, and fail-open authentication when the risk table is unavailable. The alert read model is available through RiskStore and the authorized Security Center. Use `php bin/console novora:risk:maintenance purge` for retention. See [Risk Detection](../../docs/wiki/Risk-Detection.md).

## Security Center

As the full administrator, open Security Center from the directory (`/admin/security`). Select 24 hours, 7 days or 30 days and optionally filter the alert list by severity. From a user profile, open Account security to see that account's retained observations and authorized session count. The dashboard uses the existing layout and stores; it does not install additional tables. Ordinary users and the directory-only administrator cannot enter. The smoke test also verifies partial section grants, source-wide counts, invalid query rejection, no-store responses, impersonation denial and continued dashboard rendering during a risk-table outage. See [Security Center](../../docs/wiki/Security-Center.md).

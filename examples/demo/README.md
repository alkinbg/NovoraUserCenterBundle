# Novora UserCenter: local Symfony demo

This is a separate Symfony application that installs the bundle from the surrounding checkout using a Composer path repository. It demonstrates real form authentication, an existing Doctrine user model, a customized layout and synthetic SQLite data. It requires PHP 8.4+, Composer 2 and PDO SQLite. It is not a production deployment template.

## Run locally

From the repository root:

```bash
cd examples/demo
composer install
export APP_SECRET="$(php -r 'echo bin2hex(random_bytes(32));')"
read -r -s -p 'Local demo password (at least 12 characters): ' DEMO_PASSWORD
echo
export DEMO_PASSWORD
php bin/console demo:seed
unset DEMO_PASSWORD
php bin/console assets:install public
php -S 127.0.0.1:8080 -t public
```

Open [http://127.0.0.1:8080/](http://127.0.0.1:8080/). Use the password you supplied during setup:

| Account | Expected access |
| --- | --- |
| admin@example.test | User directory and read-only profiles |
| viewer@example.test | Authenticated, but directory access denied |

The demo is intentionally limited to the PHP development server and loopback requests. Do not bind it to a public interface, expose it through a proxy, or import real user data. The seed command never drops tables or changes existing passwords. To start over, use a fresh disposable checkout rather than overwriting an existing database.

## What to explore

- A real independent user model: `src/Entity/DemoAccount.php`.
- A host-owned login and role configuration: `src/Kernel.php`.
- Search, sorting, pagination, status filtering and a date field.
- A custom name cell template and host layout.
- CSS overrides in `public/demo.css`, with automatic dark mode.
- Anonymous and regular-user access denial.

The bundle is still read-only. Presence tracking, avatars with upload, account mutation, password management, impersonation controls and suspicious activity detection are not yet available.

## HTTP regression test

Run `bash tests/http-smoke.sh` in a fresh disposable demo checkout with its Composer dependencies installed. The script creates synthetic accounts and a random local-only password, starts the PHP development server, performs real CSRF-protected logins, and checks directory access, search and profile rendering. It refuses to overwrite an existing SQLite database. GitHub Actions runs this check on every change.

The HTML-only preview in the parent directory is a design mockup. This application exercises actual Symfony routes and templates.

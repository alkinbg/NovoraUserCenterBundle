# Installation

This project has no stable Packagist release. Use an approved source checkout and a disposable copy of your existing Symfony application. The bundle does not replace your authentication, user entity or existing administration routes.

## Requirements

PHP 8.4+ within the Composer-supported range, Symfony 7.4 or 8.1+, Doctrine ORM 3, DBAL 3.10+ or 4.x, DoctrineBundle 2.14+ or 3.x, Twig, translation and assets. Symfony 8.0 is not in the declared constraint. The CI matrix tests Symfony 7.4, 8.1 and 8.2, not every future Symfony release. SQLite Unicode search requires ext-mbstring. Check the [database matrix](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/docs/database-compatibility.md) for tested versions and collations.

The default directory is read-only. Mailer, Messenger, ResetPasswordBundle and GD are not required for this first integration. Optional modules have their own prerequisites.

## Step 1: install the local source

Run in the existing application's root, not in the bundle directory:

```bash
composer config repositories.novora-user-center path /absolute/path/to/NovoraUserCenterBundle
composer require 'alkinbg/novora-user-center-bundle:@dev'
```

The stability flag applies to this unreleased dependency; do not lower your application's global minimum-stability. Review the Composer diff and lock file, and do not resolve conflicts by forcing unsupported versions or ignoring platform requirements. A path repository may symlink the working tree; a lock file alone does not freeze mutable local files. Use an immutable reviewed checkout for repeatable staging tests. A candidate Flex recipe is maintained and exercised in this repository; it is not published to the official or contrib recipe index. Follow [Flex Installation](Flex-Installation.md) for the inactive installation and removal contract. For a manual install in a Flex host without the recipe, use composer require with --no-scripts if the host's post-update scripts would otherwise boot the unconfigured bundle; configure it before running the host's normal scripts. Do not use --no-scripts to bypass an unreviewed recipe.

## Step 2: register the bundle

Add this entry inside the application's existing `config/bundles.php` array, if it is not already present:

```php
Novora\UserCenterBundle\NovoraUserCenterBundle::class => ['all' => true],
```

Register and configure in the same change. The historical default is enabled; an enabled bundle still requires at least one display column and a mapped class or custom adapter. The candidate recipe explicitly sets enabled: false until the host is ready. This inactive state is only for initial installation, not an emergency switch for a configured managed-session or recovery system. The route imports must remain absent in inactive mode.

## Step 3: map your own fields

Create `config/packages/novora_user_center.yaml`:

```yaml
novora_user_center:
    enabled: true
    user_class: App\Entity\User
    access_role: ROLE_USER_CENTER_ADMIN
    columns:
        email:
            label: Email
            searchable: true
            sortable: true
```

Use the actual Doctrine entity class and mapped PHP property in your application. If your login identifier is not an email, choose another explicitly approved textual field. Start with one field, then add additional fields individually. The [richer User example](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/examples/novora_user_center.yaml) assumes fullName, email, roles and enabled properties; the [Employee example](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/examples/employee.yaml) uses different property names. These are examples, not mandatory entity changes. See [Custom User Models](Custom-User-Models.md).

## Step 4: mount routes without replacing host routes

Copy [examples/routes.yaml](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/examples/routes.yaml) into `config/routes/novora_user_center.yaml`:

```yaml
novora_user_center:
    resource: '@NovoraUserCenterBundle/config/routes.php'
    prefix: /admin/user-center
```

Choose an unused prefix inside the application's authenticated firewall. Preserve the existing authentication provider, login routes and firewall ordering. Grant ROLE_USER_CENTER_ADMIN only to administrators allowed to see the configured directory; do not grant it through ROLE_USER. The default adapter is global. Do not copy example security configuration over your own.

## Step 5: verify and open the directory

Enable Twig, the translator and asset support in the host's existing framework configuration. Retain the application's own default locale and existing fallbacks, adding en as the final fallback if it is not already present. See [Internationalization](Internationalization.md). Then run:

```bash
php bin/console assets:install public
php bin/console lint:container
php bin/console debug:router novora_user_center_index
php bin/console router:match /admin/user-center/users --method=GET
php bin/console config:dump-reference novora_user_center
```

If using a different document root, install assets there. For host layouts include the stylesheet described in [Design and Theming](Design-and-Theming.md). Inspect the full route collection with debug:router; route matching must resolve to the Novora controller at the new prefix and the existing controller at existing paths. A successful container lint does not validate mapped fields against the actual database: open both list and detail pages in the test environment.

Sign in with the application's own login and open `/admin/user-center/users`. Verify anonymous and ordinary users cannot read either list or detail; verify existing routes, user rows and schema remain unchanged. The core route import includes guarded account action paths, but writes are disabled without their explicit configuration. Do not import optional self-service/recovery/session/dashboard routes until their modules are ready. No Novora schema installation is necessary for the read-only directory.

## Step 6: opt in incrementally

Use the [Integration Checklist](Integration-Checklist.md) and the module guides before enabling any write, telemetry or self-service feature. Verify each feature in isolation, then in combination with the existing security configuration. Use the [existing YAML host fixture](https://github.com/alkinbg/NovoraUserCenterBundle/tree/main/examples/minimal-host) to reproduce the manual installation, and the [full demo](https://github.com/alkinbg/NovoraUserCenterBundle/tree/main/examples/demo) for concrete handler implementations. Both use synthetic data.

[Back to home](Home.md)

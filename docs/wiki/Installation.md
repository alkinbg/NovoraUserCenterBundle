# Installation

This project has no stable Packagist release. Use a disposable Symfony development application and an explicitly approved checkout of the source.

## Requirements

PHP 8.4 or newer, Symfony 7.4 or 8.1+, Doctrine ORM 3, DBAL 3.10+ or 4.x, DoctrineBundle 2.14+ or 3.x, Twig and the Symfony translator. The CI matrix defines tested targets; declared constraints are not a certification of compatibility.

## Install from a local checkout

```bash
composer config repositories.novora-user-center path /absolute/path/to/NovoraUserCenterBundle
composer require alkinbg/novora-user-center-bundle:@dev
```

If Flex has not registered the bundle, add it to `config/bundles.php`:

```php
Novora\UserCenterBundle\NovoraUserCenterBundle::class => ['all' => true],
```

Copy [the configuration example](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/examples/novora_user_center.yaml) into `config/packages/novora_user_center.yaml`. Configure your existing mapped properties and dedicated administrator role.

```yaml
# config/routes/novora_user_center.yaml
novora_user_center:
    resource: '@NovoraUserCenterBundle/config/routes.php'
    prefix: /admin/user-center
```

Ensure the imported URLs are inside the application's authenticated firewall. Grant the dedicated role only to administrators who are permitted to see the entire directory.

```bash
php bin/console assets:install public
php bin/console lint:container
php bin/console debug:router novora_user_center_index
php bin/console debug:config novora_user_center
```

Choose a dedicated unused prefix and apply it to optional administration routes as well. Check the entire host route collection (`php bin/console debug:router`) and match the URL with `php bin/console router:match /admin/user-center/users --method=GET`. Do not replace an existing host administration route or assume import order is safe. Existing installations can retain their own non-conflicting prefix.

Open `/admin/user-center/users` in the development application. Verify anonymous and ordinary accounts cannot access either route. Do not expose this development snapshot in production.

[Back to home](Home.md)

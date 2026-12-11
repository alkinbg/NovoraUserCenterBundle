# Third-party notices and research provenance

This initial snapshot uses original implementation code. No code, images, fonts or CSS from competing projects were copied into the package. Its Composer dependencies retain their own licenses; inspect the installed dependency tree before distributing a release.

Related projects considered for later integrations and design research:

- Symfony: https://symfony.com/doc/current/bundles/best_practices.html
- EasyAdmin: https://github.com/EasyCorp/EasyAdminBundle
- Nowo UserKit: https://github.com/nowo-tech/UserKitBundle
- Spiriit AuthLog: https://github.com/SpiriitLabs/auth-log-bundle
- SonataUserBundle: https://github.com/sonata-project/SonataUserBundle
- SymfonyCasts ResetPassword: https://github.com/SymfonyCasts/reset-password-bundle

Before adapting any third-party source, identify its precise upstream version/path, verify the license and retain the original copyright/license text. Use established dependencies instead of maintaining forks whenever possible.

## Optional recovery integration

Password recovery integrates the public APIs of SymfonyCasts ResetPasswordBundle (MIT, supported range ^1.25), Symfony Messenger and Symfony Mailer. The demo uses the package's public ORM request and repository traits as installed dependencies. No upstream implementation files are vendored or copied. See the upstream [license](https://github.com/SymfonyCasts/reset-password-bundle/blob/v1.25.0/LICENSE.md) and [repository](https://github.com/SymfonyCasts/reset-password-bundle/tree/v1.25.0).

## Browser test tooling (not runtime dependencies)

The local demo browser suite uses installed development-only [Playwright 1.56.1](https://github.com/microsoft/playwright/tree/v1.56.1) (Apache-2.0) and [axe-core 4.10.3](https://github.com/dequelabs/axe-core/tree/v4.10.3) (MPL-2.0). Their original packages and browser binaries are installed by CI; no implementation source or browser binary is copied into this repository. Their licenses remain with the installed distributions. A host using the Symfony bundle needs neither Node nor these packages.

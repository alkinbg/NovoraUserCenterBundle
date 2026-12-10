# Avatar management

Avatar presentation is optional and independent of the host user schema. No avatar column, table or trait is required. Configure a text column from the existing directory to enable initials in the grid and profile.

```yaml
novora_user_center:
    avatar:
        name_column: name
```

The value is the **configured column key**, not necessarily the entity property. Initials use the first and last words of its displayed value. Names are escaped in Twig. A missing name produces a neutral question mark.

## Local uploads

Install PHP's GD extension with JPEG and PNG support, then configure a private directory and host identity resolver. The default package does not require GD when local uploads are disabled.

```yaml
framework:
    rate_limiter:
        novora_avatar_change:
            policy: sliding_window
            limit: 10
            interval: '10 minutes'

novora_user_center:
    avatar:
        name_column: name
        storage_directory: '%kernel.project_dir%/var/avatars'
        source: customer-portal
        identity_resolver: App\Security\AvatarIdentityResolver
        rate_limiter: limiter.novora_avatar_change
```

Implement `AvatarIdentityResolverInterface::resolve(UserInterface): ?string`. Return the exact stable directory ID of an eligible authenticated account, or null to deny access. IDs must be unique within the configured source and never reused. If several applications share storage, use distinct source namespaces. For multi-tenant applications, both the directory adapter and resolver must enforce the same scope.

Import the self-service routes only when local storage is configured:

```yaml
novora_avatar:
    resource: '@NovoraUserCenterBundle/config/avatar_routes.php'
```

Link to route `novora_user_center_avatar_manage` within the host's authenticated stateful firewall. Upload and removal require full authentication, a per-account CSRF token, rate limiting, and no active impersonation. The account ID comes from the authenticated user, never an editable request field. Administrative image access uses the existing directory permission and a scoped directory lookup. No administrative upload or delete-for-another-user route is provided.

Only JPEG and PNG are accepted, up to 2 MiB and 2048 pixels per dimension. Type and dimensions are checked from the actual bytes, then GD decodes and center-crops the image to a new 256 × 256 PNG. Original filenames, original bytes and metadata are not retained. EXIF orientation is not applied. The output is stored under a deterministic SHA-256 source/identity filename, with a temporary file and atomic replacement on supported local filesystems. PNG responses are private, non-cacheable and served with fixed content type and nosniff. Invalid files do not replace an existing avatar.

The host must keep the storage directory **outside every public document root**, writable only by trusted application processes, and persistent across releases. Use a dedicated/shared persistent filesystem for multiple workers or nodes, or a custom provider backed by your own storage. Configure PHP and reverse-proxy body-size limits, keep GD and its image libraries patched, and use durable shared limiter storage in distributed deployments. The host owns deletion/retention and backups: call LocalAvatarStore::remove() with the stable ID after an authorized account deletion. No automatic orphan cleanup or antivirus scanning is supplied.

## Providers and Gravatar

The order is local uploaded avatar, optional custom provider, optional Gravatar, then initials. A custom provider implements `AvatarProviderInterface::url(UserRecord): ?string` and is a trusted host service. Return null if no image is available. Use a validated HTTPS URL or a single-slash local path; the bundle rejects other schemes, credentials, protocol-relative URLs, control characters and backslashes. Prefer batch-prefetched or cached provider data: the method may run for each visible record. The bundle never downloads remote images itself.

```yaml
novora_user_center:
    avatar:
        name_column: name
        provider: App\Avatar\CorporateAvatarProvider
        # Explicit opt-in; use only if permitted by your privacy policy.
        # gravatar_email_column: email
```

Gravatar uses the explicitly mapped email column and the official [SHA-256 identifier format](https://docs.gravatar.com/rest/hash/). It requests a transparent default image, allowing the locally rendered initials to remain visible when no registered photo exists. A browser request to the external provider discloses a pseudonymous email hash and browser network information; hashes are not anonymous. Gravatar is disabled by default, no email addresses are sent in plaintext, and image tags suppress the referring URL. Review user consent, privacy policy and CSP img-src rules before enabling it. For remote images, network failures or provider errors may still show a broken image; no JavaScript or server-side remote fetch is required. LDAP, Microsoft and other directories are host integrations through the provider contract, not bundled connectors.

## Design

Override `avatar/image.html.twig`, `avatar/manage.html.twig` and the directory templates using Symfony's normal bundle override mechanism. CSS variables `--uc-avatar-size` and `--uc-avatar-radius` control size and shape. A column's custom cell template remains responsible for its text content; remove its old avatar markup if enabling the new built-in avatar display.

The [local demo](https://github.com/alkinbg/NovoraUserCenterBundle/tree/main/examples/demo) enables only private local uploads with synthetic accounts. Gravatar's URL generation is tested without sending real data to the external service.

[Back to home](Home.md)

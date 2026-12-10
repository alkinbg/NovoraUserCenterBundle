# Complete password recovery

The recovery module is independently opt-in. It supplies public request, confirmation and reset forms, asynchronous account lookup and email delivery, and the shared PasswordPolicy. Token generation, validation and storage use [SymfonyCasts ResetPasswordBundle](https://github.com/SymfonyCasts/reset-password-bundle), not a Novora-specific cryptographic scheme. Your application still owns its existing user model, verified recovery addresses, credential persistence and authentication.

## Dependencies and configuration

```bash
composer require symfonycasts/reset-password-bundle:^1.25 symfony/mailer symfony/messenger
# Choose a durable transport; for example:
composer require symfony/doctrine-messenger
```

Register SymfonyCastsResetPasswordBundle if Flex did not register it. Implement its request entity and repository following the upstream documentation. Its token storage must participate in the same transaction as the host password write; do not put it on the separate Novora activity connection. Review and apply a host-owned migration for the reset-request schema.

```yaml
symfonycasts_reset_password:
    request_password_repository: App\Repository\ResetPasswordRequestRepository
    lifetime: 3600
    throttle_limit: 300
    enable_garbage_collection: true

framework:
    router:
        default_uri: 'https://accounts.example.com'
    mailer:
        dsn: '%env(MAILER_DSN)%'
        message_bus: false
    messenger:
        transports:
            novora_recovery:
                dsn: '%env(MESSENGER_TRANSPORT_DSN)%'
                retry_strategy:
                    max_retries: 0
    rate_limiter:
        novora_recovery_request:
            policy: sliding_window
            limit: 6
            interval: '10 minutes'
        novora_recovery_complete:
            policy: sliding_window
            limit: 20
            interval: '10 minutes'

novora_user_center:
    recovery:
        handler: App\Security\RecoveryAccountHandler
        public_origin: 'https://accounts.example.com'
        sender: security@example.com
        login_route: app_login
        locale: en
        request_transport: messenger.transport.novora_recovery
        request_limiter: limiter.novora_recovery_request
        completion_limiter: limiter.novora_recovery_complete
        # mailer: mailer
```

Configure Symfony Forms, Validator, CSRF, session, translation and a **public, security-enabled stateful firewall** for these routes. The optional module is disabled unless a host handler is configured. Import routes separately and link to `novora_user_center_recovery_request` from your sign-in page:

```yaml
novora_recovery:
    resource: '@NovoraUserCenterBundle/config/recovery_routes.php'
```

Run `php bin/console messenger:setup-transports` when appropriate for your transport, and supervise `php bin/console messenger:consume novora_recovery`. Use a real durable async transport, never sync:// or in-memory:// in production. The bundle explicitly submits an envelope to the configured transport; it does not require message routing for this DTO. Configure its worker to handle RecoveryRequest. Use Symfony's default bus or an appropriately configured worker bus. Do not place an outer Messenger Doctrine transaction around this handler: the handler owns its transaction and sends only after commit.

## Host account handler and atomicity

Implement RecoveryAccountHandlerInterface:

- findRecipient resolves an eligible account and its **stored verified recovery email**, never a destination supplied by the request. Return null for unknown, ambiguous, disabled, protected, externally managed or otherwise ineligible accounts. Use your canonical identifier normalization and source/tenant policy.
- canRecover refreshes account state and checks eligibility again, including at token redemption.
- transactional serializes recovery and other writes that affect account identity, credential state or eligibility. Use the same database/transaction for SymfonyCasts request persistence and password mutation. Commit before returning; roll both back together on failure. A simple unchecked transaction is insufficient if competing token issuances/redemptions can read stale state. Use suitable row locks or a shared serialization point.
- savePassword uses the configured Symfony password hasher and writes the new hash inside the current transaction. Never commit independently or log credentials.

The service validates and consumes the token again inside that boundary, reapplies the shared password policy to fresh state and persists the new password. SymfonyCasts removeResetRequest invalidates all outstanding requests for that user when its repository implements the documented contract. Reject stale tokens after any other password change, recovery-address change, deletion or eligibility change; integrate repository invalidation into those host writes, or bind tokens to a credential/address version. Never reuse account identifiers. The demo uses a SQLite guard row and an upstream HMAC user-identifier input bound to current credential/address state; it also removes requests on lifecycle changes. This is a concrete example, not a universal concurrency strategy.

Invalidate or rotate existing sessions, remember-me cookies and API credentials according to the host's security model. The module invalidates the anonymous recovery session and redirects to a configured local login route; it does not authenticate the user or guarantee revocation of other credentials. Use the host's session-refresh mechanisms.

## Abuse and privacy boundaries

All syntactically valid, admitted request submissions redirect to the same generic check-email page. The public controller does not look up an account, generate a token or send an email; it enqueues the submitted identifier. Known and unknown identifiers share rate-limit admission rules, independent of account existence. The worker applies SymfonyCasts account-level throttling. This avoids performing existence-dependent email work on the HTTP response path; it is not a formal constant-time guarantee. Rate limit and monitor at the reverse proxy too. Configure trusted proxies correctly and shared durable limiter storage/locking for multiple workers. The request limiter uses separate hashed IP and normalized submitted-identifier keys; the completion limiter uses separate hashed IP and token keys.

The mail URL uses the explicitly configured HTTPS origin, never an incoming Host header. Set the router's default_uri/base path appropriately. The verify GET stores the token only in the server-side session and redirects to a clean URL, without consuming it. The reset form requires CSRF and only POST may consume the token. Invalid, expired and used tokens have the same generic error. Authenticated/impersonated visitors and stateless firewalls are rejected. The route responses are private, non-cacheable and no-referrer. Do not use third-party scripts or assets on recovery pages.

Protect the transport, failed-message store, limiter cache, reset table, mail provider and session store. The queue contains a submitted identifier (personal data), not the token or password. Use a trusted internal broker with access controls; configure retention and avoid dumping envelopes. The email contains a bearer reset link. Redact token parameters and password/request bodies in access logs, APM and error reports; disable production profiling. Configure no-store/no-referrer headers for error responses as well. The configured mailer should send synchronously within the already asynchronous worker; if the host queues email delivery separately, treat that queue as secret-bearing.

If queue submission fails, the public response stays generic and a sanitized error is logged. After committed token issuance, mail failures are logged without raw exception messages; the token may remain valid until expiry and its throttle still applies. No guaranteed mail delivery, automatic token-bearing retry or password-changed notification is supplied. Configure monitoring and cleanup (including the upstream expired-request command or equivalent retention). At-least-once transport retries may duplicate observed request events; choose an appropriate retry/idempotency policy. Use HTTPS and a strong application secret, with a plan for token invalidation on rotation.

## History and theming

If activity is enabled, the worker records eligible known-account requests (including account-throttled requests), successfully committed token issuance and completed password resets. Counters are retention-limited observations. An issued token is not proof of email delivery. No raw tokens, passwords or hashes enter the activity database. Existing host recovery flows can still use PasswordActivityRecorder independently; do not double-report built-in events.

Override `recovery/request.html.twig`, `recovery/check.html.twig`, `recovery/invalid.html.twig`, `recovery/complete.html.twig`, `recovery/email.txt.twig` and `recovery/email.html.twig` using standard Symfony bundle overrides. The forms use the configured layout, so that layout must support unauthenticated visitors. Email translations use the configured locale; English and Bulgarian are supplied.

The [demo](https://github.com/alkinbg/NovoraUserCenterBundle/tree/main/examples/demo) uses a real Doctrine Messenger queue, SymfonyCasts repository and a private synthetic MailerInterface mailbox instead of SMTP. It exercises the complete flow without sending real email. Test your own identity policies, transaction semantics, concurrent requests, real mail transport and deployment configuration before production.

## References

- [SymfonyCasts token and repository configuration](https://github.com/SymfonyCasts/reset-password-bundle/tree/v1.25.0)
- [OWASP Forgot Password Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Forgot_Password_Cheat_Sheet.html)

[Back to home](Home.md)

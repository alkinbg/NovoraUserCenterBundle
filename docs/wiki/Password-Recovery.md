# Complete password recovery

The recovery module is independently opt-in and requires ext-sodium for the encrypted delivery outbox. It supplies public request, confirmation and reset forms, asynchronous account lookup and email delivery, and the shared PasswordPolicy. Token generation, validation and storage use [SymfonyCasts ResetPasswordBundle](https://github.com/SymfonyCasts/reset-password-bundle), not a Novora-specific cryptographic scheme. Your application still owns its existing user model, verified recovery addresses, credential persistence and authentication.

## Dependencies and configuration

```bash
composer require symfonycasts/reset-password-bundle:^1.25 symfony/mailer symfony/messenger
# Choose a durable transport; for example:
composer require symfony/doctrine-messenger
```

Register SymfonyCastsResetPasswordBundle if Flex did not register it. Implement its request entity and repository following the upstream documentation. Implement Novora's RecoveryTokenRepositoryInterface on the actual SymfonyCasts repository; its connection() must return the DBAL connection used by its real reads and writes (for ORM repositories, getEntityManager()->getConnection()). The account handler and outbox must use that exact connection object, not just another connection to the same database. Do not put either on the separate Novora activity connection. Review and apply a host-owned migration for the reset-request schema.

```yaml
symfonycasts_reset_password:
    request_password_repository: App\Repository\ResetPasswordRequestRepository
    lifetime: 3600
    throttle_limit: 300
    enable_garbage_collection: true

framework:
    router:
        default_uri: 'https://accounts.example.com'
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
        outbox_connection: doctrine.dbal.default_connection
        outbox_source: accounts
        outbox_key: '%env(NOVORA_RECOVERY_OUTBOX_KEY)%'
        request_limiter: limiter.novora_recovery_request
        completion_limiter: limiter.novora_recovery_complete
        token_repository: App\Repository\ResetPasswordRequestRepository
        token_lifetime: 3600
        token_throttle: 300
        delivery_transport: app.novora_recovery_transport
```

Register a dedicated synchronous mail transport service (not MailerInterface):

```yaml
# config/services.yaml
services:
    app.novora_recovery_transport:
        class: Symfony\Component\Mailer\Transport\TransportInterface
        factory: ['Symfony\Component\Mailer\Transport', 'fromDsn']
        arguments: ['%env(NOVORA_RECOVERY_MAILER_DSN)%']
```

Set its DSN to a real SMTP or synchronous provider transport. Do not configure null, spool or queue-only transports, including null transports hidden in failover/round-robin groups. A direct Symfony NullTransport is rejected by the recovery mailer. Custom or composite transport implementations must honor the synchronous acceptance contract; a returned SentMessage is not independently verifiable proof of remote delivery. The recovery mailer requires TransportInterface and rejects a null send result (including a rejected message event); the application's ordinary Messenger-backed mailer remains unchanged.

Configure Symfony Forms, Validator, CSRF, session, translation and a **public, security-enabled stateful firewall** for these routes. The optional module is disabled unless a host handler is configured. Import routes separately and link to `novora_user_center_recovery_request` from your sign-in page:

```yaml
novora_recovery:
    resource: '@NovoraUserCenterBundle/config/recovery_routes.php'
```

Run `php bin/console messenger:setup-transports` when appropriate for your transport, and supervise `php bin/console messenger:consume novora_recovery`. Use a real durable async transport, never sync:// or in-memory:// in production. The bundle explicitly submits an envelope to the configured transport; it does not require message routing for this DTO. Configure its worker to handle RecoveryRequest. Use Symfony's default bus or an appropriately configured worker bus. Do not place an outer Messenger Doctrine transaction around this handler: the handler owns its transaction. The issuance worker never sends email; it commits the token, encrypted outbox entry and opaque request receipt together.

## Host account handler and atomicity

Implement RecoveryAccountHandlerInterface:

- findRecipient resolves an eligible account and its **stored verified recovery email**, never a destination supplied by the request. Return null for unknown, ambiguous, disabled, protected, externally managed or otherwise ineligible accounts. Use your canonical identifier normalization and source/tenant policy.
- canRecover refreshes account state and checks eligibility again, including at token redemption.
- verifiedRecoveryAddress returns the current verified recovery address of the exact resolved account (or null). The delivery worker revalidates the token, eligibility and this address immediately before attempting email delivery.
- connection returns the actual DBAL connection used by this account handler.
- transactional serializes recovery and other writes that affect account identity, credential state or eligibility. Use the same database/transaction for SymfonyCasts request persistence and password mutation. Use the exact same DBAL connection service for the outbox. Commit before returning; roll token, outbox and credential writes back together on failure. A simple unchecked transaction is insufficient if competing token issuances/redemptions can read stale state. Use suitable row locks or a shared serialization point.
- savePassword uses the configured Symfony password hasher and writes the new hash inside the current transaction. Never commit independently or log credentials.

RecoveryPersistence owns issuance, outbox persistence and redemption. It checks connection object identity across the account handler, the explicitly selected token repository and the outbox before writes, rejects ambient transactions, verifies the transaction nesting level around the write and requires commit before returning. SymfonyCastsRecoveryTokenStore constructs its helper with that exact repository rather than accepting a separately wired global helper. Its lifetime and throttle settings are explicit; align them with any existing SymfonyCasts flow sharing the repository. Upstream helper construction is isolated in one adapter and covered by compatibility tests; run upstream expired-request cleanup separately. Custom repositories still have to honor the connection contract and must not commit independently or use hidden secondary storage.

When enabled, the Symfony compromised-password check runs once before the write transaction, after token and local policy validation. A breach rejection leaves the link usable for another attempt. The persistence adapter revalidates the token and local policy against fresh account state inside the transaction before consuming the token and saving the password. Host-provided password constraints must avoid network I/O because they run under the account lock. SymfonyCasts removeResetRequest invalidates all outstanding requests for that user when its repository implements the documented contract. Reject stale tokens after any other password change, recovery-address change, deletion or eligibility change; integrate repository invalidation into those host writes, or bind tokens to a credential/address version. Never reuse account identifiers. The demo uses a SQLite guard row and an upstream HMAC user-identifier input bound to current credential/address state; it also removes requests on lifecycle changes. This is a concrete example, not a universal concurrency strategy.

Invalidate or rotate existing sessions, remember-me cookies and API credentials according to the host's security model. The module invalidates the anonymous recovery session and redirects to a configured local login route; it does not authenticate the user or guarantee revocation of other credentials. Use the host's session-refresh mechanisms.

## Durable delivery and retries

Provision a separate random 32-byte base64 key in your secret manager (for example generate it using `php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'` in a trusted terminal). Do not put the value in Git, logs, command arguments or shared screenshots. Keep the same key and fixed origin/route configuration across issuance and delivery workers. Rotate only after draining or discarding pending ciphertext and invalidating affected tokens as appropriate; use a different key and source for each identity domain.

Review a host migration generated from RecoveryOutboxSchema::table(), or install the missing table in a disposable host:

```bash
php bin/console novora:recovery:outbox install
php bin/console novora:recovery:outbox deliver --limit=20
php bin/console novora:recovery:outbox purge
```

Schedule a separate outbox purge for retention. After processing mail, each delivery run clears at most 250 expired or exhausted payloads and removes at most 250 expired receipts. An unexpired receipt remains available for replay detection even after the ciphertext is cleared.

Run the issuance Messenger consumer and schedule the delivery command regularly (e.g. every minute under a supervised scheduler). The delivery command is a bounded polling worker, not a new token issuer. It uses a conditional DBAL lease to claim one row at a time outside any account transaction. It retains the same authenticated-encrypted payload across failures; after successful delivery, invalidation, expiry or exhausted attempts the ciphertext is cleared. Short-lived opaque receipts (including unknown/throttled outcomes) prevent replay of a previously processed issuance message; requests aged one hour or more are discarded both before entering the host transaction and after acquiring the host lock. An old pre-outbox development queue must be drained before upgrading because RecoveryRequest now carries a generated request ID and timestamp.

An empty poll stops immediately. If competing workers win three consecutive lease races, the worker retries up to two more rounds with short randomized delays (1–5 ms, then 2–10 ms). After nine lost races it logs a warning when a logger is available and ends the delivery loop. Losing a race consumes neither a delivery attempt nor a slot in the delivery limit. Remaining due entries are eligible for another worker or the next scheduled run.

Delivery attempts are bounded to six, with exponential backoff; the next attempt is never scheduled beyond token expiry. Mailer and unexpected delivery failures are logged without raw exception messages or request data. The command returns a failure exit status when an attempt fails; monitor this and the scheduler. Configure the mail transport timeout and worker termination well below the five-minute lease. A crash or uncertain SMTP acknowledgement can cause duplicate emails containing the same link, not exactly-once mail. No new token is created by a delivery retry. A concurrent change can occur after the last validation and before SMTP accepts the message; the host must invalidate the token when credentials/address/eligibility change, so such a link cannot grant access. No guarantee of eventual mail delivery is possible when the mail server remains unavailable or the token expires.

The outbox table contains encrypted bearer material until completion/expiry. Restrict database and key access, disable production profiling, apply backup retention, and schedule cleanup even during outages. Opaque receipts contain no identifiers or bearer credentials. No raw bearer link enters the request queue, activity store or risk store. The dedicated recovery TransportInterface bypasses Messenger; no application-wide message_bus change is required. A non-null transport result indicates transport acceptance, not delivery to the recipient's inbox.

## Abuse and privacy boundaries

All syntactically valid, admitted request submissions redirect to the same generic check-email page. The public controller does not look up an account, generate a token or send an email; it enqueues the submitted identifier. Known and unknown identifiers share rate-limit admission rules, independent of account existence. The worker applies SymfonyCasts account-level throttling. This avoids performing existence-dependent email work on the HTTP response path; it is not a formal constant-time guarantee. Rate limit and monitor at the reverse proxy too. Configure trusted proxies correctly and shared durable limiter storage/locking for multiple workers. The request limiter uses separate hashed IP and normalized submitted-identifier keys; the completion limiter uses separate hashed IP and token keys.

The mail URL uses the explicitly configured HTTPS origin, never an incoming Host header. Set the router's default_uri/base path appropriately. The verify GET stores the token only in the server-side session and redirects to a clean URL, without consuming it. The reset form requires CSRF and only POST may consume the token. Invalid, expired and used tokens have the same generic error. Authenticated/impersonated visitors and stateless firewalls are rejected. The route responses are private, non-cacheable and no-referrer. Do not use third-party scripts or assets on recovery pages.

Protect the transport, failed-message store, limiter cache, reset table, mail provider and session store. The queue contains a submitted identifier (personal data), not the token or password. Use a trusted internal broker with access controls; configure retention and avoid dumping envelopes. The email contains a bearer reset link. Redact token parameters and password/request bodies in access logs, APM and error reports; disable production profiling. The bundle applies no-store/no-referrer headers to matched recovery routes, including error responses. Configure equivalent protection for failures before routing and at your proxy. Recovery delivery uses its explicit synchronous transport; do not replace it with an asynchronous or no-op transport.

If queue submission fails, the public response stays generic and a sanitized error is logged. Token issuance and the delivery outbox share the same transaction. Configure monitoring and cleanup, including the upstream expired-request command or equivalent retention. No password-changed notification is supplied. Use HTTPS and a strong application secret, with a plan for token invalidation on rotation.

## History and theming

If activity is enabled, the worker records eligible known-account requests (including account-throttled requests), successfully committed token issuance and completed password resets. Counters are retention-limited observations. An issued token is not proof of email delivery. No raw tokens, passwords or hashes enter the activity database. Existing host recovery flows can still use PasswordActivityRecorder independently; do not double-report built-in events.

Override `recovery/request.html.twig`, `recovery/check.html.twig`, `recovery/invalid.html.twig`, `recovery/complete.html.twig`, `recovery/email.txt.twig` and `recovery/email.html.twig` using standard Symfony bundle overrides. The forms use the configured layout, so that layout must support unauthenticated visitors. Email translations use the configured locale; English and Bulgarian are supplied.

The [demo](https://github.com/alkinbg/NovoraUserCenterBundle/tree/main/examples/demo) uses a real Doctrine Messenger queue, SymfonyCasts repository and a private synthetic TransportInterface mailbox instead of SMTP. Both installed demos inject failures after real token insertion and after outbox insertion, checking that neither row survives the rollback. It exercises the complete flow, including a simulated transient failure followed by retry of the same committed link in a separate process, without sending external email. A separate Quality job exercises Symfony's actual SMTP transport against a disposable loopback SMTP server that rejects the first DATA with a temporary 451 response and accepts the second. This does not certify the host's production mail provider. Test your own identity policies, transaction semantics, concurrent requests, real mail transport and deployment configuration before production.

## References

- [SymfonyCasts token and repository configuration](https://github.com/SymfonyCasts/reset-password-bundle/tree/v1.25.0)
- [OWASP Forgot Password Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Forgot_Password_Cheat_Sheet.html)

[Back to home](Home.md)

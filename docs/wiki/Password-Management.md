# Password management

The password policy is reusable independently of the self-service route. The host application owns its user model, password hasher selection, persistence, registration and recovery policies. No additional password field or credential table is required. The bundle does not replace Symfony Security.

## Policy

```yaml
novora_user_center:
    password:
        min_length: 15
        max_length: 128
        min_strength: 3
        check_compromised: false
        # additional_constraints: App\Security\AdditionalPasswordConstraints
```

Length is measured in Unicode codepoints, with a hard maximum of 4096 bytes. No mandatory character-class rules or periodic expiration are enabled. The native Symfony PasswordStrength constraint estimates password strength. Add host-specific Symfony constraints using the optional PasswordConstraintProviderInterface. Constraints must target a password string, use the default validation group, and never interpolate plaintext into messages, logs or metadata.

Inject PasswordPolicy into a registration or recovery form type and apply `$policy->constraints($user)` to its new-password field. The policy returns a Symfony Sequentially constraint, so basic length checks run before more expensive checks. The host must apply the same policy to every relevant password write; existing application routes are not intercepted automatically.

The optional Symfony NotCompromisedPassword constraint uses an external breach service and transmits a partial hash prefix, not the plaintext password. It is disabled by default. Review the external data policy, install Symfony's HTTP client and explicitly enable `framework.validation.not_compromised_password: true`, and test the integration before enabling it. Network errors must not be interpreted as a successful validation. The host must not disable the Symfony validator while relying on this policy. The bundle does not test the live external service.

## Self-service change

The endpoint is disabled until a host handler, rate limiter and trusted login route are configured. Enable Symfony Forms, Validator, CSRF and RateLimiter:

```yaml
framework:
    rate_limiter:
        novora_password_change:
            policy: sliding_window
            limit: 6
            interval: '10 minutes'

novora_user_center:
    password:
        change_handler: App\Security\PasswordChangeHandler
        rate_limiter: limiter.novora_password_change
        login_route: app_login
```

Import the separate route under the application's authenticated stateful firewall, not necessarily under its admin prefix:

```yaml
novora_password:
    resource: '@NovoraUserCenterBundle/config/password_routes.php'
```

Link to route `novora_user_center_change_password`. Full authentication, a stateful firewall and no active impersonation are required. The bundle checks a per-account CSRF token, rate limits all POST submissions, validates current/new/confirmation input, rejects extra fields and delegates the write only after successful validation. Configure shared, durable limiter storage and locking for multiple workers/nodes, plus ordinary host request-size limits.

Implement PasswordChangeHandlerInterface. Return a stable source-scoped account key for throttling. Verify the current password against fresh persisted state using Symfony's UserPasswordHasherInterface, enforce account eligibility again at write time, and commit using a transaction/lock or an atomic compare-and-swap operation. Do not bind arbitrary fields, log credentials or use an unprotected update. Return true only after a committed change. False means rejection or a concurrent change.

The current session is invalidated on success and the user is redirected to the configured local login route. The route must resolve to a local path before the password can be changed. The host must separately handle remember-me cookies, API credentials, other sessions, reset-token invalidation and any custom user-refresh behavior. Do not claim that the current-session invalidation alone revokes every credential. Use HTTPS, turn off production profiling, and redact password request bodies and parameters in monitoring systems.

The [demo handler](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/examples/demo/src/Account/DemoPasswordChangeHandler.php) uses SQLite and Symfony's configured hasher; it is not a universal write adapter.

## Forgotten password and administrative changes

The optional [complete password recovery module](Password-Recovery.md) provides public request and reset forms, asynchronous issuance and email delivery through SymfonyCasts ResetPasswordBundle, Messenger and Mailer. It uses this PasswordPolicy and records its own events automatically. The host still owns token persistence, verified recovery addresses, credential writes and session revocation. Administrative reset forms are not provided.

If your application already has a recovery implementation, leave the optional complete workflow disabled and reuse the policy and recording hooks below. Do not emit duplicate events for the built-in workflow.

For a known account, inject PasswordActivityRecorder and report operations at their actual lifecycle boundaries:

```php
use Novora\UserCenterBundle\Password\PasswordOperation;

// After accepting a request for a known account:
$recorder->record($user, PasswordOperation::ResetRequested);

// After a reset token has actually been issued and persisted:
$recorder->record($user, PasswordOperation::ResetIssued);

// Only after the new password has been committed and the token consumed:
$recorder->record($user, PasswordOperation::ResetCompleted);

// For an existing authorized administrative password change:
$recorder->record($user, PasswordOperation::AdminChanged, $administrator);
```

These calls do not issue tokens, send email, validate reset permissions or perform password writes. Do not report unknown-account requests or record secrets. The host is responsible for emitting each event once, including after any asynchronous delivery/transaction boundaries. An issued token is not proof of email delivery or a completed reset. The built-in own-password route reports Changed after the host handler returns success.

When activity is disabled, the recorder is a no-op. When activity is enabled, the existing dedicated DBAL store retains only operation type, time, mapped subject and optional actor. No password, hash, email or reset token is accepted by the recording API. The profile shows last observed committed change and reset counts **within the configured retention window**; a missing timestamp or zero count is not evidence that no earlier change occurred. Records are best effort and may be absent during storage failure. Existing historic data cannot be reconstructed automatically.

[Back to home](Home.md)

# User lifecycle and roles

Novora provides optional account creation, role assignment, activation, deactivation and deletion. It never writes arbitrary properties or assumes that the host's user entity has setters, a roles column, a boolean status, or a particular primary key. The host owns the form, policy and persistence, with separate form and command-handler contracts.

## Enable only the operations you need

```yaml
novora_user_center:
    lifecycle:
        handler: App\Security\UserLifecycleHandler
        form: App\Form\UserLifecycleForm
        operations: [create, roles, enable, disable]
        # Include delete only after reviewing retention, referential integrity
        # and irreversible effects.
```

All operations are disabled by default, including deletion. The existing administrative routes include `novora_user_center_lifecycle`. The host must configure Symfony Forms, Validator, CSRF, translation and a stateful authenticated firewall.

Each action requires the directory access role, full authentication, no impersonation, its dedicated role, and the host's target-level approval:

| Operation | Additional permission |
| --- | --- |
| create | ROLE_USER_CENTER_CREATOR |
| roles | ROLE_USER_CENTER_ROLE_MANAGER |
| enable, disable | ROLE_USER_CENTER_STATUS_MANAGER |
| delete | ROLE_USER_CENTER_DELETER |

A GET request renders an operation form without writing anything. A POST requires a per-operation, per-target CSRF token as well as a named valid Symfony form. Extra request fields and uploaded files are rejected. Deletion requires an additional explicit confirmation. The directory uses the existing scoped adapter to find a target. The form shows only allowlisted directory fields.

## Implement the host handler

Implement `UserLifecycleHandlerInterface` for the business operation and `UserLifecycleFormInterface` for the HTTP adapter:

- `canPerform(actor, action)`: apply object-level authorization, tenant scope, account eligibility, actor permissions, and protected-account rules. Creation has a null target; other actions carry the projected directory record. Do not rely on the projection for fresh write decisions.
- `UserLifecycleFormInterface::createForm(action)`: return a named `lifecycle` POST Symfony form with CSRF enabled and `allow_extra_fields: false`. Use explicit fields and DTOs, not arbitrary entity binding. The method must have no write side effects.
- `UserLifecycleFormInterface::toCommand(action, form)`: map only submitted and validated fields into an immutable host command implementing `LifecycleCommandInterface`. The command's operation and stable target ID must match the already authorized action. Use `LifecycleTargetCommand` for enable/disable/delete; use typed host commands for account creation and role assignment. Never pass a FormInterface, Request, entity or raw browser payload to the command handler.
- `UserLifecycleHandlerInterface::execute(actor, command)`: validate the command data independently of HTTP, resolve fresh actor/target state and recheck permissions inside the write transaction, including all invariants below. Return the committed stable directory ID (the former ID for deletion). Throw `LifecycleConflictException` only if no operation has committed; the bundle renders a generic HTTP 409. Authorization denial should throw AccessDeniedException.

The command handler may be called without a form, so it must enforce validation, authorization and invariants itself. The HTTP adapter does not replace these checks. Existing pre-release integrations must split their old handler into a form adapter and command handler and add `lifecycle.form` to configuration.

Use the shared PasswordPolicy for any initial password and the application's configured Symfony password hasher. Never log or render plaintext credentials. Registration, invitation email and account provisioning rules are host-owned. If the application requires external identity provisioning, the handler must implement it and define its own consistency/retry semantics.

## Roles and protected accounts

The host must explicitly restrict delegatable roles, including the transitive privileges of its role hierarchy. Never expose all configured roles automatically, and never trust role names submitted by the browser. Restrict changes to protected service/administrator accounts and prevent unsafe self-modification. Protect the **last usable administrator** for each authorization scope, including against concurrent demotions, deactivations and deletions. A count performed before a write without appropriate locking is insufficient.

The bundle cannot infer these invariants from an arbitrary model or identity provider. Implement them in the host transaction with a shared serialization point or suitable database locking, and require every writer that can affect the invariant to participate. The demo deliberately takes the more restrictive approach: it never allows changing any privileged account through the lifecycle handler. Its only delegatable role is ROLE_DEMO_REPORTS, and it serializes lifecycle writes using a SQLite guard row. It does not implement a general-purpose admin-role delegation algorithm. The installed demo tests call the command handler directly, including stale actor rights, a promoted target after preflight, a protected administrator, an invalid role, malformed registration data and a weak password.

## Status, sessions and deletion

A disabled account is only truly disabled if authentication and existing session access enforce that state. Install an appropriate Symfony user checker and validate account state/roles on session refresh or other authenticated requests. Handle remember-me, API credentials, other firewalls and distributed sessions according to the host's security model. The demo uses a user checker and EquatableInterface for session refresh; the bundle does not replace the host's authentication or revocation mechanism.

Deletion is independent of deactivation. Prefer disabling accounts when retention or relationships require it. Validate references, retention obligations, scope and concurrent changes in the host. A host may implement soft deletion instead of a physical delete. Never reuse stable IDs. Avatar and activity data are stored separately and are not automatically removed by a lifecycle handler. Coordinate LocalAvatarStore::remove() and ActivityStore::forget() with your host retention/deletion policy; these may involve different storage systems. The demo retains separate data and deletes only disabled ordinary accounts. It uses a monotonic account sequence.

## Activity and design

If the activity module is enabled, committed lifecycle operations are observed as account_created, roles_changed, account_enabled, account_disabled and account_deleted, with the mapped actor and stable target ID. These are best-effort events, not atomic compliance audit logs. No password, role list or form payload is stored. Deleted subjects may no longer be reachable in the directory UI; their retained events require the host's own retention/inspection process.

Override the action link, form or directory blocks via Symfony Twig bundle overrides. All default styles are scoped and the interface is translated into English and Bulgarian.

See the [local demo](https://github.com/alkinbg/NovoraUserCenterBundle/tree/main/examples/demo) for a concrete SQLite integration. Its sequence, role policy and session equality implementation are examples, not mandatory additions to another application's user model.

[Back to home](Home.md)

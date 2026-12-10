# Security and privacy

This is an experimental, unreleased package. Read the [security policy](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/SECURITY.md) before installation.

The directory is read-only by default. Optional account actions require separate permissions, host-provided object policies, CSRF and a trusted firewall configuration. See [Account Actions](Account-Actions.md). It requires a fully authenticated user, the configured dedicated role and no active impersonation. It returns private, non-cacheable responses. Only explicitly configured columns are displayed.

The host owns firewall placement, role assignment, the user provider, and authorization scope. Do not configure sensitive fields, even if a field name passes the bundle's defensive checks. Do not expose an unscoped directory in a multi-tenant application.

Do not post credentials, session tokens, reset tokens, password hashes, IP addresses associated with real users, or private logs in public issues. Report vulnerabilities through an available private maintainer channel.

The opt-in activity module uses a dedicated viewing role, explicit firewall and identity scope, bounded reads, and configurable retention. It records best-effort observational events rather than a compliance-grade audit trail. See [Activity and Presence](Activity-and-Presence.md). The optional password-change route requires full authentication, a stateful firewall, no impersonation, per-account throttling and CSRF. The host owns atomic verification and persistence. See [Password Management](Password-Management.md). Optional complete recovery uses SymfonyCasts reset tokens, a fixed HTTPS origin, async request processing and host-owned atomic consumption and credential writes. See [Password Recovery](Password-Recovery.md). Risk detection remains planned.

[Back to home](Home.md)

## Lifecycle writes

Creation, role assignment, enable/disable and deletion are independently opt-in. The bundle requires a dedicated permission, full authentication, a stateful firewall, no impersonation, an object-level host policy, per-operation/target CSRF and a named validated form. Deletion also requires explicit confirmation. The host must enforce permission and tenant scope again inside a serialized write transaction, restrict delegated roles and protect the last usable administrator. No generic role/property writes or universal session revocation are provided. See [User Lifecycle and Roles](User-Lifecycle.md).

## Managed sessions

The optional registry is an enforcement mechanism for a selected stateful interactive firewall, not merely activity telemetry. It rejects revoked, expired and missing registered sessions before the firewall can process their requests, verifies authenticated ownership before controllers, and guards native impersonation transitions. It fails closed when verification is unavailable. Session references are distinct from PHP session IDs and cannot authenticate a client. Do not share the selected security context with an unguarded firewall, use automatic remember-me authentication, or assume API tokens are covered. Review the [deployment contract](Session-Management.md), including forced sign-in on activation, shared consistent storage and session locking, custom request listeners, trusted host policies and independent integration tests.

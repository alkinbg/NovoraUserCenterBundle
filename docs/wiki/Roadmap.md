# Roadmap

Each milestone must be independently useful, small enough to maintain, and verified before release.

| Stage | Scope |
| --- | --- |
| 0.1 | Read-only directory, configurable fields and design |
| 0.2 | Host-owned account operations, safe impersonation |
| 0.3 | Security activity and presence tracking |
| 0.4 | Password policies, recovery and avatar integrations |
| 0.5 | Managed browser sessions, risk rules and alerts, unified Security Center |

The initial functional scope through the Security Center is implemented in this development snapshot. The acceptance gates still require independent host integrations, database and concurrency verification, security review and responsive browser QA before any public release. Implementation is not equivalent to release readiness. Avoid new authentication systems, generic CRUD frameworks, a mandatory external infrastructure stack, or automatic account blocking by unverified risk signals.

See the [canonical roadmap](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/docs/roadmap.md) for detailed acceptance gates.

[Back to home](Home.md)

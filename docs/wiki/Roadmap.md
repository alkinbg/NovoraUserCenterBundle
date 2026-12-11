# Roadmap

Each milestone must be independently useful, small enough to maintain, and verified before release.

| Stage | Scope |
| --- | --- |
| 0.1 | Read-only directory, configurable fields and design |
| 0.2 | Host-owned account operations, safe impersonation |
| 0.3 | Security activity and presence tracking |
| 0.4 | Password policies, recovery and avatar integrations |
| 0.5 | Managed browser sessions, risk rules and alerts, unified Security Center |

The initial functional scope through the Security Center is implemented in this development snapshot. Database compatibility, bounded concurrency and automated responsive browser checks now have verified synthetic CI evidence. Independent real-host integrations, human security/accessibility review, operational readiness, public recipe submission and maintainer acceptance remain release gates. See [Flex Installation](Flex-Installation.md) for the candidate and the actual lifecycle CI. See the canonical roadmap and verification record for the current phase scope. Implementation is not equivalent to release readiness. Avoid new authentication systems, generic CRUD frameworks, a mandatory external infrastructure stack, or automatic account blocking by unverified risk signals.

See the [canonical roadmap](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/docs/roadmap.md) for detailed acceptance gates.

[Back to home](Home.md)

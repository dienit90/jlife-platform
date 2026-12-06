# jlife-platform

[![CI](https://github.com/i12know/jlife-platform/actions/workflows/ci.yml/badge.svg)](https://github.com/i12know/jlife-platform/actions/workflows/ci.yml)

J-Life Platform is an early-stage product and architecture exploration for a SonLife/J-Life disciplemaking platform that can support structured study content, private huddles, coaching cohorts, and long-term localization needs.

[Chat with this repository on DeepWiki](https://deepwiki.com/i12know/jlife-platform) to ask questions about the codebase, explore the architecture, and learn how the project fits together.

This repository is starting as a planning and prototype space. The first source of truth is the product requirements draft:

- [Product Requirements](docs/PRD.md)
- [Technical Analysis](docs/technical-analysis.md) — verified findings on Disciple.Tools, the multisite plugin, Harmony Bible, Knowing Him, and Vietnamese localization
- [Disciple.Tools Landscape](docs/disciple-tools-landscape.md) — living map of the full D.T ecosystem (theme framework, ~41 plugins) rated for J-Life relevance, with decision deltas and a refresh protocol
- [Domain Architecture](docs/domain-architecture.md) — canonical framework, deployment, tenant, domain, identity, and repository boundaries across VAY Hub, local churches, and possible future deployments such as SonLife Hub
- [Architecture](docs/architecture.md) — proposed two-subsite tenant implementation, identity model, content model, and custom plugins
- [Roadmap](docs/roadmap.md) — phased development plan with spikes, milestones, and exit criteria
- [Content Rights Register](docs/content-rights.md) — rights inventory and handling rules
- [Bible Quotation Permissions](docs/bible-quotation-permissions.md) — publisher quotation allowances (confirmed / conditional / unverified) and how quotation differs from hosting or API display
- [YouVersion Platform research note](docs/youversion-platform.md) — what the Platform API/SDKs provide, licensing unknowns, and links vs. iframe vs. licensed integration
- [Challenges Engine Design](docs/challenges-engine-design.md) — design for the Bible Marathon scoring engine (M5, #60): tables, day/scoring rules, privacy-matrix rows, required tests
- [latoc Staging Runbook](docs/staging-latoc.md) — deploy, admin login, backups, restore and rollback for the staging site
- [Browser QA Work Records](docs/browser-qa.md) — location and handling of local reports, handoffs and screenshots outside the Git checkout
- [Invitation key runbook](docs/invite-key.md) — `JLIFE_INVITE_KEY` for shareable group invite codes (#330): provisioning, backup apart from DB dumps, loss, restore, rotation
- [Portable LATOC installer](docs/portable-latoc-installer.md) — bounded fresh Multisite profile, private configuration, recovery, matched scratch restore and the explicit guarded upgrade
- [Deploy LATOC QA runbook](docs/latoc-qa-deploy.md) — manual QA deployment of an exact reviewed `latoc-ux`/`main` commit, recovery handoff, `latoc-ux` → `main` promotion
- [Integration Boundaries](docs/integration-boundaries.md) — data ownership and sync rules across ChMeetings, Disciple.Tools, and the study surface
- [Framework Direction](docs/framework-direction.md) — provisional direction (2026-11-20) from the LATOC pilot to reusable J-Life: two frameworks, one-site Multisite per ministry pending a comparison test, account vs enrollment vs Disciple.Tools contact, D9 hosting decision, future ADRs 0002–0004
- [Architecture Decisions](docs/adr/) — durable records explaining important design choices, beginning with the multi-deployment tenant model
- [Dev Environment](docs/dev-environment.md) — reproducible local multisite (wp-env + Docker): quickstart, Windows disk-space guidance, verify script
- [Vision Architecture](docs/vision-architecture.md) — draft long-term design: church-wide disciplemaking, SMS/challenge engine, ChMeetings integration, identity ladder, phased roadmap
- [Team Structure](docs/team.md) — roles and working model: hub-and-rings around the owner, review protocols, human-only lanes vs AI-run build lanes
- [Changelog](CHANGELOG.md) - dated summary of meaningful repository milestones and MVP-facing changes

## Current Direction

- Build an organization-neutral J-Life framework that can support independently governed deployments such as VAY Hub and a possible future SonLife Hub.
- Treat each participating church as an isolated tenant within its sponsoring organization's deployment.
- Align VAY Hub church tenants with VAY ChMeetings Diocese organizations through explicit tenant-aware integration.
- Keep public church websites separate from private J-Life disciplemaking workspaces.
- Use WordPress and Disciple.Tools as the first platform/backend direction to test.
- Prefer a WordPress multisite prototype: one Disciple.Tools-powered private workflow subsite and one participant-facing content/study subsite or app surface inside a tenant implementation.
- Keep study content portable, rights-aware, and translation-reviewable.
- Treat Harmony Bible, Knowing Him, and related SonLife/J-Life materials as referenced source material until permissions, licensing, translation, and display rights are confirmed.
- Leave room for ChMeetings integration as the local church CRM/source-of-truth where appropriate, with narrow and explicit sync boundaries.

## Near-Term Work

- Review and refine the PRD.
- Define the first prototype architecture.
- Confirm content rights and translation workflow assumptions.
- Map ChMeetings, Disciple.Tools, and participant-facing content data ownership.
- Create initial technical spikes for WordPress multisite, Disciple.Tools plugin compatibility, content modeling, and tenant-aware integration.

## Repository Layout

| Path | Purpose |
|---|---|
| `docs/` | PRD, domain and tenant architecture, technical analysis, roadmap, rights, and spike write-ups (`docs/spikes/`) |
| `docs/adr/` | Architecture Decision Records preserving why durable cross-project choices were made |
| `content/` | Portable study content: schemas, pilot lessons, harmony outline ([rules](content/README.md)) |
| `plugins/jlife-studies` | Study content engine for STUDY (scaffold) |
| `plugins/jlife-huddles` | Huddle discussion/notes/progress for STUDY — privacy-critical (scaffold) |
| `plugins/jlife-bridge` | STUDY ↔ Disciple.Tools HUB identity mapping and read API (scaffold) |
| `design/`, `prototypes/` | UX artifacts; disposable spike experiments |
| `bin/`, `config/`, `.wp-env.json` | Local dev environment ([docs](docs/dev-environment.md)) |

## Repository Safety

This repository may eventually become public. Do not commit private partner names, contact details, private relationship maps, donor/support information, travel details, sensitive ministry context, credentials, deployment secrets, tenant exports, or exports from private systems.

## License

The J-Life Platform **software** (the plugins under `plugins/`, the tooling under `bin/` and the tests) is licensed under the **GNU General Public License, version 2 or (at your option) any later version** (SPDX: `GPL-2.0-or-later`). The full GPLv2 text is in [LICENSE](LICENSE). This is the license already declared in each plugin header and in the Composer metadata. Copyright in each contribution stays with its author; there is no copyright assignment ([CONTRIBUTING.md](CONTRIBUTING.md)).

What the software license covers, and what it does not:

| Part | Terms |
|---|---|
| **Source code** of the first-party plugins, tooling, tests, technical documentation and software UI translations | GPL-2.0-or-later |
| **Independently licensed components**: vendored or dependent third-party code | Their own licenses, listed in [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md). MIT is used for a first-party component only when that component says so explicitly; no component is currently designated that way. |
| **Ministry content**: devotionals, curriculum, lessons, reading-plan editorial content, translations of ministry content | **Not licensed by this repository.** Authors and rights holders keep their rights. No Creative Commons or GPL grant is made. Author and source credit (including for the 2026-2027 LATOC devotionals) is attribution, not a grant. See [content/README.md](content/README.md) and the [Content Rights Register](docs/content-rights.md). |
| **Scripture text** | Public-domain text, or text used under each publisher's terms ([Bible quotation permissions](docs/bible-quotation-permissions.md)). Not relicensed by this repository. |
| **Brand assets and images**: logos, illustrations, photography | Not licensed by this repository. Rights stay with their owners. |
| **User data**: participant reflections, private notes, photographs, accounts | Never licensed by the software license. Governed by the consent, the privacy policy and applicable law. |

Publishing a file here, or deploying it with the platform, does not transfer copyright or grant reuse rights over anything that is not software. Contributing? Read [CONTRIBUTING.md](CONTRIBUTING.md) (DCO sign-off, `git commit -s`).

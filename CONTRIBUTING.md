# Contributing to J-Life Platform

Thank you for helping. This page explains the terms your contribution comes under and how to confirm them. It is a plain-language summary of the project's policy, not legal advice. The decision behind it is the owner's decision in [#278](https://github.com/i12know/jlife-platform/issues/278).

## What you are contributing to

| Part | Terms |
|---|---|
| First-party **software** (plugins, tooling, tests, technical docs, UI strings) | [GPL-2.0-or-later](LICENSE) |
| Explicitly designated, independently reusable original components | MIT, only if marked as such in the component and approved by the owner |
| **Ministry content**, Scripture, brand assets, illustrations, participant data | **Not covered by the software license.** Separate rights, see [content-rights.md](docs/content-rights.md) and [content/README.md](content/README.md) |

By contributing software you agree it comes in under the license of the part it changes (normally GPL-2.0-or-later). Nothing here grants you, or the project, rights over ministry content.

## No copyright assignment

You keep the copyright in your contribution. There is no contributor license agreement and no assignment. You license your work under the terms above and certify the Developer Certificate of Origin below. Being credited in this repository is attribution, not a transfer of ownership.

## Developer Certificate of Origin (DCO 1.1)

Every commit must carry a `Signed-off-by` line. That line means you certify the following:

> Developer Certificate of Origin
> Version 1.1
>
> Copyright (C) 2004, 2006 The Linux Foundation and its contributors.
>
> Everyone is permitted to copy and distribute verbatim copies of this
> license document, but changing it is not allowed.
>
> Developer's Certificate of Origin 1.1
>
> By making a contribution to this project, I certify that:
>
> (a) The contribution was created in whole or in part by me and I
>     have the right to submit it under the open source license
>     indicated in the file; or
>
> (b) The contribution is based upon previous work that, to the best
>     of my knowledge, is covered under an appropriate open source
>     license and I have the right under that license to submit that
>     work with modifications, whether created in whole or in part
>     by me, under the same open source license (unless I am
>     permitted to submit under a different license), as indicated
>     in the file; or
>
> (c) The contribution was provided directly to me by some other
>     person who certified (a), (b) or (c) and I have not modified
>     it.
>
> (d) I understand and agree that this project and the contribution
>     are public and that a record of the contribution (including all
>     personal information I submit with it, including my sign-off) is
>     maintained indefinitely and may be redistributed consistent with
>     this project or the open source license(s) involved.

### How to sign off

Add `-s` when you commit:

```
git commit -s -m "Short description of the change"
```

Git appends `Signed-off-by: Your Name <your-email>` using your `user.name` and `user.email`. Use a name you are willing to have in a public repository. If you forgot, amend the last commit with `git commit --amend -s --no-edit`, or sign off a whole branch with `git rebase --signoff origin/main`.

## Disclose what is not purely yours

In the pull request, say so when any of these apply. This is how the owner checks rights before merging.

- **Third-party code** you copied, adapted or vendored: name, version, source URL and license. Do not use code under a license that is incompatible with GPL-2.0-or-later (for example GPL-3.0-only, or any "no commercial use" terms).
- **Third-party assets**: images, icons, fonts, audio, video, maps, data files. Give source, author and license or permission.
- **Scripture or other text**: never paste Bible text or copyrighted study material. See the handling rules in [content-rights.md](docs/content-rights.md).
- **AI-assisted material**: if an AI tool produced code, text or images that you are submitting, say which tool, and confirm you reviewed it and have the right to submit it. Do not submit AI output you cannot trace or that reproduces someone else's work.
- **Your employer or another party** may own what you wrote. If so, make sure you have their permission first.

Also read the repository safety rule in [CLAUDE.md](CLAUDE.md): no real contact details, credentials, partner-identifying information or exports from private systems. Sample data uses fake `.test` identities.

## Pull requests

Use the pull request template and fill in its checklists, including the sign-off, provenance and license-impact checks. CI must be green (PHPCS, PHPStan, PHPUnit, content validation). Only the owner merges.

## Existing submissions (for example #271)

Work offered before this policy existed (a pull request, or material attached to or linked from an issue such as the demo HTML in #271) cannot be incorporated until its author confirms the terms. The path works the same for either:

1. The owner asks the contributor to reply on the pull request or issue with the confirmation text below. Replying from the account that made the submission is enough.
2. For a pull request, the contributor also re-signs the commits (`git rebase --signoff`, then force-push), or the owner records the written confirmation against the pull request. For an issue attachment there are no commits to re-sign: any code we adapt from it lands in our own signed-off commits, with credit to the contributor.
3. Any non-software asset (illustrations, text, images) is listed with its source, author and license. Illustration provenance is tracked in [#276](https://github.com/i12know/jlife-platform/issues/276).

Confirmation text (adjust "my contribution" to name the pull request, or "the material I attached to or linked from #NNN"):

> I have read CONTRIBUTING.md. I confirm that my contribution (the pull request, or the material I attached to or linked from the issue) is my own work or is clearly identified below with its source and license, that I have the right to submit it under GPL-2.0-or-later (software) under the Developer Certificate of Origin 1.1, and that I understand I keep my copyright and am not assigning it. Third-party material, AI-assisted material and non-software assets are listed below: [list, or "none"].

## Reporting security issues

See [SECURITY.md](SECURITY.md).

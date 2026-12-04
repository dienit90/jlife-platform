# Deploy LATOC QA: operator runbook

Issue [#337](https://github.com/i12know/jlife-platform/issues/337). Short steps,
written to work from a phone.

*Architecture basis: follows accepted ADR 0001 and decision D9 (existing host
first, with the acknowledged shared-OS-user exposure, #163). No pending #168
decision is implemented. Production deployment is unchanged.*

## The release path

1. **Develop** on a feature branch; open the PR against `latoc-ux`.
2. **Independent code review** (EVA). Fix findings; CI green.
3. **Merge into `latoc-ux`.** CI runs on that merge commit too.
4. **Deploy LATOC QA** with that exact commit (below).
5. **UAT** on latoc-qa.vayhub.org: Frank and invited testers.
6. **Owner approval**, then a promotion PR `latoc-ux` → `main` (below).
7. **Deploy LATOC Production** (separate workflow, `main` only, manual).

Nothing moves to `main` or production automatically.

## Run a QA deployment

1. Copy the commit SHA: GitHub → **Code** → branch `latoc-ux` →
   **Commits** → the copy icon next to the commit. You need all 40
   characters.
2. Check it passed CI: the commit shows a green ✓.
3. GitHub → **Actions** → **Deploy LATOC QA** → **Run workflow**.
   - "Use workflow from": **main** (always).
   - ref: **latoc-ux** (or **main** for a production-baseline test).
   - sha: paste the SHA.
4. The **Check ref, commit and CI** job runs first. It refuses:
   - any branch other than `latoc-ux` or `main`;
   - a SHA that is not on that branch;
   - a SHA without a successful CI run;
   - a SHA older than the upgrade tooling.
5. **Approve** the `latoc-qa` environment when GitHub asks (Review
   deployments → Approve).
6. Wait for **Upgrade latoc-qa** to finish (usually a few minutes).

Only one QA deployment runs at a time; a second one waits. A running upgrade
is never cancelled by a new request.

## What the upgrade does

On the QA host, with the QA-only credentials:

1. **Checks the target before touching anything**: QA URL, installation ID,
   PHP 8.4, its receipt and ownership marker, that the database belongs to
   this installation, that installed code matches the last verified receipt,
   and that the new build changes only the application (not the URL, paths,
   database, PHP, administrator, access or mail policy, WordPress core or
   content profile). An older build against a newer database schema is
   refused. Any mismatch: **refused, nothing changed**.
2. **Holds the site** (maintenance page) and takes a **verified backup**:
   database, code and configuration, uploads, private state and photos, and
   the mail policy. If the backup fails: stops, reopens the site, nothing
   changed.
3. **Applies the build** in recorded phases: build pointer, plugin code,
   then the plugins' database upgrades (run and checked explicitly).
4. **Verifies** code, web PHP and private storage, WordPress, and read-only
   smoke checks: English and Vietnamese routes, sign-in and join screens,
   admin and private REST need sign-in, reflection routes present,
   `noindex`/`no-store`, and the site still behind its private login.
   Accounts, campaign, groups, reflections, shares, photos and page content
   are compared before and after.
5. Only then updates the **receipt** and reopens the site.

It never re-seeds pages, resets accounts or sends mail. Reminders and cron
stay off. The QA mail policy (testers may invite testers, #332) is left as is.

## Identify the deployed version

- The run's **Summary** shows the ref, the commit, and a receipt line with
  the deployed commit, PHP (web and CLI), WordPress and schema versions,
  and the backup name.
- On the host, the receipt is `state/installation.json` (`application_commit`,
  `deployment`, `upgrades`). Read it privately; never paste it publicly.

## If it fails

- **"Refused" before the backup**: nothing changed. Read the reason, fix the
  cause (wrong SHA, CI, receipt or configuration drift), run again.
- **"Pre-upgrade backup failed"**: nothing changed; the site reopened. Check
  disk space and the backups folder. The partial backup is kept for review.
- **"Upgrade NOT complete (phase …)"**: the site **stays on the maintenance
  page** and every other installer command refuses to run, so a half-done
  upgrade can't be mistaken for a good one.
  - Usually: **run the same deployment again** (same ref and SHA). It resumes
    from the recorded phase without a second backup.
  - If it fails again, stop and hand off to recovery (next section). Don't
    deploy a different SHA on top: the installer refuses that anyway.
- **Same SHA again after success**: safe. It only re-verifies; no backup, no
  changes.

## Recovery handoff

Hand these to the operator privately (never on GitHub): the run link, the
failed phase, and the backup name from the log.

- The pre-upgrade backup is a matched set (database, code, config, uploads,
  photos, state, mail policy) with a pinned manifest SHA256 in the receipt.
- The previous release directory is kept; nothing is deleted.
- **Code-only rollback does not reverse database schema changes.** Putting
  old plugin files back over an upgraded database is not a rollback, and the
  installer refuses an older build against a newer schema. Recovery means
  restoring the matched backup into a new, empty generation (the installer's
  `restore`) and switching access to it after checks.
- Hosted restore and the PHP rollback rehearsal are **Phase 2 of #324, after
  December 14**. Until they are rehearsed, a failed upgrade that a rerun
  can't fix leaves QA in maintenance until the operator restores. That is
  acceptable for QA (synthetic data plus test rounds); it is not a
  production procedure.

## Keep `latoc-ux` current with `main`

- After anything merges to `main`, open a PR `main` → `latoc-ux` (or merge
  `main` into `latoc-ux` through a PR), resolve conflicts there, and let CI
  run. Do this at least before each QA round.
- Watch **schema versions**: if both branches bump
  `JLIFE_CHALLENGES_DB_VERSION`, renumber in the PR so one version means one
  schema, and re-run CI.
- Never push feature work straight to `latoc-ux` or `main`; always a PR.

## Promote `latoc-ux` to `main`

Only after Frank's UX acceptance (including the #330 invitation workflows)
and final review:

1. Bring `main` into `latoc-ux` first (above); CI green.
2. Deploy that exact `latoc-ux` SHA to QA and re-verify the changed parts.
3. Open the promotion PR `latoc-ux` → `main`. Its description lists the
   PRs included, schema changes, and the QA run link.
4. **Owner approves and merges.** No automatic promotion.
5. Production is deployed separately with **Deploy LATOC Production**, from
   `main`, by hand.

## One-time setup (operator only)

Done privately by the owner/operator, not in the repository. Names only here.

1. GitHub → Settings → Environments → **New environment** `latoc-qa`:
   - **Required reviewers**: the owner.
   - **Deployment branches**: selected branches → `main` only (the workflow
     always runs from `main`; the deployed commit is chosen by SHA).
2. Add these **environment secrets** to `latoc-qa` only. They must differ from
   production's `LATOC_*` secrets (own SSH key, own config):
   - `LATOC_QA_SSH_KEY` — a new key pair used only for QA deploys
   - `LATOC_QA_SSH_KNOWN_HOSTS` — the host's verified host key line(s)
   - `LATOC_QA_SSH_HOST`, `LATOC_QA_SSH_USER`, `LATOC_QA_SSH_PORT`
   - `LATOC_QA_CONFIG` — absolute path of the QA installer configuration
   - `LATOC_QA_RELEASES` — private directory for QA release builds
     (outside every web root and outside the production `~/.latoc`)
   - `LATOC_QA_PHP_BIN` — the PHP 8.4 CLI executable
   - `LATOC_QA_INSTALLATION_ID` — the QA installation ID from its receipt
3. Record the key's fingerprint and where these values live in the private
   operator records, with the date.

Same-account hosting (D9) is not an OS-level security boundary: anyone who
can run code on the account can read every site there. The QA key and
configuration keep deployments apart; they don't isolate the sites.

The first QA run also moves the installer tools: afterwards, run ordinary
`installer.php verify` with the tools in that release's `tools/` directory
(the receipt pins the tool version).

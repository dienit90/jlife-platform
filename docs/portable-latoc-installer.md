# First LATOC installer profile (#324)

Architecture basis: ADR 0001's independent deployment/data/administration
boundaries. This bounded compatibility profile does not accept pending #168
decisions, select a universal topology default, or implement the January
experiment or broader 2027 distribution. D9 retains existing Bluehost first
with acknowledged shared-OS-user exposure.

## Scope and requirements

Use a **fresh dedicated one-site subdirectory Multisite**, at a domain root.
Unknown populated single-site/network targets, other subsites, protected
roots/databases, changed configuration/code or implicit upgrades are refused.
This tool does not convert/adopt a working WordPress site. Plugin ZIP upload
alone does not replace the bootstrap/private-state/backup steps.

Requirements: POSIX host terminal/SSH; explicit PHP 8.4 (8.2 compatibility
baseline) and WP-CLI Phar, WordPress 7.1.5 pristine core, MySQL/MariaDB access
to an independently provisioned empty database, PHP mysqli/ZIP/GD/EXIF/fileinfo/
OpenSSL, tar/gzip plus WP-CLI-compatible mysql/mysqldump clients. No root,
Docker, Node or Composer is needed by the operator. Apache mod_rewrite and
AllowOverride are tested; Nginx needs an operator-reviewed equivalent and is
outside this first supported profile. Supply trusted HTTPS and access control
before hosted install; the HTTP probe does not disable certificate checking.

If Directory Privacy has already created `.htaccess`, preserve an exact reviewed
copy outside the web root, mode0600, and set `apache_preamble_file` in the private
config. Only that exact file is accepted on an otherwise empty root; its bytes
are preserved before the installer rewrites. This is not existing-site adoption.
Do not auto-import an unknown handler/auth block. Scratch restores preserve the
target's approved access/handler preamble rather than the source vhost settings.

Create canonical, nonsymlink document-root/state/photo/backup directories.
Private paths, config, salts, SMTP policy and backups must be outside every
public document root. Put other public roots/databases in the protected lists.
Config/mail files must be mode0600. CLI and web must both read private config
and write their required storage. The installer probes the actual web process
and refuses a mismatch; it never recursively chmods/chowns an existing site.
On shared-user hosting, narrow owner-only permissions are sufficient but do
not eliminate same-user exposure. Separate-identity hosts need operator-managed
groups/ACLs; do not make data world-writable to pass a probe.

New public code/asset directories are explicitly0755 and files0644 despite the
process's restrictive umask. New private storage directories remain0700 and
private files0600. Existing ancestor modes are preserved, not normalized.

## Build and operator configuration

Reuse five runtime ZIPs and separately pinned Polylang from the reviewed build,
plus its hash manifest. Supply an operator-approved profile selecting the
existing bilingual seeder/support files and approved reading-plan JSON inputs.
The assembler excludes unselected inputs and preserves software/third-party
notices. It records core file hashes, application commit, profile and package
version. Copy the complete `bin/latoc/` tool directory alongside the built
bundle. No machine-specific source checkout is required at install time.

```sh
php assemble.php /private/reviewed-inputs /private/pristine-wordpress \
  /private/approved-profile.json /private/new-bundle
```

The operator must trust/review the input manifest and independently verify core
download provenance/checksums before building. SHA256 is an integrity pin, not
a signature or content rights grant. Record the output manifest SHA256 through
a trusted channel and put it in the private configuration.

Software is GPL-2.0-or-later, including this tooling and software UI translations.
Ministry/editorial content, Scripture and brand/image assets retain separate
rights (see `content-rights.md` and `THIRD_PARTY_NOTICES.md`). The example profile
deliberately refuses build until deployment-specific rights are confirmed.
Local assessment artifacts do not become approved external distribution by
passing tests. Never include participant data, real rosters or credentials in
an artifact or repository. This does not create a new content license.

Copy `config.example.json` and `mail.example.json` to private files; replace all
values with this installation's own URL, paths, DB/user/prefix, administrator,
PHP/Phar executables and SMTP policy. Config is immutable after bootstrap;
changed target/build/config requires a new generation. Mail policy is a separate
operator-owned mutable file, bound to the canonical URL, for deliberate roster
and delivery changes. Keep its mode0600 and update it atomically. SMTP mode
requires TLS465/587 and sender credentials. Recipients follow
`recipient_policy`: `allowlist` (the default when absent) sends only to the
exact addresses in `approved_recipients`; `any` sends to any address, so
testers can invite more testers without an operator. Preflight accepts `any`
only in SMTP mode on a hosted (not `local_http`) installation that has
`http_basic` private HTTP access configured; the runtime fails closed on any
other value and still refuses Cc/Bcc. `any` never widens capture mode.
Blocked mode is the hosted default; capture accepts only `.test` addresses and
is local-only. Do not copy live SMTP secrets. No mail bodies/codes enter receipts.

The MU policy blocks unapproved recipients and Cc/Bcc, configures normal
WordPress SMTP, disables the existing deployment-specific Brevo override,
forces reminders off and disables automatic WP-Cron/updates/file modification.
Both WordPress and product code mail use the same controlled route. Restrict
the whole staging vhost with Basic Auth (including REST/admin/uploads); email
allowlisting is not a substitute for site access control, and `any` relies on
it entirely: whoever holds a site login can request codes for any address,
within the product's per-email and per-IP code limits. Browser auth sessions
work behind Basic Auth. Use explicit WP-CLI dry-run work rather than a web cron
exception. Product invitations remain user-shared links/codes.

Each SMTP send uses one validated policy snapshot and an isolated WordPress
mailer. An atomic policy update/deletion between authorization and dispatch
cannot cause PHP mail fallback: the in-flight send uses its validated SMTP
configuration, subsequent sends read the new policy, and failures return false.
No credentials or raw SMTP diagnostics are logged. CI exercises the race with
real WordPress/PHPMailer dispatch and instrumented transports (no network mail).

## Install, resume and rerun

```sh
/explicit/php installer.php preflight --config=/private/installation.json
/explicit/php installer.php install --config=/private/installation.json
/explicit/php installer.php verify --config=/private/installation.json
```

Preflight checks paths/ownership, an empty fresh database, pinned artifacts/core,
CLI capabilities and no unknown files **before loading WordPress**. It is read-only;
web-process probing needs a prepared root and runs during install/verify. Install
creates random independent salts, owner markers and a private phase journal,
copies verified core/ZIP files, tests actual web PHP/config-read/storage access,
bootstraps the dedicated network, activates plugins per site, seeds draft pages
and imports only selected approved plans. It creates no campaign/test accounts
and does not publish pages. Receipts record installer/app/content/core/schema
versions, PHP observations, config/build hashes and verified code inventory.

An exact completed rerun checks code/target/web behavior without re-seeding
content, resetting administrator/passwords or rewriting owner-edited pages.
Mutable uploads are excluded from code drift checks but included in backups.
New plugins, core edits or a different release are refused, not overwritten.

If interrupted, inspect `state/installation.json` and explicitly run:

```sh
/explicit/php installer.php resume --config=/private/installation.json
```

Completed phases are retained. Partial file copies accept only matching bytes;
plugin activation and existing seeders resume idempotently. A network install
that completed before its receipt is revalidated before binding. An incomplete
database bootstrap is retained and refused: use a new generation or reviewed
manual repair, never automatic table deletion. An interrupted restore is also
retained; retry into a new empty destination. This is recovery without a
destructive reset, not a promise to repair arbitrary corrupt databases.

## Matched backup, scratch restore and reset

```sh
/explicit/php installer.php backup --config=/private/installation.json --name=before-review
/explicit/php installer.php restore --config=/private/scratch.json \
  --source=/private/backups/before-review --sha256=REVIEWED_BACKUP_MANIFEST_SHA256
```

Backup requires a verified owned installation, blocks web requests during the
snapshot and retains a complete SQL dump plus code/config/uploads/private
photos/state/mail policy with manifests. Arrange a no-other-CLI-writers window;
the configuration lock cannot control unrelated hosting tools. A crash leaves
the maintenance marker intentionally blocking traffic; operator inspects the
incomplete archive before manually clearing that exact marker. No retention
pruning is automatic. Treat backups as sensitive because they contain data and
secrets. They are same-account recovery artifacts, not off-site disaster recovery.

Scratch config must name an independent empty DB/root/private paths, new ID and
new credentials; the table prefix and package must match the source. Restore
checks a pinned backup manifest, safe archive members and every extracted file
hash, imports only into an empty DB, verifies raw SQL identity, then explicitly
rebinds routing/URLs and ownership for the new target. It generates independent
salts and retains restored old private state under `recovery-source` for review;
it does not activate the source mail policy or copy the source DB credentials
into the new config. Mail remains the target's independently configured policy.
Restore requires delivery blocked (or local `.test` capture). It retains the
source administrator login and explicitly sets that account's target email/new
password after verifying raw SQL, alongside the URL/ownership rebind. It does
not silently reuse the source administrator password or reset participants.
Run web permission/REST and participant/photo acceptance on the restored target
before switching any access route. A filesystem identity change may need narrow
operator permission repair before verification can succeed.

Reset means provisioning another fresh generation and retaining the previous
one; no db-reset, deletion or volume pruning command is provided. Implicit
upgrades are refused: `install`/`verify` never replace a different build.
Application upgrades go only through the explicit `stage`/`upgrade` commands
below. PHP-only runtime rollback freezes code/schema; it does not undo
installer/schema/data upgrades.

## Explicit in-place application upgrade (#337)

```sh
/explicit/php NEW_TOOLS/installer.php stage --config=/private/installation.json \
  --inputs=/private/releases/SHA/inputs --commit=SHA \
  --output=/private/releases/SHA/bundle --candidate=/private/candidate-SHA.json
/explicit/php NEW_TOOLS/installer.php upgrade --config=/private/installation.json \
  --candidate=/private/candidate-SHA.json --expect-url=https://qa.example.test \
  --expect-installation=ID --expect-php=8.4 --backup-name=NEW-NAME \
  --deploy-ref=BRANCH --deploy-sha=SHA
```

`stage` assembles a new bundle from one commit's five plugin ZIPs, seeds,
plans and notices, reusing the installed WordPress core, the approved content
profile and the pinned Polylang ZIP, and writes a private candidate
configuration that differs only in `bundle` and `manifest_sha256`. It writes
nothing in the document root or private storage.

`upgrade` checks, before any write: the expected URL, installation ID and PHP
branch; that the candidate changes only the build (same core, plugin set,
profile, URL, paths, database, administrator, access and mail settings); the
receipt, document-root marker and database owner; that installed code still
matches the verified receipt; and that no plugin schema would go backwards.
Then it holds web requests, takes a verified matched backup (stopping and
reopening on failure), records an `upgrading` journal, and runs the `config`,
`code` and `schema` phases (plugin upgrade routines are called explicitly and
their recorded versions checked). Verification, read-only smoke checks and an
unchanged data fingerprint (counts and checksums of accounts, campaign, groups,
reflections, shares, photos and pages) must pass before the receipt says
`complete` and the site reopens. Content is never re-seeded.

An interrupted or failed upgrade keeps the maintenance hold and the
`upgrading` journal; every other command refuses until the same upgrade is
rerun (it resumes from the journal without a second backup) or the operator
restores. A rerun of the build already installed only re-verifies. Restoring
a pre-upgrade backup into a scratch generation needs the previous release
directory, which is retained. CI exercises all of this on a disposable
synthetic install (`bin/latoc/test-upgrade.sh`). The hosted QA workflow and
runbook are in [latoc-qa-deploy.md](latoc-qa-deploy.md).

The immutable PHP/configuration guard is intentional: changing the web runtime
to8.2 does not make an8.4 receipt an8.2 verified installation. Do not edit the
configuration hash, receipt, installer code or guard to make verification pass.
During an explicitly authorized temporary runtime-only rehearsal, freeze code
and writes, keep the configuration intact, observe the actual web runtime and
run separately reviewed read-only WP-CLI compatibility checks with the selected
binary. Installer verification is expected to refuse a different runtime. Return
the handler and explicit CLI executable to the receipt's original version,
restore only the recorded operator-owned handler preamble if necessary, then
run normal installer verification. A sustained different-runtime generation
needs its own configuration/receipts and owner-approved fresh-target recovery.

## Open tester access on a hosted staging site

Owner decision, 2026-12-04 (#324, #323): the restricted staging site may let
testers bring in other testers without an operator. The operator then runs it
this way:

- **One shared tester login** for the site's private HTTP access, alongside the
  operator login (and any named tester logins). Testers pass the shared password
  on with their invite. Treat it as semi-public: rotate it if it spreads beyond
  testers, after a test round, or when the owner asks, and tell current testers
  the new one.
- **`recipient_policy: "any"`** in the private mail policy, so sign-in codes
  reach whoever was invited. Product code limits still apply (see the #323
  notes on shared Wi-Fi).
- **Real people's names and emails now live on staging.** Keep the site
  `noindex`/`no-store`, never copy anything from it to GitHub or other systems,
  and wipe the tester accounts and their entries at the end of each test round
  (or before the staging site is retired). Invites and emails should say it is
  a test site and that progress does not carry over to the live Marathon.
- To return to the closed setup: set `recipient_policy` back to `allowlist` (or
  remove it) and remove the shared login. Both take effect on the next request.
- A running installation picks up a changed `runtime.php` only through a
  reviewed operator step (the journal pins the installer code hash); record
  that step in the host's private checkpoint and on the tracking issue.

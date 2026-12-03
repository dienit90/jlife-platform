# PHP 8.4 rehearsal (#282 and #324)

PHP 8.4 is a candidate, not an approved production cutover. Keep the PHP 8.2
default and Composer development baseline while evaluating it. D9's
Bluehost-first cost decision and acknowledged shared-OS-user exposure remain.

CI tests both 8.2 and 8.4. Each PHPUnit job writes an ignored wp-env override
and asserts the actual branch in wordpress, cli, tests-wordpress and tests-cli.
Changing only setup-php on the GitHub runner does not change these containers.
Per-plugin dependency resolution uses the selected matrix platform in CI and
actual container platform requirements are checked. Committed plugin platform
pins stay at 8.2.32, so the default development baseline is preserved. Root
tooling uses its lock file and is checked on both real runner versions.

Before choosing 8.4 for a host, verify its actual web handler, CLI binary,
extensions, INI/upload limits, mail transport, cron invocation and restore
binary. A provider's general PHP list is not account-specific evidence. The
deploy already supports PHP_BIN; restore-test still needs a reviewed override
change before cutover. A candidate remains local pending operational-detail
review. Its default remains ea-php82. The separately installed cron script must be
reviewed and explicitly changed during an authorized cutover, not by this PR.

Installer preflight must record and validate both web and CLI versions and
required extensions, not infer the web runtime from PHP on PATH. Check writable
private storage as the actual web-process identity; CLI writability alone is
insufficient when CLI-created directories have a different owner. Record the
selected runtime separately from application/schema/content build receipts.
Do not silently raise plugin minimum PHP requirements or reuse secrets from
another installation. The portable profile is still a local prototype.

Runtime rehearsal freezes core/plugins/content and switches only the PHP web
and CLI images/binaries. Preserve a matched database/config/code/uploads/photo
snapshot and verify restored table/file hashes on a separate scratch target.
Compare schema version and data fingerprints across the switch and back.
An installer upgrade may load schema/data migrations; switching PHP back is
not a rollback of such migrations. Restore the matched snapshot when needed.

Required checks: fresh 8.4 install, populated synthetic 8.2-to-8.4 switch,
70 EN/VI journeys, photos and metadata stripping, approved real-inbox mail,
WP-CLI/platform checks, reminder dry run without dispatch, scratch restore
and runtime rollback. Keep captured mail results distinct from real delivery.
Keep credentials, inbox rosters, account paths and detailed QA evidence in
private work records, outside the repository.

## Owner-confirmed schedule

The Timing section of [#282](https://github.com/i12know/jlife-platform/issues/282)
is authoritative. The owner confirmed this schedule on December 3, 2026;
all dates are Pacific time. It supersedes the January and December 21-23 targets.

| Window | Readiness / action |
| --- | --- |
| Before December 14 | Staging/host checks, actual external authentication-code delivery, matched backup and hosted scratch restore, reviewed cutover/rollback runbook |
| December 14-16 | Target production maintenance after pilot close, a fresh verified backup and explicit owner go-ahead |
| December 17-18 | Observe production, verify web/deploy/cron/restore runtimes and complete rollover verification by December 18 |
| December 19 | Final acceptance and launch freeze |
| December 20 | Marathon launch on the verified runtime |

Coordinate the short maintenance interruption with #174's official onboarding
and reminder consent. Staging may use 8.4 earlier. The exact production window
and responsible operator are chosen at readiness review. An unmet gate or new
advisory requires an owner-reviewed schedule adjustment. PHP 8.2 upstream
support ends December 31, 2026.

This CI/documentation PR can be merged after owner approval without switching
production. Its green CI and local rehearsal do not satisfy the hosted gates
or authorize provisioning, external exposure, runtime cutover or schema upgrades.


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
required extensions, not infer the web runtime from PHP on PATH. Record the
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

No production change or schedule is authorized here. #282's existing timing
proposal must be reviewed against PHP 8.2 support ending December 31, 2026;
a January switch leaves an upstream-support gap. The owner decides a reviewed
schedule and rollback window after rehearsal and delivery gates are met.


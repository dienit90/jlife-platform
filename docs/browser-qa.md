# Browser QA work records

Browser QA session records belong on the local computer outside the Git
checkout. They are working evidence, separate from the curated project docs.

## Location

From the repository root, use `../work-records/latoc/qa/`:

```text
jlife/
  platform/                 # Git checkout
  work-records/
    latoc/
      qa/
        README.md           # Local index and migration notes
        reports/            # report-MMDD-rN.md and audit reports
        handoffs/           # Round instructions, checklists and local plans
        screenshots/        # Future evidence, grouped by round
```

Find this folder relative to the main checkout, including when running from a
temporary worktree. On another computer, create the equivalent sibling folder;
the records themselves are not distributed through GitHub.

## Before and after each round

1. Read the relevant handoff in `handoffs/` and the prior report in `reports/`.
2. Save the new report in `reports/`, retaining the requested filename. Older
   handoffs may say `[YOUR REPORT FOLDER]` or default to the current working
   folder; resolve those instructions to this external `reports/` directory.
3. Save screenshots in `screenshots/<round>/` and reference their actual local
   paths in the report. Exclude contacts, sign-in codes, names, group names,
   private writing and manuscript text as required by the handoff.
4. Update earlier reports in their external location when completing deferred
   checks. Keep their original observations and distinguish later follow-ups.

The owner requested migration of the old root reports and `.claude/qa/` files
on November 24, 2026. See the local index for the inventory. Historical
screenshots already outside the checkout remain at the paths recorded in the
reports; do not assume that every old screenshot is in the new evidence folder.

## Git handling

Do not copy session records into the checkout for convenience. The former root
`report-*.md` and `.claude/qa/` locations are ignored as a fallback against
accidental staging. Do not force-add them. This does not prevent deliberate
publication elsewhere; review and sanitize any evidence separately before
sharing it.

Generic QA procedures and sanitized project documentation may remain in Git.
Local reports, handoffs and screenshots do not get committed or uploaded merely
because a QA round has finished.

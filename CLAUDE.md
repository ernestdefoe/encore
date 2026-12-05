# Almanac (ernestdefoe/almanac)

Flarum 2 extension, id `ernestdefoe-almanac`, namespace `ErnestDefoe\Almanac\`.
Keep that exact case (capital D) in every psr-4 prefix and `namespace` line: listeners, container bindings and
Composer prefixes match class names letter for letter, and the CI's standards job fails `Ernestdefoe\`.

## What this extension is

Scheduled, repeating discussions (asked for by andrewjs18, 2026-12-02: his moderator made a batch of
threads, unapproved them, and approved each when due). Moderators with `ernestdefoe-almanac.manage`
keep schedules on `/almanac`; `almanac:run` (every minute via Extend\Console, no arguments) posts what
is due through core's DiscussionResource `create` endpoint as the author.

Decisions:
- Idempotency = the claim: `almanac_runs` unique (schedule_id, slot_key), inserted (in a savepoint,
  for PostgreSQL) BEFORE the discussion is started. A pending claim older than 10 minutes is settled
  (matched to a discussion by author + title, else failed), never retried.
- Catch-up: only the newest missed slot posts; `missed` on the run says how many were skipped.
- Times: each schedule has its own IANA timezone (default: admin setting, else the browser's);
  next_run_at/slot_at are UTC. Placeholders render with Carbon isoFormat in default_locale (no intl).
- Sticky/lock are set on the columns directly (no "stickied" event post under a fresh thread).
- Post now uses slot_key "manual Y-m-d H:i", so a double click within a minute posts once.
- Poster resolves JsonApi lazily: JsonApi builds every resource, ScheduleResource included (cycle).

## Workflow

- Work on a branch, push to Forgejo (origin); CI runs every lane (style, standards, PHPStan 8.3-8.5,
  MySQL, MariaDB, PostgreSQL, SQLite with and without a prefix, the JS build). Never open a PR; commit
  subjects `feat:` / `fix:`.
- Run the checks locally first: `composer test:unit`, `DB_DRIVER=sqlite composer test:setup && composer test:integration`
  (confirm the driver in `vendor/flarum/testing/src/integration/tmp/config.php`), `composer analyse:phpstan`,
  and in `js/`: `npm run check-typings && npm run format-check && npm run build`.
- Every new list endpoint gets a query-count test (`ErnestDefoe\FlarumDevKit\AssertsQueryCount`, see
  `tests/integration/api/ItemsQueryCountTest.php`): 1 vs 20 items, guest and admin.
- `screens.json` lists the pages the screenshot matrix captures; add every new page.
- Before the first release: the `ship-check` skill (N+1 pass, lean pass, security audit, the
  all-enabled dev check) and `pre-floxum`.
- Rules and traps: `~/claude-memory/rules.md` (UI checklist, server traps, shipping steps).

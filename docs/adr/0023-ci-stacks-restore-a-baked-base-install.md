# ADR-0023: CI stacks restore a baked base install

*Status: accepted · 2026-12-18*

## Context

Every extension CI job and every release smoke test starts a fresh database
container and lets the standalone entrypoint run `cv core:install`. The result
is the same on every run of one image: same core, same default components, no
locale. Measured on one local stack (`civikitchen:v1`, MariaDB 10.11 on tmpfs,
no profile):

| Phase | Time |
|---|---|
| `cv core:install` (schema and seed data) | 16.4 s |
| Test database copy | 0.4 s |
| `standaloneusers` and demo user | 2.8 s |
| Apache up to first healthy check | 3.9 s |
| `mariadb-dump` of `civicrm` and `civicrm_test` | 1.0 s, 1 MB gzip |
| Restore of that dump | 0.9 s |

These are times from a development machine. The CI log prints the container
log only after the stack is up, so it gives no per-phase times; the whole
start on a runner is under [Verification](#verification).

ADR-0018 caches seed data, not the install under it, and only for profiles
with a `snapshot` block. Most extension repos have none.

The demo images were considered and rejected for CI:

- They build on the buildkit layout, not on the standalone image the CI
  template runs, so the tool belt paths and the entrypoint differ.
- They embed their own MariaDB, while a repo pins the database image its
  production runs.
- They carry demo data, which headless tests and `civicrm_test` must not see.

A separate CI tag was considered too. It doubles the image matrix (every
core line, master, every PHP version) and adds a second pin to keep in step
with `@v1`, for a payload of about 1 MB.

## Decision

The standalone image bakes the base install. A build stage with
`mariadb-server` runs the entrypoint's own install with its defaults
(`docker/standalone/core-install.sh`, shared by both), dumps the tables and
rows of `civicrm` without triggers and routines, and the final image carries
the dump as `/usr/local/share/civikitchen/base-install.sql.zst`. No database
server enters the final image.

On a first start the entrypoint restores the dump instead of installing when
all of these hold, and installs as before otherwise, saying why:

- `CIVIKITCHEN_BASE_DUMP` is not `0`;
- nothing is mounted at, inside or above `/var/www/html/core` (below the root,
  per `/proc/self/mountinfo`), so the core is the one the dump was made with;
- the components are the default list and no default locale is set;
- the server is MariaDB, and the database exists and is empty.

The dump names no database, so any `CIVICRM_DB_NAME` takes it. After the
restore, `cv core:install -K` writes the settings file over the existing
tables, the path the entrypoint already takes when only the settings file is
lost. Triggers and the SQL functions they call carry their creator, so the
site rebuilds them as its own database user, and core creates its install
canary table, whose collation is the server's default. A pending marker table
lives from the start of the restore until its last step; a start that finds
it drops the unfinished restore and begins again. The steps after the install
(test database, `standaloneusers`, demo user, profile, extensions) run
unchanged.

The restore is the default rather than an opt-in. The conditions above keep it
to sites a real install would produce table for table, and an opt-in line in the
CI template's managed block would fail every consumer's template check until
each repo is updated.

## Verification

1. `cv core:install -K` on restored tables takes 0.9 s, writes the settings
   file and reports the existing tables; a marker row survives and the seed
   row counts stay as they were.
2. A fresh settings file (new site key, signing and credential keys) works
   with tables installed under other keys: no install-time value is
   encrypted, and the dump holds no site URL or path.
3. On a GitHub runner (amd64, CiviCRM 6.21.3, MariaDB 11.4, 2026-12-18) the
   image test reports the container healthy after about 5 to 10 s with the
   restore and 15 to 20 s with the install. It polls every 5 s and the
   `HEALTHCHECK` every 10 s, so these are coarse.

## Guards

`tests/images/base-install-test.sh`, run by the image build for every
standalone version and architecture:

- boots the image twice, restoring and installing, and compares tables,
  columns, indexes, triggers, routines and the exact row count of every table,
  in `civicrm` and in the headless test database;
- checks that the restored site serves pages and answers APIv4;
- seeds an unfinished restore and checks that the next start redoes it;
- proves that other components, a mount inside core and a database holding
  only a routine install instead.

## Consequences

- Saving: about 5 to 15 s per start on a CI runner. The rest of a CI job,
  the profile, the extensions and the tests, is unchanged.
- The image grows by about 1 MB.
- A site that wants a real install, or a locale, or other components, gets
  one; the dump is never used silently outside its parameters.
- The image build installs CiviCRM once more, in the build stage.

## Related

The image's `HEALTHCHECK` polls every 10 s, so a stack is reported healthy up
to 10 s after Apache is ready. A `--start-interval` of 2 s (Docker Engine 25
or later) shortens that during the start period; it needs a check of the
runners' Docker version first.

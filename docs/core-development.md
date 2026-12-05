# CiviCRM core development

This page covers testing and comparing changes to CiviCRM core itself: core's
own test suites in a standalone stack, Standalone built from an unreleased
branch, and the host commands that run a check across versions, find the
commit that broke it, or record a change on screen.

| Tool | Does | Runs |
|---|---|---|
| [`ckcoretest`](#core-test-suites-ckcoretest) | Core's own phpunit suites against the installed core; `--ext <name>` for a core extension, `--e2e` for [end-to-end tests](#end-to-end-tests), `--fetch-only` to fetch the tests without running them | In the app container |
| [`ckeslint --core`](#type-checking-cores-javascript) | Type-checks core's JavaScript for upstream bug reports | In the app container |
| [`ck surface`](#api-route-and-afform-surface-ck-surface) | Dumps a site's APIv4, APIv3, route, and Afform permissions as JSON, or diffs two dumps offline | Container / anywhere (`--diff`) |
| [`make build CIVICRM_SOURCE=git`](#standalone-on-an-unreleased-branch) | Builds Standalone from any core branch, tag or commit; mounting a core checkout tests a change on it | Checkout |
| [`ck run`](#one-command-on-one-version-ck-run) | One command in a fresh stack on one version | Host |
| [`ck ab`](#comparing-two-versions-ck-ab) | The same command on two versions, compared per test | Host |
| [`ck bisect`](#finding-the-commit-ck-bisect) | The core commit at which a check starts to fail | Host |
| [`ck demo`](#recording-a-change-before-and-after-ck-demo) | Videos of a core change before and after, side by side, on one CMS or all | Host |
| [`ck steps`](#driving-a-running-site-ck-steps) | One steps module in a browser against a running site; what it did and where it ended, as JSON | Host |

The host commands run through `scaffold/ck`, which needs only Docker, or
without a checkout through the
[civikitchen-cli image](building.md#ck-without-a-checkout).

## Core test suites: `ckcoretest`

To check a core patch or backport locally, run core's own phpunit suites with
`ckcoretest`. It works against the installed core, on the standalone image only.

The composer dist leaves out core's tests, `phpunit.xml.dist` and the
`sql/test_data*.mysql` seed files. On first use, `ckcoretest` fetches exactly
those for the installed version, including the per-extension suites under
`ext/*/tests`. It does this with a sparse, blob-filtered checkout of the
matching tag and caches the result in the container. Then it runs
`CIVICRM_UF=UnitTests phpunit <args>` from the core directory. With
`--ext <name>` it runs from that core extension's directory instead.

The test path goes last. When it lies in a directory with its own
`phpunit.xml.dist`, such as core's test extensions under
`tests/extensions/<name>`, phpunit runs from that directory with its config
and the path made relative to it. Core's root config boots CiviCRM only to
the settings level, which leaves those suites without a database connection:
`ckcoretest --e2e tests/extensions/router-test/tests/phpunit`.

A core version without a git tag, such as an alpha from `master`, comes from
a git-source image, which keeps its tests. `ckcoretest` reads the image's
`civicrm-source.log` and fetches nothing there, also when single files of a
newer commit, such as `tests/phpunit/CiviTest/bootstrap.php`, are mounted over
it. On a tarball image it stops with a message if `tests/` is missing.

It covers the headless PHP suites: api, CRM, Civi and the extensions. It
refuses to run until `TEST_DB_DSN` is provisioned.

A typical loop: patch the file under `/var/www/html/core`, then run
`ckcoretest tests/phpunit/api/v4/Query`. Run the suites your patch touches;
civicrm.org's Jenkins runs the full matrix on every core PR. Upgrade tests and
the karma and qunit JavaScript tests need a buildkit/civibuild environment and
are left to that matrix.

### End-to-end tests

`ckcoretest --e2e` runs the `@group e2e` tests. They run against the dev site,
not the test database. They install the extensions they need into the site,
so disable those afterwards with `cv ext:disable`. They log in as
`ADMIN_USER`, which provisioning writes to `~/.cv.json` from
`CIVIKITCHEN_DEMO_USER`; stacks from `ck run`, `ck ab` and `ck bisect` set it
to `admin`. They run as the web user `www-data`, also when
started as root (`exec -u root` or `user: root`), so files the site writes
during a test stay writable for it.

Browser tests (`Civi\Test\MinkBase`) also need the compose stack's `browser`
service, a headless Chrome on the app's network. Start it with
`docker compose --profile browser up -d`. Tests that read `DEMO_USER`, a
second user without admin rights, still fail, because the image creates only
the admin.

### Type-checking core's JavaScript

`ckeslint --core [dir]` type-checks CiviCRM core's own JavaScript. It is an
analysis tool for upstream bug reports, not a gate. The directory defaults to
`$CIVICRM_CORE_DIR`, then `/var/www/html/core`.

It copies core's first-party JavaScript, without vendored trees, minified
bundles or tests. Next to it go a `tsconfig.json` with `allowJs` and `checkJs`
and a declaration file for the globals that core's pages load by script tag.
Then it runs oxlint with `--type-check`, the correctness category and the
APIv4 contract rule.

## Standalone on an unreleased branch

`:standalone-master` and `:standalone-beta` are Standalone built daily from
core's `master` and from its newest release branch
([Tags and versions](images.md#tags-and-versions)). For any other branch or
tag, or for a build of your own, build Standalone from git:

```bash
scaffold/ck make build CIVICRM_SOURCE=git CIVICRM_VERSION=master   # tags civikitchen:standalone-master
```

The build does what core's release script does for the tarball. It checks out
civicrm-core and civicrm-packages at the same branch or tag, runs
`composer install --no-dev` with the bower assets, and then applies core's
standalone scaffold. Every build fetches the branch's current commit.
`/usr/local/share/civikitchen/civicrm-source.log` names the commits the image
holds. Unlike the tarball, this core keeps its test directories and seed SQL,
so `ckcoretest` runs without fetching them.

A core ref that civicrm-packages does not have, such as a single commit,
takes the packages ref separately:

```bash
scaffold/ck make build CIVICRM_SOURCE=git CIVICRM_VERSION=<commit> CIVICRM_PACKAGES_VERSION=master
```

To test a core change, mount the directory it touches from your civicrm-core
checkout over the image's copy. Keep the change as a patch file and toggle it
there with `git apply` and `git apply -R` to get a failing and a passing run,
or mount one of two worktrees. `git stash` would take the reproducing test
and any unrelated work along with the change:

```yaml
services:
  app:
    image: ghcr.io/civico-de/civikitchen:standalone-master
    volumes:
      - ../civicrm-core/ext/afform:/var/www/html/core/ext/afform
```

Run `cv flush` after each toggle, or the Angular and asset caches keep the old
files. A change to anything outside the mounted directory needs a rebuilt
image, except composer dependencies: mount the checkout's `composer.json`,
`composer.lock` and `tools/scripts/composer` (its post-install scripts, which
the release tarball lacks) too, and on boot the Standalone image runs
`composer install` when the two files differ from the ones its `vendor/` was
installed from. That needs network access; a failed install stops the boot. A
`vendor/` mounted from a host checkout stays as it is, and the boot says so; a
volume first filled from the image carries its marker and is synced like it.

To work with core's git history in a CMS site, build a buildkit image with
`--build-arg KEEP_GIT=1`
([Building locally](building.md#keeping-the-civicrm-git-history-keep_git1)).

## One command on one version: `ck run`

`ck run` boots a fresh Standalone stack from an image, runs one command in it
and removes the stack with its volumes. It needs no compose file.

```bash
ck run standalone-master -- ckcoretest tests/phpunit/api/v4/Query
ck run standalone-master --mount "$PWD/tests:/var/www/html/core/tests" -- ckcoretest tests/phpunit/CRM/Utils
ck run standalone-6.16 --name bug-1234 --keep -- cv api4 Contact.get
```

The image is a civikitchen tag or a full image name. `--mount` puts a host
path into the app container, such as a directory of a civicrm-core checkout
over the image's copy; the path must lie under `$HOME`, the civikitchen
checkout or the current git work tree. A trailing `:ro` mounts it read-only.
The command runs as www-data from `/var/www/html`, and its exit status is the
status of `ck run`.

On a release image, `ckcoretest` fetches the tag's `tests/` and the suites
under `ext/*/tests`. A mounted directory keeps its own tests: an extension
mounted from a checkout runs the tests of that checkout. Files mounted one
by one below `tests/` stay too, and the tag's tests fill in the rest: after
the boot, ck hands the directories Docker created around the mounts to
www-data.

The images carry no core language files, so CiviCRM offers only en_US.
`--locales de_DE,es_MX,fr_CA,fr_FR,it_IT,nl_NL` installs those at boot, as
`CIVIKITCHEN_LOCALES` does ([Configuration](configuration.md)); core's
`@group locale` tests use these. The Standalone image also generates the
`en_US.UTF-8` and `tr_TR.UTF-8` system locales that
`CRM_Core_I18n_LocaleTest` passes to `setlocale()`; the buildkit images do not.

The compose project is `ck-run-<tag>`, or the name given with `--name`; a
second run on the same tag at the same time needs its own name. With `--keep`
the stack stays up: `ck run` writes its compose file to the current directory
and prints the commands to enter and to remove it.

## Comparing two versions: `ck ab`

`ck ab` answers whether a check that passes on one CiviCRM version fails on
another. It boots two Standalone stacks, runs the same command in both and
compares the results.

```bash
ck ab standalone standalone-beta -- ckcoretest --log-junit /tmp/ck-ab.xml tests/phpunit/api/v4/Query
ck ab standalone-6.16 standalone-master --mount "$PWD:/var/www/html/ext/myext" -- cv api4 Contact.get
```

Each side is an image reference or a civikitchen tag
([Tags and versions](images.md#tags-and-versions)). The command runs in each
app container as `www-data`, from `/var/www/html`. `--mount <src>:<dst>` puts
a host path into both containers; Docker must share it, so keep it under
`$HOME` on colima and Docker Desktop. `--mount-a` and `--mount-b` mount into
one side only; with them both sides may be the same image, for example a
release image with the base and the fixed work tree of a branch that has no
image of its own:

```bash
ck ab standalone standalone --mount "$HOME/fix/tests:/var/www/html/core/tests:ro" \
  --mount-a "$HOME/base/CRM:/var/www/html/core/CRM:ro" --mount-b "$HOME/fix/CRM:/var/www/html/core/CRM:ro" \
  -- ckcoretest --log-junit /tmp/ck-ab.xml tests/phpunit/CRM/Core/FooTest.php
```

`--locales` installs core language files in both, as with `ck run`.

`--browser` starts a headless Chrome on each app's network, so browser tests
(`Civi\Test\MinkBase`) run on both sides:

```bash
ck ab standalone-master standalone-master --browser \
  --mount-a "$HOME/base/ext/afform/core:/var/www/html/core/ext/afform/core:ro" \
  --mount-b "$HOME/fix/ext/afform/core:/var/www/html/core/ext/afform/core:ro" \
  -- ckcoretest --e2e --ext afform/mock --log-junit /tmp/ck-ab.xml tests/phpunit/E2E
```

The tests reach the site on port 80 inside the stack, so `--browser` does not
combine with `--page`, `--anon-page`, `--expose` or the port options.

When the command writes a JUnit report to `/tmp/ck-ab.xml`, `ck ab` compares
per test and lists four groups: pass on A and fail on B, fail on A and pass on
B, fail on both, and ran on A but skipped or missing on B. The exit status is
1 when the first group is not empty. Without a report it compares the two exit
statuses, and 1 means the command passes on A and fails on B. A report on one
side only, or one without test cases, is an error.

The output names the CiviCRM version of each side, and for a git-built image
the commits it holds. The daily tags move, so note those commits with a
result. Both reports stay in the output directory (`--out`, default
`./ck-ab-<A>-vs-<B>`). `--json <path>` writes the full structured comparison
(`A`, `B`, `mode`, `groups`, `counts`, `exit_code`, plus `urls`, `surface_diff`,
and `browser_diff` when requested) to a JSON file. `--surface` also dumps each
side's API, route, and Afform permissions (`A.surface.json`, `B.surface.json`,
`surface-diff.json`) and prints a surface summary with risk flags.

For real-browser Standalone probing, pass repeatable `--page <civicrm/...>`
(authenticated as `admin`/`admin`) and `--anon-page <civicrm/...>`
(unauthenticated context) routes. `ck ab` publishes free localhost ports
starting from 8400 (overridable with `--port-a` / `--port-b`, or requested
alone with `--expose`), prints `A_URL` and `B_URL`, runs Playwright with axe-core
WCAG 2.1 AA checks enabled by default (`--no-a11y` disables them), saves
full-page screenshots under `<out>/screenshots/`, and writes
`A.browser.json`, `B.browser.json`, and `browser-diff.json` comparing console
errors, uncaught page errors, HTTP `>= 400` responses, `#crm-container` /
login-redirect regressions, and new accessibility violations.

Add `--video` to a browser probe to record each route on both sides. The
WebM recordings are in `<out>/videos/`. Each entry in `browser_diff.videos`
identifies the route, access mode, and the base and head recording paths
relative to `--out`. Authenticated recordings start after login.

The compose projects are `ck-ab-<A>-vs-<B>-a` and `-b`, or `<project>-a` and
`<project>-b` when `--name <project>` is given so concurrent runs on the same
images do not collide. The stacks, their volumes and their compose files are
removed at the end; with `--keep` the stacks and the compose files stay.

## API, route, and Afform surface: `ck surface`

`ck surface` captures a deterministic JSON snapshot of a site's APIv4 actions,
APIv3 actions, menu routes, and Afform forms along with their declared
permissions, or compares two snapshots:

```bash
ck surface --out A.surface.json
ck surface --diff A.surface.json B.surface.json
ck surface --diff A.surface.json B.surface.json --json --fail-on-risk
```

Running `ck surface` without `--diff` executes inside a CiviCRM container via
`cv scr`. `ck surface --diff <A.json> <B.json>` runs anywhere without CiviCRM
and reports additions, removals, permission changes, and `risk_flags` (such as
new public Afforms, routes without `access_arguments`, weakened permissions, or
tightened permissions marked `rg-perm`). With `--fail-on-risk`, it exits 1 when
any risk flag is present.

## Finding the commit: `ck bisect`

`ck bisect` names the civicrm-core commit at which a check starts to fail. It
boots one Standalone stack, mounts directories of a civicrm-core checkout over
the image's copies and lets `git bisect run` move the checkout from commit to
commit, running the check in the stack each time.

```bash
ck bisect standalone-6.17 --core "$HOME/src/civicrm-core-bisect" --good 6.16.0 --bad 6.17.0 \
  --dir CRM --dir Civi --dir api \
  -- cv ev 'exit(array_key_exists("title", CRM_Core_Menu::get("civicrm/search")) ? 1 : 0);'
```

`--core` is the top of a civicrm-core work tree without local changes, under
`$HOME` like a `--mount` of `ck run`. Its
HEAD moves during the run and returns at the end, so give the run a work tree
of its own: `git worktree add --detach <directory>`. Untracked files stay
where they are, so a reproducer test that is not committed anywhere goes into
that work tree, and with its directory mounted every commit runs it.

`--dir` names the directories the stack takes from the checkout, relative to
its top; each must exist at both ends of the range. Docker binds the directory
and not its path, so for the run each gets an untracked file,
`.ck-bisect-keep`: git then leaves the directory in place on a commit that
does not have it, and the stack sees it empty there. Everything else stays the
image's on every commit: `vendor/`, the installed database and the directories
not named. `ck bisect` lists what the commits of the range touch there. The
site installs on the `--bad` commit, so take the image whose core is that
commit or close to it; a core far from the mounted code does not install.
`--mount <src>:<dst>` adds a host path from outside the checkout, as with `ck
run`: the extension whose test is the check, for example. `--locales` and
`--name` work as with `ck run`; the default project name is
`ck-bisect-<tag>`.

With `tests` among the directories, `ckcoretest` runs the checkout's tests. On
a release image it fetches `phpunit.xml.dist` and the seed SQL of the installed
version, where they are missing, and leaves the mounted directory as it is.
The tests of a core extension (`ckcoretest --ext`) are not fetched then: they
come from the checkout when its directory is mounted too (`--dir ext/<name>`).

The check runs as with `ck run`, after a `cv flush`. Its exit status means
what it means to `git bisect run`: 0 marks the commit good, 125 says it cannot
be tested and skips it, any other status up to 127 marks it bad, and a higher
one stops the bisect. A commit on which `cv flush` fails is skipped.

Before bisecting, the check must pass on `--good` and fail on `--bad`. When
`--good` is not an ancestor of `--bad`, as with two release tags, git tests
their merge base first. At the end the check runs once more on the commit
found and on each of its parents. Exit status 0 means it passed on the parents
and failed on the commit; a commit without a parent is confirmed by failing
alone. Status 1 means it did not: the check is unstable, or
the commit sits on a branch that forked before the check could pass. The stack
and its volumes are removed either way.

An interrupted run (Ctrl-C) leaves the work tree in the bisect and the stack
up. `git -C <checkout> bisect reset` returns the work tree and
`docker compose -p <project> down -v` removes the stack; until then a run on
that work tree or under that project name stops and names the command. The
`.ck-bisect-keep` files go with the next run.

## Recording a change before and after: `ck demo`

`ck demo` shows what a civicrm-core change does on screen. It boots a fresh
site, records a video without the change and one with it, and writes both side
by side into a single HTML page. PHP and the browser run in containers.

```bash
ck demo 12345 --page civicrm/admin/search                 # a civicrm-core PR
ck demo https://github.com/civicrm/civicrm-core/pull/12345 --page civicrm/admin/search --cms all
ck demo ./fix.diff --page 'civicrm/contact/search?reset=1' --cms standalone,joomla
```

`--cms` takes a list of `standalone` (the default), `wordpress`, `drupal10`,
`drupal11`, `joomla` and `backdrop`, or `all`. Every CMS boots from its image built on
core master (`:standalone-master`, `:joomla-master`, …), which a core PR targets, in a compose
project of its own, on a free port from 8300 up; `--image <cms>=<ref>` boots
one from another image. The docker CLI in `scaffold/ck` has no registry login,
so pull an image from a private registry on the host first; a stack boots from
an image that is already there. Before anything is recorded, the change is checked
against the core of every site. If it does not apply to one of them, the run
names the failed hunks and stops without recording, rather than writing a page
that leaves that CMS out.

Then, per site, `ck demo` runs each `--cv` command, for example
`--cv 'en -q riverlea'`, and records the `--page` routes logged in as
admin/admin, each route on screen for `--dwell` seconds (default 2.5) in a
`--size` viewport (default `1280x800`). It applies the change with `patch`, flushes the caches (and
publishes the assets on Drupal), and records again. The output directory
(`--out`, default `./ck-demo-pr<number>` or the diff file's name) receives
`<cms>-before.webm`, `<cms>-after.webm` and `index.html`, which embeds the
videos and lists the script errors each page logged. `scaffold/ck` mounts
`$HOME`, the civikitchen checkout and the current git work tree, so a diff file
and a `--steps` module must lie below one of them.

The change is applied as files only: no `composer install`, no database
upgrade. A change to dependencies or the schema needs an image built from the
branch ([Standalone on an unreleased branch](#standalone-on-an-unreleased-branch)).

For more than page views, `--steps` takes a self-contained ES module that
drives the page after the routes; it can import `@playwright/test`, but no
files next to it. `url()` turns a CiviCRM route into the URL of the CMS being
recorded, `cms` names that CMS, and `phase` is `before` or `after`:

```ts
export default async ({ page, url, cms, phase }) => {
  await page.goto(url('civicrm/contact/search?reset=1'));
  await page.locator('#sort_name').fill('admin');
  await page.keyboard.press('Enter');
  await page.waitForLoadState('networkidle');
};
```

Both phases run against the same database, so a step that changes data leaves
that change for the after run. A step that shows a state-changing action must
create its own starting conditions in each phase, such as a fresh record, or
the after run may succeed only because the before run already did the work.

`--keep` leaves the stacks running with the change applied and prints their
URLs. A later run with the same `--out` and the same images finds them on
their ports and reverts the change before it records. Without `--keep`, the
stacks and their volumes are removed at the end, also after a failure.

The recorder runs in the image `ck playwright` builds for this repository:
Playwright's official image at the version `package-lock.json` locks, plus the
repository's npm dependencies, built once per lockfile as
`civikitchen-playwright:<hash>`. It joins the host network, so it opens
each site under the same `localhost` URL the site was installed with. Docker
writes the videos into the output directory, so Docker must share it: on colima
and Docker Desktop, keep it under `$HOME`. `ck demo` checks this before it
boots a stack.

## Driving a running site: `ck steps`

`ck steps` runs one steps module in a browser against a site that is already
up, such as a stack `ck demo --keep` or `ck ab --keep --expose` left running,
and reports the result on stdout instead of recording a video:

```bash
ck steps http://localhost:8300 ./search.ts
ck steps http://localhost:8301 ./search.ts --cms joomla --phase before
```

The module is the one [`ck demo --steps`](#recording-a-change-before-and-after-ck-demo)
takes, so steps worked out against a running site record unchanged later.
`ck steps` logs in as admin/admin, calls the module and prints one line of
JSON:

| Field | Meaning |
| --- | --- |
| `ok` | `true` when the module returned, `false` when it threw or ran out of `--timeout` (default 120 seconds) |
| `error` | what it threw, with Playwright's call log |
| `value` | what it returned, if that is JSON |
| `url`, `title`, `text` | where the steps ended: the address, the title and the page as an accessibility tree, cut at 6000 characters |
| `errors` | the script errors the pages logged |
| `video` | the path of the finished recording when `--video <path.webm>` is supplied |

For example, `ck steps http://localhost:8300 ./search.ts --video ./search.webm`
records the same session that executes the steps. A step that throws can still
produce a recording. The destination directory must exist.

It exits 0 when the steps finished, 1 when they threw or ran out of time, and
2 when the browser could not run them, for example because the login failed;
only then is there no report. The browser's container ends on its own half a minute
after the steps' time limit; steps that never yield are reported as out of time
then. The first run on a host builds the browser's image, which takes minutes;
`ck steps --build-image` does that ahead and prints the tag. `--cms` names the CMS the site runs (default
`standalone`) and decides the login form and how `url()` builds a route;
`--phase` is handed to the module and `--size` sets the viewport. The steps start on
the page the login leaves; `--page <route>` opens a route first, for a module that
relies on the page `ck demo --page` showed before it.

The browser runs in the same image as the recorder, on the host network. Its
container gets the module and the runner script read-only and nothing else of
the host: no checkout, no Docker socket. The module must lie below `$HOME`, the
civikitchen checkout or the current git work tree, in a directory `ck` can write to:
the runner script lies beside the module while the browser runs.

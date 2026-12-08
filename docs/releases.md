# Releases: one versioned contract

This page covers how civikitchen itself is versioned and released. For how an
extension repo cuts its own release, see
[Releasing an extension](extension-releases.md).

Extension repos depend on four things from this repo that only work as a set:
the reusable workflow `.github/workflows/extension-ci.yml`, the extension
template in `scaffold/template/extension/`, the ckinit script that stamps it,
and the images that hold the ck tools, the analysers and CiviCRM. They are
released together, and a consumer pins one version.
[ADR-0001](adr/0001-one-versioned-contract-pinned-at-v1.md) explains the
moving v1 tag and what it costs.

| Section | Covers |
|---|---|
| [What a version names](#what-a-version-names) | The git and image tags a release creates |
| [What a consumer pins](#what-a-consumer-pins) | The two pins in a templated extension |
| [Images are retagged, not rebuilt](#images-are-retagged-not-rebuilt) | Which image builds gate a release and how they are checked |
| [Cutting a release](#cutting-a-release) | Changelog, `scripts/release.sh`, what the tag push does |
| [Catching up a CMS flavor](#catching-up-a-cms-flavor) | Re-running a release for a flavor it left out |
| [Versioning rules](#versioning-rules) | Patch, minor, major |
| [The canary](#the-canary) | The one repo on the moving edge |
| [Bootstrapping order (once)](#bootstrapping-order-once) | The first release, and the GitHub App that moves the major tag |

## What a version names

A release is a git tag on this repo plus the image tags that go with it.

| Tag | Kind | Points at |
|-----|------|-----------|
| `v1.4.2` (git) | immutable | the commit the release was cut from |
| `v1` (git) | **moving** | the newest v1.x.y commit |
| `:v1.4.2`, `:v1` | image | the standalone dev image, which the template's compose stacks use |
| `:standalone-v1.4.2`, `:standalone-v1` | image | the same digest, spelled with its flavor |
| `:drupal10-v1`, `:wordpress-v1`, `:joomla-demo-v1`, … | image | every other published flavor, with and without the patch level, once it has [caught up](#catching-up-a-cms-flavor) |
| `civikitchen-cli:v1.4.2`, `civikitchen-cli:v1` | image | the [CLI image](building.md#ck-without-a-checkout) of the release |
| `:civiproxy-v1.4.2`, `:civiproxy-v1` | image | the [CiviProxy image](images.md#civiproxy-image) of the release |
| `:standalone`, `:drupal10`, `:*-demo`, `civikitchen-cli:latest`, … | image | the **moving edge**: whatever last passed test-then-promote |

A release leaves the moving tags alone; they follow the daily rebuild. The
standalone-master and standalone-beta images from *Build Git Images* get no
release tags.

## What a consumer pins

The template sets both pins. In `.github/workflows/ci.yml`:

```yaml
jobs:
  ci:
    uses: civico-de/civikitchen/.github/workflows/extension-ci.yml@v1
```

In `.docker/docker-compose.ci.yml`:

```yaml
image: ${CIVIKITCHEN_IMAGE:-ghcr.io/civico-de/civikitchen:v1}
```

There is no third pin. The drift job checks the template out at the commit the
caller's own ref resolved to, so it compares against whatever the caller
pinned: v1, main or a SHA.

## Images are retagged, not rebuilt

A release builds nothing. The release workflow attaches the release tags to
the digest each moving tag points at, so a released image has already passed
its tests before promotion. A release can therefore
only ship image content that is already live.

| Images | Built by | In a release |
|---|---|---|
| standalone, standalone-demo, civiproxy, civikitchen-cli | *Build Dev Images*: on every push to the image paths, daily and on dispatch | Gate it: a mismatch fails the release |
| drupal10, drupal11, wordpress, joomla, backdrop and their demos | *Build CMS Images*: daily and on dispatch, in their own concurrency group | Never block it: a mismatch or a missing live image gives a warning and no release tags; they [catch up](#catching-up-a-cms-flavor) later |

To build the gating images now:

```bash
gh workflow run build-dev-images.yml
```

A new push or dispatch cancels the *Build Dev Images* run in progress, so the
last commit wins. A run cancelled while promoting leaves some tags on the
older commit until the next run.

For each image, the release workflow compares the trees the image is built
from with the release commit's: `docker/`, `toolbelt/` and `packages/` for the
CiviCRM images, the sources the `cli` stage of `docker/cli/Dockerfile` copies
for civikitchen-cli. A build commit it cannot determine counts as a mismatch.
If the difference cannot affect the image, such as a comment-only change,
re-run the release from the Actions tab with **allow_image_drift**.

Between releases, :v1 keeps the CiviCRM the last release blessed while
:standalone moves on. A CiviCRM refresh reaches consumers only through a patch
release, which costs one tag push.

Published vX.Y.Z image tags never move to a different digest. A re-run leaves
every flavor this release already tagged as it is, so it is idempotent; a
changed release needs a new patch version.

## Cutting a release

Start from a clean main whose images have been built and promoted.

Move the Unreleased bullets in
[CHANGELOG.md](https://github.com/civico-de/civikitchen/blob/main/CHANGELOG.md)
under a new `## [X.Y.Z] - YYYY-MM-DD` heading and add the compare link at the
bottom ([Keep a Changelog](https://keepachangelog.com/en/1.1.0/) format). The
release fails if the version has no section or Unreleased still has bullets.
That section becomes the GitHub release body.

`scripts/release.sh` runs the gates the tag push would hit, before the tag
exists:

- you are on a clean main in sync with origin;
- the tag is free locally and on origin;
- the changelog and ckinit tests pass;
- the newest *Build Dev Images* run at or after the newest commit touching
  the image paths succeeded, or failed only in its trivy scan jobs, which
  report and do not gate. The run the push started counts.

Without `--apply` it only reports.

```bash
git switch main && git pull
scripts/release.sh 1.0.1           # report only
scripts/release.sh 1.0.1 --apply   # tag and push
```

The tag push then

1. verifies the live image digests as described above,
2. attaches the release tags (v1.0.1 and the per-flavor spellings, and v1 if
   v1.0.1 is the newest v1.x.y) to standalone, standalone-demo, civiproxy,
   civikitchen-cli and every CMS flavor whose live image matches,
3. moves the git v1 tag, but only if v1.0.1 is the newest v1.x.y,
4. creates the GitHub release from the changelog section.

Callers on v1 pick up the release on their next run. Re-running an old run
does not count: GitHub keeps the workflow commit of the first attempt, which
this shows:

```bash
gh api repos/<owner>/<repo>/actions/runs/<id> --jq .referenced_workflows
```

To test a release, push a commit, or run the tools locally against
`ghcr.io/civico-de/civikitchen:v1`.

### Catching up a CMS flavor

A CMS flavor the release left out is named in a warning of its Release run,
and its `-v1` and `-vX.Y.Z` tags stay where they were. Once *Build CMS Images*
has promoted an image of that flavor from the release's trees, re-run the
release: Actions, *Release*, Run workflow, with the tag `vX.Y.Z`. The run
attaches the caught-up flavor's tags and leaves the flavors already tagged,
the git tag and the GitHub release as they are. If main has changed those
trees since the tag, no new image matches, and the flavor catches up with the
next release instead.

The flavor's `-v1` tag moves only if the release is the newest v1.x.y, like
the git v1 tag. A re-run of an older release attaches only the patch tag.
Release runs queue rather than overlap, and each reads origin's tags right
before it decides which release is the newest.

All CMS families build in one run, so one failing family holds back the
others. When an upstream download host is down, dispatch *Build CMS Images*
with `skip` set to that family (e.g. `joomla`), re-run the release for the
rest, and catch the skipped family up once its host is back.

### Versioning rules

| Bump | For |
|---|---|
| patch | An image content refresh, a bug fix in a tool or the workflow, doc changes. |
| minor | A new workflow input, template file, ckconform check or tool. A change conforming repos must react to is also minor if every affected consumer is adjusted before the tag; the changelog marks it **Breaking**. |
| major | A change consumers cannot absorb before the tag, such as a dropped flavor or tag, or a contract that must run beside the old one. |

Every v1 caller is a repo this project maintains, which is what lets a
breaking change ship as a minor.

### Consumer pass for code moved into the image

When template code moves into the image, a consumer cannot point at the new
path before an image carries it: `:v1` gains the file only with the tag. Prepare
each consumer on a branch instead. Its caller sets `image:` to the promoted
image of main and `check_template: false`, since the pinned ckinit still
expects the old copies. Apply the changelog's migration steps, let that branch
go green, then merge it right after the tag and drop both caller overrides.
A `:standalone-<minor>` image that is no longer rebuilt never gains the file;
a consumer pinned to such a minor moves to a rebuilt one first.

## The canary

One repo stays on the moving edge:

```yaml
jobs:
  ci:
    uses: civico-de/civikitchen/.github/workflows/extension-ci.yml@main
    with:
      image: ghcr.io/civico-de/civikitchen:standalone
```

Its CI workflow is template-managed, so it declares the deviation in its
`civikitchen.yaml`:

```yaml
policy:
  template_custom:
    paths:
      - .github/workflows/ci.yml
    reason: Canary tracks main ahead of the fleet
```

A workflow change that calls something new in the image turns the canary red
until *Build Dev Images* has promoted :standalone. Keep exactly one canary,
one whose CI someone reads. Every other repo pins v1 and moves when a release
is cut.

## Bootstrapping order (once)

The template pins refs that do not exist until the first release, so the
first time the order is fixed:

1. Merge the release machinery and the template change into main.
2. Tag v1.0.0 and push it immediately. Until then, repos on main show a red
   drift job, because the new template says v1.
3. Then update the repos with `scaffold/ckinit --update <repo>`.
4. Leave the canary on main with the policy entry shown above.

A repo pointed at v1 before step 2 gets a run that cannot start at all.

Before that first tag, create the GitHub App that moves the major tag; the
run's own token cannot
move a tag onto a commit with different workflow files. Install it on this
repository only, with Contents and Workflows read & write. Put its client id
in the variable `RELEASE_APP_CLIENT_ID` and its private key in the secret
`RELEASE_APP_PRIVATE_KEY`. The git-tag job fails when either is missing.

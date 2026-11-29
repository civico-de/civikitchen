# civikitchen

CiviCRM Docker images with the development toolchain built in, an extension
template, and reusable GitHub workflows that test, check and release CiviCRM
extensions. The host needs Docker with the compose plugin and bash. Everything
else runs in containers, browser suites and `ck demo` included.

| You want to … | Read |
|---------------|------|
| Develop an extension | [Develop an extension](extension-development.md): dev stack, tests, civix, analysis, debugging |
| Know what the checks enforce | [Standards and checks](extension-standards.md) |
| Configure a stack in `civikitchen.yaml` | [Declarative scenarios](scenarios.md) |
| Test and release it on GitHub | [Releasing an extension](extension-releases.md), [Reusable workflows](reusable-workflows.md) |
| Work on CiviCRM core | [Core development](core-development.md): core test suites, unreleased branches, comparing versions, bisecting, recordings |
| Try or demo CiviCRM | [Images and demos](images.md#demo-images): demo images and profiles |
| Look up an image setting | [Images](images.md), [Configuration](configuration.md) |
| Seed data once and restore it | [Seed snapshots](seed-snapshots.md) |
| See which core bugs the image tests mark | [Known upstream bugs](upstream-bugs.md) |
| Work on civikitchen itself | [Building locally](building.md), [Releases](releases.md), [Implementation architecture](implementation-architecture.md) |

Start a new extension:

```bash
git clone https://github.com/civico-de/civikitchen
civikitchen/scaffold/ckcreate myext \
    --author "Example Maintainer" --email dev@example.org --copyright "Example Org"
cd myext
git add -A && git commit -m "Scaffold myext"   # after reviewing it
../civikitchen/scaffold/ckup --wait --wait-timeout 900   # dev stack at http://myext.localhost; waits out the first boot
../civikitchen/scaffold/ckx ck ci                         # tests and every check, as CI runs them
```

Or look around in a throwaway CiviCRM with demo data:

```bash
docker run -d -p 80:80 --name civicrm ghcr.io/civico-de/civikitchen:standalone-demo
```

Open <http://localhost> and log in as admin / admin.

Extensions pin `@v1`. That one version covers the workflows, the template,
the ck tools and the v1 images, as [Releases](releases.md) explains.

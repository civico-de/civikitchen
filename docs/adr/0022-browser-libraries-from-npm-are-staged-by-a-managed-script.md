# ADR-0022: Browser libraries from npm are staged by a managed script

*Status: accepted · 2026-12-02*

## Context

Extensions serve third-party browser libraries: a chart renderer, a diagram
renderer. Committing the minified file leaves its version and license
unrecorded and lets it drift from any lockfile. A CDN adds a third-party
request to every page view and fails on sites without outbound access.
`policy.dist.build` already lets the release archive carry untracked build
output, and CI and the release run `bun install --frozen-lockfile` and
`bun run build` before the suite and the archive. What it leaves to each repo
is the build script itself. An extension that took this route wrote about 100
lines to copy the dist file and collect the licenses of the code it bundles,
and the next one would copy them again.

## Decision

The npm package is a dependency with an exact pin. package.json names the
files the extension serves under `civikitchen.vendor`, next to that pin:

```json
"civikitchen": {"vendor": {"mermaid": ["dist/mermaid.min.js"]}}
```

- ckinit writes `.civikitchen/vendor-assets.ts` as a managed file while the
  declaration exists, as it writes `.civikitchen/strauss.php` for
  `extra.strauss` in composer.json.
- The repo's build script runs it. It copies each file to the same path below
  `dist/vendor/<package>/`, adds the package's license and the licenses of its
  runtime dependency tree, and stops on anything it cannot match to the pin.
  It checks every package before it writes any.
- `DistPaths::staged()` adds each file the script writes to the release
  outputs, so `ckrelease` stages and checks them like declared outputs.
- ckconform checks the exact pin in dependencies, the file paths and that
  every staged file ships. `policy.dist.build.outputs` becomes optional; a
  build that stages nothing is reported.
- The extension loads the staged path in every environment. There is no
  fallback to `node_modules/`, so a missing build fails in development the
  way it would in a release.

The declaration lives in package.json rather than civikitchen.yaml because
the script would otherwise parse YAML itself, a second parser for the policy
file. JSON needs none, so the script runs on Node 22.18 and later as well as
on Bun, and the toolchain container tests it on its pinned Node.

ckeslint leaves the managed script out, by its path. Under
`policy.javascript.type_check` without a repo tsconfig the script has no Node
types, and the managed files are civikitchen's: `ckinit --check` keeps them equal to the template, and
civikitchen's own tests run them.

## Consequences

- Serving a new library is a dependency, one package.json entry, a build
  script line and an `addScriptFile` call. No workflow changes.
- Adopting the declaration needs `ckinit --update` once; dropping it leaves
  the script behind until it is deleted.
- The runtime does not record which version it serves; the pin in
  package.json is that record, so ckconform enforces it.
- THIRD-PARTY-LICENSES lists the whole runtime dependency tree, which can be
  more than a prebuilt file actually bundles.
- A repo with its own build keeps it and chains the script after it.

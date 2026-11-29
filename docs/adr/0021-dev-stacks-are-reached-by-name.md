# ADR-0021: Dev stacks are reached by name, not by port

*Status: accepted · 2026-11-29*

## Context

An extension's dev stack publishes up to four host ports: CiviCRM, the maildev
UI, SMTP and phpMyAdmin. `ckup` writes the first free port for each into the
gitignored `.docker/.env`. A stopped stack's port probes as free, so two repos
end up with the same port and cannot run side by side until someone edits a
`.env`. The site URL carries the port (`http://localhost:8083`), so it differs
per repo, has to be looked up, and is baked into the site at install time.

## Decision

A dev stack publishes no ports. It is reached at names derived from its
compose project name:

| Service    | URL                           |
| ---------- | ----------------------------- |
| CiviCRM    | `http://<name>.localhost`     |
| maildev    | `http://mail.<name>.localhost`|
| phpMyAdmin | `http://pma.<name>.localhost` |

`*.localhost` resolves to loopback without configuration (RFC 6761). One
shared proxy per machine listens on port 80 of the loopback interface and
routes by host name:

- Traefik, pinned, defined in `scaffold/proxy/docker-compose.yml` as the
  compose project `civikitchen-proxy`. `ckup` starts it and waits for its
  health check, which fails when port 80 belongs to another program.
  `CK_PROXY=0` leaves it out.
- It runs in the host network with the Docker provider and
  `exposedbydefault=false`. It joins no stack's network, so stacks stay
  isolated from each other and `docker compose down` removes their network.
- A service opts in with labels in list form, where compose interpolates
  `COMPOSE_PROJECT_NAME` in the key as well: enable, a `Host()` rule and the
  port under a router name unique to the stack and service, and `civikitchen.url`, the
  address for `ckup` and tests/e2e/lib.sh. The app's labels live in the seeded
  `docker-compose.yml`, the sidecars' in the managed
  `docker-compose.sidecars.yml`.

`CIVIKITCHEN_SITE_URL` is `http://${COMPOSE_PROJECT_NAME}.localhost`.
`CK_HTTP_PORT`, `CK_MAILDEV_PORT`, `CK_SMTP_PORT` and `CK_PMA_PORT` are gone,
and `ckup` assigns no ports. SMTP stays reachable inside the stack as
`maildev:1025` and is not published.

CI stacks keep a published port and `http://localhost:<port>`: a CI job runs
one stack and has no proxy. tests/e2e/lib.sh takes a published port when there
is one and the routed name otherwise, which also covers a repository whose
seeded compose file still publishes the app's port.

## Measured

On macOS with colima, Docker 29.5.2, Traefik 3.8.0:

- `<name>.localhost` resolves to loopback for curl, node, python and php on the
  host, not only in browsers.
- The proxy in the host network is reachable from the host on port 80 and
  routes two containers on two separate networks by host name. An unknown name
  gets 404.
- A standalone stack with no published ports and
  `CIVIKITCHEN_SITE_URL=http://cktest.localhost` installs, serves the login
  page with every asset URL on that name, and `cv url` returns the name.
- Inside the app container the name resolves to loopback, so the site reaches
  itself (200). The browser sidecar shares that network namespace.
- `docker compose down -v` succeeds with the proxy running; the route is gone
  afterwards.
- Each container resolves `maildev` to one address: its own stack's.
- The proxy does not route a container whose health check has not passed. A
  stack answers 404 while it provisions (about 30 s for the test stack).
- curl in a container of another network does not reach the site by this name,
  although Docker's DNS resolves it. `localhost:<port>` has the same limit.

- A stack installed at `http://localhost:<port>` and restarted with the new
  compose files takes the new address on the recreated container and keeps its
  database: a contact created before is still there.
- With another listener on port 80 of the Docker host, the proxy turns
  unhealthy and `ckup` stops before the stack starts.
- Compose interpolates `COMPOSE_PROJECT_NAME` in an included file and in label
  keys written in list form; in map form the key stays literal.
- A service extended from the sidecars file inherits its labels; `!reset`
  removes them.

- On colima the host-side listener for port 80 is `*:80`, since macOS binds a
  port below 1024 on the wildcard address only. A request to the machine's LAN
  address on port 80 is refused all the same, while a port published on
  0.0.0.0 answers there. Tested from the machine itself, not from a second one.
- Router names end in the service's suffix (`-app`, `-mail`, `-pma`), so the
  app of a stack `x-mail` and the maildev of a stack `x` do not collide.

## Not measured

- Docker Desktop and native Linux. Host networking is opt-in on Docker
  Desktop; without it the proxy does not start and `ckup` stops with that
  reason.
- A program on the host's own port 80 outside Docker: the proxy is healthy in
  the VM, and the name reaches that program instead.

## Consequences

- No port bookkeeping and no collisions; the URL of a repo is known from its
  name.
- One more container runs on a developer machine, and it reads the Docker
  socket. A read-only mount does not limit the Docker API, so the proxy has the
  access of the Docker group. Acceptable on a dev machine, never in CI.
- Breaking for every repo with a dev stack: the seeded compose file changes by
  hand, and host tools that used a port need the name. No extension checked
  used the published SMTP port.
- A stack started with plain `docker compose up -d` is reachable only when the
  proxy already runs.
- The proxy answers `/ping` on every name for its health check, so a site's
  own `/ping` path is not reachable through it.
- Two checkouts of one repo share the name, as they already share the compose
  project.

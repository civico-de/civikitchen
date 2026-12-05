# Two images around ck: toolchain (scaffold/ck, a checkout's own code and make targets)
# and cli (ck's host commands without a checkout). The build context is the repo root.
# Same docker CLI as toolbelt/playwright/Dockerfile (tests/ckinit/test-ck.sh).
FROM docker:29.10.0-cli AS docker-cli

# Debian: make fetches glibc builds of Node, uv and mago.
FROM debian:trixie-slim AS toolchain
RUN apt-get update \
 && apt-get install -y --no-install-recommends ca-certificates curl gettext git git-lfs jq make patch unzip xz-utils zip \
      php-cli php-mbstring php-phpdbg php-xml php-zip \
 && rm -rf /var/lib/apt/lists/*
COPY --from=docker-cli /usr/local/bin/docker /usr/local/bin/docker
COPY --from=docker-cli /usr/local/libexec/docker/cli-plugins /usr/local/libexec/docker/cli-plugins
COPY docker/cli/entrypoint.sh /usr/local/bin/ck-entrypoint
ENV CK_TOOLCHAIN=1 LANG=C.UTF-8
ENTRYPOINT ["ck-entrypoint"]

FROM docker-cli AS cli
RUN apk upgrade --no-cache \
 && apk add --no-cache bash curl git setpriv \
      php84 php84-ctype php84-dom php84-mbstring php84-openssl php84-pcntl php84-posix php84-simplexml php84-tokenizer \
 && ln -s /usr/bin/php84 /usr/local/bin/php
COPY docker/cli/entrypoint.sh /usr/local/bin/ck-entrypoint
COPY package.json package-lock.json /opt/civikitchen/
COPY toolbelt/bin/ck /opt/civikitchen/toolbelt/bin/ck
COPY toolbelt/lib/php /opt/civikitchen/toolbelt/lib/php
COPY scaffold/template/extension/.docker/docker-compose.sidecars.yml /opt/civikitchen/scaffold/template/extension/.docker/docker-compose.sidecars.yml
COPY toolbelt/playwright/Dockerfile /opt/civikitchen/toolbelt/playwright/Dockerfile
COPY scaffold/ckup /opt/civikitchen/scaffold/ckup
COPY scaffold/preview/compose.yml /opt/civikitchen/scaffold/preview/compose.yml
COPY scaffold/proxy/docker-compose.yml /opt/civikitchen/scaffold/proxy/docker-compose.yml
COPY .github/scripts/stack-image.sh /opt/civikitchen/.github/scripts/stack-image.sh
COPY toolbelt/demo/record.mts /opt/civikitchen/toolbelt/demo/record.mts
COPY toolbelt/demo/probe.mts /opt/civikitchen/toolbelt/demo/probe.mts
COPY toolbelt/demo/steps.mts /opt/civikitchen/toolbelt/demo/steps.mts
ENV LANG=C.UTF-8
ENTRYPOINT ["ck-entrypoint", "php", "/opt/civikitchen/toolbelt/bin/ck"]

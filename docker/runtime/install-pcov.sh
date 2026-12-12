#!/bin/sh
# Install the verified archive directly so a missing PECL REST record cannot skip pcov.
set -eu
archive=$(mktemp -d)
trap 'rm -rf "$archive"' EXIT
cd "$archive"
curl -fsSLo pcov.tgz https://pecl.php.net/get/pcov-1.0.12.tgz
echo '23255c8c9335a9636ccb743f5302436a97a582a0bbde9869485be911bbc15da8  pcov.tgz' | sha256sum -c --strict -
pecl install ./pcov.tgz

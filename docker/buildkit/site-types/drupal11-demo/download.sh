#!/bin/bash

## download.sh -- Download Drupal 11 and CiviCRM
##
## drupal10-demo's download pinned to Drupal ^11; see install.sh for why it is
## ours. bake.sh copies the shared demo assets. Byte-close to upstream:
## civibuild's harness sources it and aborts on failure, so bare pushd/popd stay.
# shellcheck disable=SC2164

###############################################################################

[ -z "$CMS_VERSION" ] && CMS_VERSION='^11'
[ -z "$NG_PRFL_VERSION" ] && NG_PRFL_VERSION='master'
[ -z "$RULES_VERSION" ] && RULES_VERSION='master'
[ -z "$DISC_VERSION" ] && DISC_VERSION='master'

mkdir "$WEB_ROOT"
composer create-project drupal/recommended-project:"$CMS_VERSION" "$WEB_ROOT" --no-interaction

pushd "$WEB_ROOT" >> /dev/null
  composer_allow_common_plugins
  composer require drupal/userprotect
  ## Drush 15 ships no working `drush`, which civibuild's drush8 helper calls.
  composer require 'drush/drush:^13'
  ## Some D8 builds include a specific revision of phpunit, but Civi uses standalone phpunit (PHAR)
  if composer info | grep -q ^phpunit/phpunit\ ; then
    composer config "discard-changes" true ## Weird. phpcs has changes which interfere with other work.
    composer remove --dev drupal/core-dev
    composer remove phpunit/phpunit
    composer install --no-dev --no-interaction
  fi
  drupal8_po_download "${CIVICRM_LOCALES:-de_DE}" "drupal-$( _drupalx_version x.y ).x"
  civicrm_download_composer_d8
  git_cache_clone civicrm/org.civicoop.civirules                        -b "$RULES_VERSION"     vendor/civicrm/civicrm-core/tools/extensions/org.civicoop.civirules
  git_cache_clone civicrm/org.civicrm.module.cividiscount               -b "$DISC_VERSION"      vendor/civicrm/civicrm-core/tools/extensions/cividiscount
  git_cache_clone civicrm/org.civicrm.contactlayout                     -b "master"             vendor/civicrm/civicrm-core/tools/extensions/org.civicrm.contactlayout
popd >> /dev/null

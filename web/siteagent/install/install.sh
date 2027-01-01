#!/usr/bin/env bash
# install.sh TARGET SITE LIVE: what action.yml says. Runs in the checkout of the commit that is deployed.
set -euo pipefail
target=$1 site=$2 live=$3
here=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
case "$target" in stage|live) ;; *) echo "::error::target is '$target', not stage or live"; exit 1 ;; esac
case "$live" in true|false) ;; *) echo "::error::live is '$live', not true or false"; exit 1 ;; esac
if [ "$target" = live ] && [ ! -f "$site/webdev/index.php" ]; then
  echo "this version of the site, an older one, has no webdev/"
  exit 0
fi
test -f "$site/webdev/index.php" || { echo "::error::$site/webdev/index.php is missing"; exit 1; }

if [ "$target" = live ] && [ "$live" = false ]; then
  rm -rf "$site/webdev"
  echo "the live site has no agent yet: webdev/ is left out"
  exit 0
fi
lib=$site/webdev/lib
mkdir -p "$lib"
cp "$here"/SiteAgent.php "$here"/SiteAgentKeys.php "$here"/SiteAgentPage.php "$here"/SiteAgentSite.php "$lib/"
printf 'Require all denied\n' > "$lib/.htaccess"
printf '{"commit":"%s","target":"%s"}\n' "$(git rev-parse HEAD)" "$target" > "$lib/built.json"
if [ "$target" = stage ]; then
  cp "$here/composer.json" "$here/composer.lock" "$lib/"
  composer install --no-interaction --no-plugins --no-scripts --no-dev --no-progress --classmap-authoritative --working-dir "$lib"
fi
# The agent's page with this site's settings and its real sign-in, before any of it is uploaded
[ "$target" = live ] || php "$here/install/check.php" "$site"

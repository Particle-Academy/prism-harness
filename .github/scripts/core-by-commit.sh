#!/bin/sh
# Temporary. Takes the prism core from one commit until the version that
# composer.json asks for is on Packagist, and is removed again before the
# release. composer.json itself is not changed.
#
#   core-by-commit.sh use          before an install: fetches the commit and tells Composer about it
#   core-by-commit.sh list <file>  fetches the commit and writes its version as Packagist would
#   core-by-commit.sh installed    after an install: what was installed is that commit
set -eu

commit='d80baf2f9c2c43d0c364d1c8967e4c226d412692'
version='0.156.3'
core="${RUNNER_TEMP:?}/prism-core"

stop() {
  echo "::error::$1"
  exit 1
}

case "$commit" in *[!0-9a-f]*) stop 'The core is not named by a full commit id.' ;; esac
[ "${#commit}" -eq 40 ] || stop 'The core is not named by a full commit id.'

fetch() {
  git init -q "$core"
  git -C "$core" fetch -q --depth 1 https://github.com/Particle-Academy/prism.git "$commit"
  git -C "$core" checkout -q --detach FETCH_HEAD
  [ "$(git -C "$core" rev-parse HEAD)" = "$commit" ] || stop 'Another commit of the core was fetched.'
  # A version written there would win over the one named here.
  jq -e '.name == "particle-academy/prism" and (has("version") | not)' "$core/composer.json" > /dev/null || stop 'The commit is not the prism core, or it names a version itself.'
  echo "::warning::This run uses the prism core of commit $commit as $version, not a published release."
}

case "${1:-}" in
  use)
    fetch
    # In the settings of the runner, so no file of the checkout changes.
    # Composer asks this place first, and Packagist no longer for this package.
    composer config --global repositories.prism-core "$(jq -cn --arg url "$core" --arg version "$version" \
      '{type: "path", url: $url, options: {symlink: false, versions: {"particle-academy/prism": $version}}}')"
    ;;
  list)
    [ -n "${2:-}" ] || stop 'Usage: core-by-commit.sh list <file>'
    fetch
    jq -n --arg version "$version" '{packages: {"particle-academy/prism": [{version: $version}]}}' > "$2"
    ;;
  installed)
    [ "$(git -C "$core" rev-parse HEAD)" = "$commit" ] || stop 'The core was not fetched in this job.'
    cmp "$core/composer.json" vendor/particle-academy/prism/composer.json || stop 'The installed core is not that commit.'
    diff -r -x .gitkeep "$core/src" vendor/particle-academy/prism/src || stop 'The installed core is not that commit.'
    echo "The installed core is commit $commit."
    ;;
  *)
    stop 'Usage: core-by-commit.sh use | list <file> | installed'
    ;;
esac

# To undo all of this, revert the commit that added this file: it also put
# the steps that call it into the workflows.

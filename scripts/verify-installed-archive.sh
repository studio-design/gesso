#!/usr/bin/env bash
# Installs Gesso the way a consumer gets it and runs its entry points there
# (issue #944).
#
# Consumers install the GitHub zipball, which honours `.gitattributes`
# `export-ignore`. Every example installs the working tree through a symlinked
# path repository, so a shipped file that needs an excluded one passes the rest
# of CI and breaks installs. This script builds the same archive with
# `git archive` (which honours `export-ignore` too), installs it into a fresh
# copy of the core quickstart through a Composer `artifact` repository,
# checks the agent guide and skill, and runs the CLI, a generated stub and
# the quickstart's test against the installed copy.
#
# Usage: scripts/verify-installed-archive.sh [<git ref>]   (default: HEAD)
# Needs git, php, composer, jq, zip and unzip. Leaves its work directory in place and
# prints its path.

set -euo pipefail

ref="${1:-HEAD}"
repo="$(git rev-parse --show-toplevel)"
work="$(mktemp -d)"
artifacts="${work}/artifacts"
meta="${work}/meta"
project="${work}/project"
mkdir -p "${artifacts}" "${meta}"
echo "Work directory: ${work}"

# The artifact repository reads the version from the zipped composer.json and
# rejects a package without one. The version release-please last released is
# what a consumer would require during this release window.
version="$(git -C "${repo}" show "${ref}:.release-please-manifest.json" | jq -er '.["."]')"
echo "Installing the ${ref} archive as studio-design/gesso ${version}"

zip="${artifacts}/gesso.zip"
git -C "${repo}" archive --format=zip -o "${zip}" "${ref}"

# Only composer.json is rewritten, to carry the version; every other file is
# exactly what the archive ships.
unzip -p "${zip}" composer.json | jq --arg version "${version}" '.version = $version' > "${meta}/composer.json"
(cd "${meta}" && zip -q "${zip}" composer.json)

# The project is the core quickstart, minus its symlinked path repository.
# Archiving the subtree skips the root `.gitattributes`, which excludes
# examples/ from the package.
mkdir "${project}"
git -C "${repo}" archive --format=tar "${ref}:examples/core" | tar -x -C "${project}"
cat > "${project}/composer.json" <<JSON
{
    "name": "studio-design/gesso-archive-check",
    "type": "project",
    "require": {
        "php": "^8.3",
        "phpunit/phpunit": "^12.0 || ^13.0",
        "studio-design/gesso": "${version}"
    },
    "repositories": [{ "type": "artifact", "url": "${artifacts}" }]
}
JSON

cd "${project}"
# Retried like .github/actions/composer-install: only the network is flaky.
for attempt in 1 2 3; do
    if composer install --no-interaction --no-progress; then
        break
    fi
    if [ "${attempt}" -eq 3 ]; then
        exit 1
    fi
    sleep "$((attempt * 10))"
done

# Packagist serves released versions too; make sure Gesso came from the zip.
source_url="$(jq -r '.packages[] | select(.name == "studio-design/gesso") | .dist.url' composer.lock)"
if [ "${source_url}" != "${zip}" ]; then
    echo "studio-design/gesso was installed from '${source_url}', not ${zip}" >&2
    exit 1
fi

echo "--- gesso --version"
reported="$(vendor/bin/gesso --version)"
echo "${reported}"
if [ "${reported}" != "gesso ${version}" ]; then
    echo "expected 'gesso ${version}'" >&2
    exit 1
fi

echo "--- gesso doctor"
vendor/bin/gesso doctor --spec=openapi/petstore.json

echo "--- coding agent guide, skill and failure lookup"
for file in docs/agents.md resources/boost/skills/gesso-openapi-contract-testing/SKILL.md; do
    if [ ! -s "vendor/studio-design/gesso/${file}" ]; then
        echo "Missing or empty in the installed archive: ${file}" >&2
        exit 1
    fi
done
vendor/bin/gesso explain GSO212 --format=json | jq -e '.code == "GSO212"' > /dev/null

echo "--- gesso stubs"
vendor/bin/gesso stubs --spec=openapi/petstore.json --spec-name=petstore --output-dir=tests/Contract
# Turn the generated stub into a real test: `[]` is a valid GET /pets body.
sed -i.orig '/markTestIncomplete/d' tests/Contract/GetPetsTest.php
rm tests/Contract/GetPetsTest.php.orig

echo "--- phpunit (quickstart test and generated stub)"
vendor/bin/phpunit --fail-on-incomplete --fail-on-skipped --fail-on-warning --fail-on-risky

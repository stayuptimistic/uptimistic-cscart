#!/bin/sh
# Builds the zip to upload in CS-Cart's add-on manager, with the version in
# addon.xml in its name.
#
#   bin/build.sh            # from HEAD
#   bin/build.sh --dirty    # from the working tree, uncommitted changes included
#
# Output: build/uptimistic-<version>.zip and its .sha256.
set -eu

root="$(cd "$(dirname "$0")/.." && pwd)"
cd "$root"

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

if [ "${1:-}" = "--dirty" ]; then
    cp -R app design var "$work"
    find "$work" -name .DS_Store -delete
else
    if [ -n "$(git status --porcelain)" ]; then
        echo "Note: uncommitted changes are left out (use --dirty to include them)." >&2
    fi
    # The whole tree, as the Marketplace's Git delivery sees it: .gitattributes
    # leaves out everything that is not part of the add-on.
    git archive --worktree-attributes HEAD | tar -x -C "$work"
fi

extra="$(cd "$work" && ls -A | grep -v -x -e app -e design -e var || true)"
if [ -n "$extra" ]; then
    echo "Not part of the add-on, add it to .gitattributes as export-ignore: $extra" >&2
    exit 1
fi

version="$(ADDON_XML="$work/app/addons/uptimistic/addon.xml" "$root/bin/version")"
name="uptimistic-${version}.zip"

mkdir -p build
rm -f "build/$name" "build/$name.sha256"
(cd "$work" && zip -qrX "$root/build/$name" app design var)
(cd build && shasum -a 256 "$name" > "$name.sha256")

for file in \
    app/addons/uptimistic/addon.xml \
    app/addons/uptimistic/func.php \
    app/addons/uptimistic/init.php \
    app/addons/uptimistic/Tygh/Addons/Uptimistic/Report.php \
    app/addons/uptimistic/Tygh/Addons/Uptimistic/Signature.php \
    design/backend/media/images/addons/uptimistic/icon.png \
    var/langs/en/addons/uptimistic.po \
    var/langs/hu/addons/uptimistic.po
do
    if ! unzip -l "build/$name" "$file" > /dev/null 2>&1; then
        echo "$file is missing from the zip; stopping." >&2
        rm -f "build/$name" "build/$name.sha256"
        exit 1
    fi
done

echo "build/$name"

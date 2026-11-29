#!/bin/sh
# Prepare a WordPress.org SVN release of the plugin from the current git commit.
#
#   scripts/svn-release.sh <version> [svn-dir]
#
# - Checks the version in the plugin header, readme.txt and changelog.
# - Exports the committed files (git archive, so .gitattributes export-ignore
#   applies), builds the block JS, and syncs the result into SVN trunk.
# - Adds new files and deletes removed ones in SVN (svn add / svn rm).
# - Copies trunk to tags/<version>.
#
# It does NOT commit to WordPress.org. Review `svn status`, then run the
# commit command it prints.

set -eu

VERSION="${1:-}"
SVN_DIR="${2:-../money-space-svn}"
SVN_URL="https://plugins.svn.wordpress.org/money-space"
REPO="$(cd "$(dirname "$0")/.." && pwd)"

# Files in git that are not shipped to WordPress.org.
EXCLUDES="tests scripts RELEASE.md SECURITY.md webpack.config.js yarn.lock .gitignore .gitattributes node_modules"

fail() { echo "ERROR: $*" >&2; exit 1; }

[ -n "$VERSION" ] || fail "usage: scripts/svn-release.sh <version> [svn-dir]"
cd "$REPO"

# 1. Sanity checks -----------------------------------------------------------
[ -z "$(git status --porcelain)" ] || fail "git working tree is not clean"
grep -Eq "^ \* Version:[[:space:]]+$VERSION\b" moneyspace_payment_gateway.php || fail "plugin header Version is not $VERSION"
grep -Eq "^Stable tag:[[:space:]]+$VERSION\b" readme.txt || fail "readme.txt Stable tag is not $VERSION"
grep -Eq "^= $VERSION - " readme.txt || fail "readme.txt has no changelog entry for $VERSION"
grep -Eq "^= $VERSION - " changelog.txt || fail "changelog.txt has no changelog entry for $VERSION"
command -v svn >/dev/null || fail "svn is not installed"
command -v rsync >/dev/null || fail "rsync is not installed"
[ -d node_modules ] || fail "node_modules missing: run npm install (or yarn) first"

# 2. Export committed files and build the block JS --------------------------
BUILD="$(mktemp -d "${TMPDIR:-/tmp}/money-space-release.XXXXXX")"
git archive HEAD | tar -x -C "$BUILD"
ln -s "$REPO/node_modules" "$BUILD/node_modules"
(cd "$BUILD" && npx wp-scripts build >/dev/null) || fail "JS build failed"
for f in blocks-ms-creditcard blocks-ms-creditcard-installment blocks-ms-qr blocks-ms-tmw moneyspace-notice-clearing; do
    [ -f "$BUILD/assets/js/frontend/$f.js" ] || fail "build is missing assets/js/frontend/$f.js"
done

# 3. Check out / update SVN --------------------------------------------------
if [ ! -d "$SVN_DIR/.svn" ]; then
    svn checkout --depth immediates "$SVN_URL" "$SVN_DIR"
fi
svn update --set-depth infinity "$SVN_DIR/trunk"
svn update --set-depth immediates "$SVN_DIR/tags"
[ ! -e "$SVN_DIR/tags/$VERSION" ] || fail "tags/$VERSION already exists in SVN"

# 4. Sync into trunk ---------------------------------------------------------
RSYNC_EXCLUDES="--exclude=.svn"
for e in $EXCLUDES; do RSYNC_EXCLUDES="$RSYNC_EXCLUDES --exclude=/$e"; done
# shellcheck disable=SC2086
rsync -a --delete $RSYNC_EXCLUDES "$BUILD/" "$SVN_DIR/trunk/"

# svn treats "@" in a path as a peg revision: append "@" to every path.
cd "$SVN_DIR/trunk"
svn status | awk '/^\?/ { sub(/^\?[ ]+/, ""); print }' | while IFS= read -r path; do svn add --parents -q "$path@"; done
svn status | awk '/^!/  { sub(/^![ ]+/, ""); print }' | while IFS= read -r path; do svn rm -q "$path@"; done
cd - >/dev/null

# 5. Tag ---------------------------------------------------------------------
svn copy -q "$SVN_DIR/trunk" "$SVN_DIR/tags/$VERSION"

rm -rf "$BUILD"

echo
echo "== SVN changes (A = added, D = deleted, M = modified):"
svn status "$SVN_DIR/trunk" | sort
echo
echo "Added:    $(svn status "$SVN_DIR/trunk" | grep -c '^A' || true)"
echo "Deleted:  $(svn status "$SVN_DIR/trunk" | grep -c '^D' || true)"
echo "Modified: $(svn status "$SVN_DIR/trunk" | grep -c '^M' || true)"
echo
echo "Review the list above (see RELEASE.md). When it looks right, publish with:"
echo "  svn commit $SVN_DIR -m \"Release $VERSION\""

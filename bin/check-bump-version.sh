#!/usr/bin/env bash
#
# Runs bump-version.sh on copies of the real files, with and without an
# "= Unreleased =" entry in the readme changelog.
set -euo pipefail

work="$(mktemp -d)"
trap 'rm -r "$work"' EXIT

for case in written missing; do
	dir="$work/$case"
	mkdir -p "$dir/bin"
	cp euromail.php readme.txt package.json package-lock.json "$dir/"
	cp bin/bump-version.sh "$dir/bin/"

	# Start from a changelog without a pending entry, whatever the readme holds.
	perl -0pi -e 's/^= Unreleased =\n(?:(?!=).*\n)*//m' "$dir/readme.txt"
	expected='* See the [release notes](https://github.com/kalle-works/euromail-wordpress/releases/tag/v99.0.0).'
	if [ "$case" = written ]; then
		expected='* Fixed: an example.'
		perl -pi -e 's/^== Changelog ==$/== Changelog ==\n\n= Unreleased =\n* Fixed: an example./' "$dir/readme.txt"
	fi

	(cd "$dir" && bash bin/bump-version.sh 99.0.0)
	actual="$(grep -A1 -x '= 99.0.0 =' "$dir/readme.txt" | tail -1)"
	if [ "$actual" != "$expected" ] || grep -qx '= Unreleased =' "$dir/readme.txt"; then
		echo "check-bump-version.sh: wrong changelog entry ($case): $actual" >&2
		exit 1
	fi
done

if grep -q 'CHANGELOG\.md' readme.txt; then
	echo 'check-bump-version.sh: readme.txt mentions CHANGELOG.md, which is not in the plugin package.' >&2
	exit 1
fi

echo 'Version bump and readme changelog check passed.'

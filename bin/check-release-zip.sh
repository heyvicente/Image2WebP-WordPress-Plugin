#!/usr/bin/env bash
# Fails when the release zip holds anything but the plugin itself.
# Usage: bin/check-release-zip.sh image2webp.zip
set -euo pipefail

zip="${1:?Usage: $0 <zip>}"
list="$(unzip -Z1 "$zip")"

for required in image2webp/image2webp.php image2webp/uninstall.php image2webp/LICENSE image2webp/src/autoload.php; do
	if ! grep -qxF "$required" <<<"$list"; then
		echo "Missing from $zip: $required" >&2
		exit 1
	fi
done

unexpected="$(grep -vE '^image2webp/((image2webp|uninstall)\.php|README\.md|LICENSE|src/.*)?$' <<<"$list" || true)"
if [ -n "$unexpected" ]; then
	echo "Unexpected files in $zip:" >&2
	echo "$unexpected" >&2
	exit 1
fi

echo "$zip holds only the plugin files."

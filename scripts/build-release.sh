#!/usr/bin/env bash
# ************************************************************************
# STARISIAN TECHNOLOGIES - PROPRIETARY AND CONFIDENTIAL
# Copyright © 2026 Starisian Technologies (Max Barrett)
# Jurisdiction: Los Angeles, CA
# ************************************************************************
# Build build/sparxstar-sendgrid-runtime.zip. Unzip it into wp-content/mu-plugins/.
set -euo pipefail
cd "$(dirname "$0")/.."
slug=sparxstar-sendgrid-runtime
rm -rf build/package "build/${slug}.zip"
mkdir -p "build/package/${slug}"
cp -R src index.php SparxstarSendGridRuntime.php composer.json composer.lock LICENSE.md README.md DEPLOY.md CHANGELOG.md "build/package/${slug}/"
cp "${slug}-loader.php" build/package/
composer install --working-dir="build/package/${slug}" --no-dev --no-scripts --optimize-autoloader --prefer-dist --no-interaction --no-progress
( cd build/package && zip -qr "../${slug}.zip" . )

# The v0.8.5 ZIP shipped without the plugin, so check the contents every time.
listing="$(unzip -Z1 "build/${slug}.zip")"
for file in "${slug}-loader.php" "${slug}/SparxstarSendGridRuntime.php" "${slug}/src/Mailer.php" \
	"${slug}/vendor/autoload.php" "${slug}/vendor/sendgrid/sendgrid/lib/SendGrid.php"; do
	grep -qxF "$file" <<< "$listing" || { echo "error: ${file} is missing from the ZIP" >&2; exit 1; }
done
echo "built build/${slug}.zip"

#!/usr/bin/env sh
set -eu

cd "$(dirname "$0")/.."

echo "==> dependency-free regression suite (lint + pure logic + contracts)"
php tests/unit-regression.php

echo "==> composer manifest"
composer validate --no-check-publish --no-interaction

echo "verification passed"

#!/bin/sh
set -eu

APP_KEY="$(php -r 'echo "base64:", base64_encode(random_bytes(32));')"
REDIS_PREFIX="$(php -r 'echo "payments-test-", bin2hex(random_bytes(8)), ":";')"
export APP_KEY REDIS_PREFIX

exec php vendor/bin/phpunit --fail-on-skipped --fail-on-empty-test-suite --do-not-cache-result "$@"

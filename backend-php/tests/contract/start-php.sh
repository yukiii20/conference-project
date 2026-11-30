#!/usr/bin/env bash
# Retired. This early launcher pointed the PHP backend at conference_cms_test, a database the
# migration must never touch. Start contract servers as described in DEPLOY_PHP.md instead
# (conference_cms_php_test only, NODE_ENV=test plus CMS_TEST_SERVER=1).
echo "tests/contract/start-php.sh is retired; see DEPLOY_PHP.md for the guarded contract server." >&2
exit 1

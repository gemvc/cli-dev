#!/usr/bin/env bash
# Separate validation: full gemvc/library PHPUnit with sibling cli-dev Commands on the autoload path.
# Does not mutate Composer constraints or vendor trees.
set -euo pipefail

CLI_DEV_ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
LIBRARY_ROOT="${GEMVC_LIBRARY_ROOT:-$(cd "$CLI_DEV_ROOT/../gemvc" && pwd)}"
BOOTSTRAP="$CLI_DEV_ROOT/tests/Fixtures/phase5_library_phpunit_bootstrap.php"
PHPUNIT="$LIBRARY_ROOT/vendor/bin/phpunit"

if [[ ! -x "$PHPUNIT" && ! -f "$PHPUNIT" ]]; then
  echo "Library PHPUnit not found at $PHPUNIT" >&2
  exit 2
fi
if [[ ! -f "$BOOTSTRAP" ]]; then
  echo "Missing bootstrap $BOOTSTRAP" >&2
  exit 2
fi

export GEMVC_LIBRARY_ROOT="$LIBRARY_ROOT"
export GEMVC_CLI_DEV_SRC="$CLI_DEV_ROOT/src/Commands"
export GEMVC_CLI_DEV_PATH="$CLI_DEV_ROOT"

# Origin probe (fail closed if vendor wins).
php -r "
putenv('GEMVC_CLI_DEV_SRC=' . getenv('GEMVC_CLI_DEV_SRC'));
require '$LIBRARY_ROOT/vendor/autoload.php';
require '$CLI_DEV_ROOT/tests/Fixtures/phase5_crosspkg_prepend.php';
\$f = (new ReflectionClass(Gemvc\\CLI\\Commands\\AdminSetpassword::class))->getFileName();
if (!is_string(\$f) || !str_starts_with(\$f, '$CLI_DEV_ROOT/src/Commands/')) {
  fwrite(STDERR, \"Origin probe failed: \$f\\n\");
  exit(3);
}
echo \"ORIGIN_OK=\$f\\n\";
"

cd "$LIBRARY_ROOT"
exec php "$PHPUNIT" --no-coverage --bootstrap "$BOOTSTRAP" "$@"

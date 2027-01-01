#!/usr/bin/env bash
# Start the isolated local WordPress environment and always stop it on exit.
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
cleanup() {
  local result=$?
  if ! npm run env:stop; then
    echo 'WordPress environment cleanup failed; run npm run env:stop before quitting OrbStack.' >&2
    if [[ "$result" -eq 0 ]]; then result=1; fi
  fi
  exit "$result"
}
trap cleanup EXIT
npm run env:start
npm run test:wordpress

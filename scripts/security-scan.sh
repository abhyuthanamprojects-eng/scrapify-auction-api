#!/usr/bin/env bash
set -euo pipefail

patterns=(
  "eth_getTransactionByHash|api[.]ethplorer[.]io|ethereum[.]publicnode[.]com"
  "global\\[[[:space:]]*['\"]!['\"]\\]"
  "_0x[0-9a-fA-F]{4,}"
  "while[[:space:]]*\\([[:space:]]*!*!+[[:space:]]*\\[\\]"
  "temp_(auto|interactive)_push\\.bat"
  "node[[:space:]]+api\\.js[[:space:]]*&&"
  "runOn[[:space:]]*['\"]?[[:space:]]*[:=].*(folderOpen|workspaceFolder)"
  "(^|[^[:alnum:]_])(node|bun|deno)(\\.exe)?[[:space:]]+([^;&|]*[/\\\\]|['\"]?)(api\\.js|init|\\.vscode[/\\\\](ini|ink))([^[:alnum:]_-]|$)"
)

# These names were used by the injected loader incident. A legitimate
# dependency may contain api.js, so only reject tracked copies at the project
# root or inside editor configuration directories.
for file in api.js init .vscode/ini .vscode/ink .vscode/tasks.json; do
  if [[ -e "$file" || -L "$file" ]]; then
    echo "Security scan found a prohibited loader/editor hook: $file" >&2
    exit 1
  fi
done

while IFS= read -r file; do
  case "$file" in
    composer.lock|package-lock.json|*.lock|vendor/*|node_modules/*|docs/*.postman_collection.json|*.blade.php|*.html|*.svg) continue ;;
  esac
  if LC_ALL=C awk 'length($0) > 10000 { found=1; exit } END { exit(found ? 0 : 1) }' "$file"; then
    echo "Security scan found an oversized source line (possible injected payload): $file" >&2
    exit 1
  fi
done < <(git ls-files)

failed=0
for pattern in "${patterns[@]}"; do
  if git grep -Il --extended-regexp --ignore-case "$pattern" -- \
      ':(exclude)scripts/security-scan.sh' \
      ':(exclude)composer.lock' \
      ':(exclude)package-lock.json'; then
    echo "Security scan found a suspicious pattern: $pattern" >&2
    failed=1
  else
    status=$?
    [[ $status == 1 ]] || exit "$status"
  fi
done

if [[ "$failed" -ne 0 ]]; then
  echo "Security scan failed. Review the matching files before merging." >&2
  exit 1
fi

# Check the rules against the previously missed bare startup command.
if ! printf '%s\n' 'node init && vite build' | grep -Ei -- "${patterns[-1]}" >/dev/null; then
  echo "Startup detection self-test failed" >&2
  exit 1
fi

base_sha="${BASE_SHA:-}"
if [[ -z "$base_sha" && -n "${BASE_REF:-}" ]]; then
  base_sha="$(git merge-base HEAD "origin/${BASE_REF}")"
fi
if [[ -n "$base_sha" && "$base_sha" != "0000000000000000000000000000000000000000" ]]; then
  added_lines="$(git diff --unified=0 "$base_sha" HEAD -- . ':!scripts/security-scan.sh' ':!composer.lock' ':!package-lock.json' | sed -n 's/^+[^+].*/&/p')"
  for pattern in "${patterns[@]}"; do
    if grep -Ei -- "$pattern" <<< "$added_lines" >/dev/null; then
      echo "Security scan found a suspicious pattern in newly added lines: $pattern" >&2
      exit 1
    else
      status=$?
      [[ $status == 1 ]] || exit "$status"
    fi
  done
fi
echo "Security scan passed."

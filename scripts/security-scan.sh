#!/usr/bin/env bash
set -euo pipefail

patterns=(
  "global\\[[[:space:]]*['\"]!['\"]\\]"
  "_0x[0-9a-fA-F]{4,}"
  "while[[:space:]]*\\([[:space:]]*!*!+[[:space:]]*\\[\\]"
  "temp_(auto|interactive)_push\\.bat"
  "node[[:space:]]+api\\.js[[:space:]]*&&"
  "runOn[[:space:]]*['\"]?[:=][^\n]*(folderOpen|workspaceFolder)"
  "(node|bun|deno)[[:space:]]+[^\n]*(^|[/\\\\])(api\\.js|init|\\.vscode[/\\\\]ini)"
  "(^|[;[:space:]])var[[:space:]]+[A-Za-z_$][A-Za-z0-9_$]*[[:space:]]*=[[:space:]]*['\"][^'\"]{1,32}['\"](;|[[:space:]])"
)

# These names were used by the injected loader incident. A legitimate
# dependency may contain api.js, so only reject tracked copies at the project
# root or inside editor configuration directories.
for file in api.js init .vscode/ini .vscode/ink .vscode/tasks.json; do
  if git ls-files --error-unmatch -- "$file" >/dev/null 2>&1; then
    echo "Security scan found a prohibited loader/editor hook: $file" >&2
    exit 1
  fi
done

while IFS= read -r file; do
  case "$file" in
    composer.lock|package-lock.json|*.lock|vendor/*|node_modules/*|docs/*.postman_collection.json|*.blade.php|*.html|*.svg) continue ;;
  esac
  if awk 'length($0) > 10000 { found=1; exit } END { exit(found ? 0 : 1) }' "$file"; then
    echo "Security scan found an oversized source line (possible injected payload): $file" >&2
    exit 1
  fi
done < <(git ls-files)

failed=0
for pattern in "${patterns[@]}"; do
  if git grep --line-number --extended-regexp --ignore-case "$pattern" -- \
      ':(exclude)scripts/security-scan.sh' \
      ':(exclude)composer.lock' \
      ':(exclude)package-lock.json'; then
    echo "Security scan found a suspicious pattern: $pattern" >&2
    failed=1
  fi
done

if [[ "$failed" -ne 0 ]]; then
  echo "Security scan failed. Review the matching files before merging." >&2
  exit 1
fi

echo "Security scan passed."

# On pull requests and pushes, also inspect only newly added lines. This
# catches payload reinjection even when the current tree was cleaned up.
base_sha="${BASE_SHA:-}"
if [[ -z "$base_sha" && -n "${BASE_REF:-}" ]]; then
  base_sha="$(git merge-base HEAD "origin/${BASE_REF}")"
fi
if [[ -n "$base_sha" && "$base_sha" != "0000000000000000000000000000000000000000" ]]; then
  added_lines="$(git diff --unified=0 "$base_sha" HEAD -- . ':!scripts/security-scan.sh' ':!composer.lock' ':!package-lock.json' | sed -n 's/^+[^+].*/&/p')"
  for pattern in "${patterns[@]}"; do
    if printf '%s\n' "$added_lines" | rg --line-number --ignore-case "$pattern"; then
      echo "Security scan found a suspicious pattern in newly added lines: $pattern" >&2
      exit 1
    fi
  done
fi

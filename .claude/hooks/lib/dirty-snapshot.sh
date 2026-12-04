#!/usr/bin/env bash
# `<sha1 or DELETED>\t<path>` for every dirty non-.md file of the repo $1 (tracked and untracked).
# One `git status`, one `sha1sum` for all files (not one process per file: 2000 dirty files took
# 34 s that way). GIT_OPTIONAL_LOCKS=0: never take index.lock, which would make another session's
# `git add`/`git commit` fail. NUL-separated end to end: `-z` status (a rename is TWO records:
# the new path, then the old one, skipped), `sha1sum --zero --` (no option parsing of a file named
# `-rf.php`, no escaping of a backslash in a name). Paths holding a TAB or newline are skipped.
set -uo pipefail
cd "$1" 2>/dev/null || exit 0
export GIT_OPTIONAL_LOCKS=0
tmp=$(mktemp) || exit 0
trap 'rm -f "$tmp"' EXIT
git -c core.quotePath=false status --porcelain -z --untracked-files=all 2>/dev/null \
  | awk 'BEGIN { RS = "\0" }
         skip { skip = 0; next }
         { st = substr($0, 1, 2); p = substr($0, 4) }
         st ~ /[RC]/ { skip = 1 }
         p == "" || p ~ /\t|\n/ || p ~ /\.md$/ { next }
         st ~ /D/ { printf "D%s%c", p, 0; next }
         { printf "F%s%c", p, 0 }' >"$tmp" || true
tr '\0' '\n' <"$tmp" | sed -n 's/^D/DELETED\t/p'
tr '\0' '\n' <"$tmp" | sed -n 's/^F//p' | tr '\n' '\0' \
  | xargs -0 -r sha1sum --zero -- 2>/dev/null | tr '\0' '\n' | sed -E 's/^([0-9a-f]{40}) [ *]/\1\t/'
exit 0

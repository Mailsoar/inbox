#!/usr/bin/env bash
# Commit message Definition of Done (called by .githooks/commit-msg with the message file).
#
# BLOCKS now:
#   - a SUBJECT holding `$NAME(` or `$VARIABLE`: Forge injects the subject into its deploy script
#     and substitutes its macros in it — `$ACTIVATE_RELEASE()` in a subject failed a production
#     deploy on 2026-09-18 (854bbf97, .claude/workflows.md "Le SUJET du commit").
# WARNS, then BLOCKS from DOD_ENFORCE_FROM (.claude/guards.conf):
#   - trailers `Todo:` (T-NNN present in todo.md, or `n/a: <reason>`) and `Tests:` (a path, or
#     `n/a: <reason>`), in the LAST paragraph with Co-Authored-By (git interpret-trailers reads only
#     that one).
# WARNS only: an apostrophe in the subject (same Forge injection).
# Exempt: Merge… / Revert… / fixup! / squash! subjects.
# Threat model: errors, not malice (.claude/hooks/lib/common.sh).
set -uo pipefail
ROOT=$(git rev-parse --show-toplevel)          # the repo being committed to (maybe a worktree)
TOOLS=$(cd "$(dirname "$(readlink -f "$0")")/.." && pwd)   # the checkout holding the tooling
HOOK_NAME=commit-dod
# guards.conf, the journal: the main checkout's, also when committing/pushing from a worktree.
export CLAUDE_PROJECT_DIR="${CLAUDE_PROJECT_DIR:-$TOOLS}"
source "$TOOLS/.claude/hooks/lib/common.sh"
MSG_FILE="${1:?usage: check-commit-dod.sh <message-file>}"
# Everything from the scissors line on is the `commit -v` diff, not the message.
msg=$(sed '/^# -\{24\} >8 -\{24\}$/,$d' "$MSG_FILE" | grep -v '^#' || true)
subject=$(grep -m1 -v '^[[:space:]]*$' <<<"$msg" || true)
fail=0; warn=""

if grep -qE '\$[A-Za-z_][A-Za-z0-9_]*' <<<"$subject"; then
    echo "commit-msg: REFUSED — the subject contains a \$NAME: Forge substitutes its macros in the subject and a match breaks the production deploy (854bbf97). Reword it; the body may cite it." >&2
    fail=1
fi
grep -qE '^Merge ' <<<"$subject" || ! grep -q "'" <<<"$subject" || warn+="  - apostrophe in the subject (Forge injects the subject into its deploy script; avoid)\n"

if ! grep -qE '^(Merge|Revert|fixup!|squash!)' <<<"$subject"; then
    # --no-divider: a `---` line in the body is not a patch separator here.
    trailers=$(git interpret-trailers --parse --no-divider <<<"$msg" 2>/dev/null || true)
    todo=$(grep -E '^Todo: ' <<<"$trailers" | head -1 | cut -d' ' -f2- || true)
    tests=$(grep -E '^Tests: ' <<<"$trailers" | head -1 | cut -d' ' -f2- || true)
    dod=""
    if [[ -z "$todo" ]]; then dod+="  - missing trailer Todo: T-NNN | n/a: <reason>\n"
    elif [[ "$todo" =~ ^T-[0-9]{3,}$ ]]; then
        # ONE predicate, shared with the review registry's `handle` (AEDA T-081):
        # `todo_item_exists` in .claude/hooks/lib/common.sh. It carries the HEAD fallback and the
        # read-into-a-variable rule, each paid for by an incident — read its comment before touching
        # either caller. ROOT, not INBOX_ROOT: the item is looked for in the repo being committed to.
        todo_item_exists "$todo" "$ROOT" \
            || dod+="  - Todo: $todo is neither a heading of todo.md nor of HEAD:todo.md\n"
    elif ! [[ "$todo" =~ ^n/a:\ .{5,} ]]; then dod+="  - Todo: must be T-NNN or 'n/a: <reason>'\n"; fi
    if [[ -z "$tests" ]]; then dod+="  - missing trailer Tests: <path>|n/a: <reason>\n"
    elif ! [[ "$tests" =~ ^n/a:\ .{5,} ]]; then
        # Free-form is allowed (`tests/X.php --filter=y`, prose); only tokens that LOOK like a
        # repository path are checked, one at a time, without glob expansion.
        found=0
        while read -r p; do
            [[ -z "$p" ]] && continue
            found=1
            [[ -e "$ROOT/${p%%:*}" ]] || git cat-file -e "HEAD:${p%%:*}" 2>/dev/null || dod+="  - Tests: $p does not exist\n"
        done < <(grep -oE '(^|[[:space:]])[A-Za-z0-9_.-]+(/[A-Za-z0-9_.@-]+)+(:[0-9:A-Za-z_]+)?' <<<"$tests" | sed -E 's/^[[:space:]]+//')
        (( found )) || dod+="  - Tests: names no repository path (e.g. tests/Feature/XTest.php) — or write 'n/a: <reason of 5+ chars>'\n"
    fi
    if [[ -n "$dod" ]]; then
        if guard_enforced DOD_ENFORCE_FROM; then
            printf 'commit-msg: REFUSED — Definition of Done (trailers in the last paragraph, with Co-Authored-By):\n%b' "$dod" >&2; fail=1
        else
            warn+="$dod  (warning until $(guard_conf DOD_ENFORCE_FROM ?), then refused)\n"
        fi
    fi
fi

[[ -n "$warn" ]] && printf 'commit-msg: warning\n%b' "$warn" >&2
hook_log "subject='${subject:0:60}' fail=$fail warn=$([[ -n "$warn" ]] && echo yes || echo no)"
exit $fail

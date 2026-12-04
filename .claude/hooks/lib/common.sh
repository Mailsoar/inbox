#!/usr/bin/env bash
# Shared helpers for every inbox Claude Code hook and git hook.
#
# Ported from AEDA (/home/forge/local.myaeda.com) on 2026-12-04. Ticket numbers written
# « AEDA T-NNN » in the comments of ported files refer to AEDA's backlog, not to inbox's todo.md:
# they are kept because each one names the incident a rule comes from.
#
# THREAT MODEL — ERRORS, NOT MALICE. These hooks catch a session that forgets a step, misreads a
# rule or runs a destructive command by habit. They do not stop an agent that sets out to get
# round them: it has the same filesystem rights as the hook, can edit the journal, the registry
# and the hooks themselves. Reviews that re-open "but the log is forgeable" are answered here.
#
# Rules every function follows (each is a failure that happened on the project this came from):
#   - never `cmd | grep -q` under pipefail: grep exits on the first match, the writer gets SIGPIPE,
#     and the pipeline reports FAILURE for a match. Read into a variable, then grep a herestring.
#   - every function ends with `return 0` (a predicate excepted): under `set -e` a function whose
#     last statement is a false test kills the calling hook silently.
#   - logging can never fail the hook, and does not depend on git.

INBOX_ROOT="${CLAUDE_PROJECT_DIR:-$(git rev-parse --show-toplevel 2>/dev/null || pwd)}"
INBOX_STATE="$INBOX_ROOT/.claude/state"
# The MAIN checkout's state, also from a worktree: .claude/state/ is gitignored, so a worktree has
# its own empty one. git's common dir is the main checkout's .git; its parent is the main checkout.
INBOX_MAIN_ROOT=$(common=$(git -C "$INBOX_ROOT" rev-parse --path-format=absolute --git-common-dir 2>/dev/null) && dirname "$common" || printf '%s' "$INBOX_ROOT")
INBOX_MAIN_STATE="$INBOX_MAIN_ROOT/.claude/state"

# Values from .claude/guards.conf (KEY=VALUE lines); defaults when the file or the key is absent.
guard_conf() {
    local key="$1" default="$2" line
    line=$(grep -E "^${key}=" "$INBOX_ROOT/.claude/guards.conf" 2>/dev/null | tail -1 || true)
    if [[ -n "$line" ]]; then printf '%s' "${line#*=}"; else printf '%s' "$default"; fi
    return 0
}

# today >= the YYYY-MM-DD date in guards.conf key $1 → enforce (0), else warn-only (1).
guard_enforced() {
    local from
    from=$(guard_conf "$1" "9999-12-31")
    [[ "$(date -u +%F)" > "$from" || "$(date -u +%F)" == "$from" ]] && return 0
    return 1
}

# Append one line to today's journal. Never fails, never writes to stdout.
# ONE LINE PER DECISION: the journal is grepped line by line, so every caller's free text is
# flattened, stripped of control bytes and bounded HERE (600 bytes; iconv drops a multi-byte
# character cut in half by the bound).
hook_log() {
    local dir="$INBOX_STATE" file msg
    mkdir -p "$dir" 2>/dev/null || dir="${TMPDIR:-/tmp}"
    file="$dir/hooks-$(date -u +%F).log"
    msg=$(tr '\n\r\t' '   ' <<<"$*" | tr -d '[:cntrl:]' | cut -c1-600 | iconv -f UTF-8 -t UTF-8 -c 2>/dev/null)
    printf '%s [%s] %s\n' "$(date -u +%FT%TZ)" "${HOOK_NAME:-hook}" "$msg" >>"$file" 2>/dev/null || true
    # 14-day retention.
    find "$dir" -maxdepth 1 -name 'hooks-*.log' -mtime +14 -delete 2>/dev/null || true
    return 0
}

# Missing tool → log + message on stderr; caller decides (usually: allow, a hook that cannot check
# must not wedge the session, and says so).
require_tools() {
    local t missing=""
    for t in "$@"; do command -v "$t" >/dev/null 2>&1 || missing="$missing $t"; done
    if [[ -n "$missing" ]]; then
        hook_log "missing tools:$missing — check skipped"
        echo "[inbox-hook ${HOOK_NAME:-}] cannot check: missing$missing (skipped, logged)" >&2
        return 1
    fi
    return 0
}

# JSON field from the hook payload held in $HOOK_INPUT.
payload() {
    jq -r "$1 // empty" <<<"${HOOK_INPUT:-}" 2>/dev/null || true
    return 0
}

# Is T-NNN a live item? (0 = yes)  todo_item_exists <T-NNN> <repo root>
# Shared by scripts/check-commit-dod.sh and scripts/review-registry.sh `handle`: ONE predicate.
#  1. HEAD fallback: the commit that FINISHES a task deletes its heading (CLAUDE.md, flow step 7),
#     so an id present only at HEAD:todo.md counts — without it the guard refuses that very commit.
#  2. The blob is read into a variable, never piped into `grep -q` (SIGPIPE under pipefail).
#  3. It cannot tell "no such item" from "cannot tell": both are non-zero, deliberately (fail
#     closed). Never invert this predicate to ask "is it gone?": write another one.
#  ⚠️ Evaluated once, at write time: a `todo:T-NNN` status in the review registry keeps pointing at
#  an item that the finishing commit later deletes. That is the normal path, not an edge case.
todo_item_exists() {
    local id="${1:-}" root="${2:-}" head_todo
    [[ -n "$root" ]] || { hook_log "todo_item_exists: no root given for ${id:-<no id>}"; return 1; }
    [[ "$id" =~ ^T-[0-9]{3,}$ ]] || return 1
    grep -qE "^## ${id}( |\$)" "$root/todo.md" 2>/dev/null && return 0
    head_todo=$(git -C "$root" show HEAD:todo.md 2>/dev/null || true)
    [[ -n "$head_todo" ]] || return 1
    grep -qE "^## ${id}( |\$)" <<<"$head_todo"
}

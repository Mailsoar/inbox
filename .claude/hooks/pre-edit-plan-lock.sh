#!/usr/bin/env bash
# PreToolUse (Edit|Write|MultiEdit|NotebookEdit): no application code without this session's plan
# OPEN (plan-lib.sh › approved_plan_open). Exempt: prose, plans/, the tooling (plan-lib.sh ›
# path_needs_plan), paths outside the repo. A file outside the plan's "Fichiers prévus" is an
# alert, not a refusal. Warn-only until PLAN_LOCK_ENFORCE_FROM (.claude/guards.conf).
# Bypass (incident, trivial fix): scripts/plan-bypass.sh "<reason>" <session_id> — 2 h, journaled.
# Bash writes (sed -i, heredocs) are not seen here: post-bash-tree-check.sh alerts on those.
# Threat model: errors, not malice (lib/common.sh).
set -uo pipefail
HOOK_NAME=plan-lock
DIR="$(dirname "$0")"
source "$DIR/lib/common.sh"
source "$DIR/plan-lib.sh"
HOOK_INPUT=$(cat)
require_tools jq || exit 0
sid=$(payload .session_id)
path=$(payload .tool_input.file_path); [[ -z "$path" ]] && path=$(payload .tool_input.notebook_path)
[[ -z "$path" || ! "$sid" =~ ^[A-Za-z0-9_-]+$ ]] && exit 0
rel=$(rel_repo_path "$path")
path_needs_plan "$rel" || exit 0
# A lock that cannot keep its state (approved.json, bypass) cannot be satisfied: fail open, logged.
if ! mkdir -p "$INBOX_STATE/sessions" "$INBOX_STATE/bypass" 2>/dev/null || [[ ! -w "$INBOX_STATE/sessions" ]]; then
    hook_log "state not writable — plan lock skipped for $rel"
    exit 0
fi

if reason=$(bypass_active "$sid"); then
    hook_log "bypass ($reason) session ${sid:0:8}: $rel"
    exit 0
fi

if plan=$(approved_plan_open "$sid"); then
    if ! grep -qxF "$rel" <<<"$(plan_files "$(cat "$INBOX_ROOT/$plan")")"; then
        hook_log "outside plan $plan: $rel"
        hook_alert "plan-lock: $rel is not under 'Fichiers prévus' of $plan (hors plan) — allowed; add it to the plan if it belongs there."
    else
        hook_log "allowed by $plan: $rel"
    fi
    exit 0
fi

msg="plan-lock: no OPEN plan for this session (id $sid) — writing $rel needs an approved plan copied to plans/T-NNN-*.md (status: approved, same text) and linked from todo.md. Incident or trivial fix: scripts/plan-bypass.sh \"<reason>\" $sid (2 h, journaled)."
if guard_enforced PLAN_LOCK_ENFORCE_FROM; then
    hook_log "refused: $rel (session ${sid:0:8})"
    hook_deny "$msg"
else
    hook_log "warned: $rel (session ${sid:0:8})"
    hook_alert "$msg (warning until $(guard_conf PLAN_LOCK_ENFORCE_FROM ?), then refused)"
fi
exit 0

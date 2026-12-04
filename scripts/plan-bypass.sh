#!/usr/bin/env bash
# Open a 2-hour bypass of the plan lock for one session (incident, trivial fix): journaled, and
# the reason is what makes it deliberate. The session id is printed in the plan-lock message.
#   scripts/plan-bypass.sh "<reason>" <session_id>
# Threat model: errors, not malice (.claude/hooks/lib/common.sh).
set -uo pipefail
ROOT="${CLAUDE_PROJECT_DIR:-$(git rev-parse --show-toplevel)}"
reason="${1:-}"; sid="${2:-}"
[[ ${#reason} -ge 5 ]] || { echo "plan-bypass: give a reason (5+ chars)" >&2; exit 1; }
[[ "$sid" =~ ^[A-Za-z0-9_-]+$ ]] || { echo "plan-bypass: session id required (shown in the plan-lock message)" >&2; exit 1; }
mkdir -p "$ROOT/.claude/state/bypass"
f="$ROOT/.claude/state/bypass/$sid.json"
jq -n --arg r "$reason" --argjson u $(( $(date +%s) + 7200 )) '{reason:$r, until:$u, created_at:(now|todate)}' >"$f.tmp" && mv "$f.tmp" "$f" \
    || { echo "plan-bypass: could not write $f" >&2; exit 1; }
HOOK_NAME=plan-bypass; source "$ROOT/.claude/hooks/lib/common.sh"; hook_log "opened for ${sid:0:8}: $reason"
echo "plan-bypass: open for 2 h (session ${sid:0:8}): $reason"

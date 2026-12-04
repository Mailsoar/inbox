#!/usr/bin/env bash
# PostToolUse (ExitPlanMode): fires only on approval (captured payload: tool_response =
# {plan, filePath, isAgent}, no "approved" wording). Records, for THIS session, the hash of the
# approved text and its todo id, then tells the session what makes it OPEN (AEDA T-035).
# Threat model: errors, not malice (lib/common.sh).
set -uo pipefail
HOOK_NAME=plan-approved
DIR="$(dirname "$0")"
source "$DIR/lib/common.sh"
source "$DIR/plan-lib.sh"
HOOK_INPUT=$(cat)
require_tools jq || exit 0
sid=$(payload .session_id)
[[ "$sid" =~ ^[A-Za-z0-9_-]+$ ]] || { hook_log "no usable session_id"; exit 0; }
text=$(payload .tool_response.plan)
[[ -z "$text" ]] && { hook_log "approval without plan text"; exit 0; }
todo=$(plan_front todo <<<"$text")
hash=$(plan_hash_text <<<"$text")
d=$(session_dir "$sid"); mkdir -p "$d"
jq -n --arg h "$hash" --arg t "$todo" --arg f "$(payload .tool_response.filePath)" \
    '{hash:$h, todo:$t, filePath:$f, approved_at:(now|todate)}' >"$d/approved.json.tmp" \
    && mv "$d/approved.json.tmp" "$d/approved.json" || { hook_log "cannot write approved.json"; exit 0; }
hook_log "approved ${todo:-?} hash ${hash:0:12} session ${sid:0:8}"
msg="Plan approved (${todo:-no todo id}). To OPEN it for code edits: copy it to plans/${todo:-T-NNN}-<slug>.md with 'status: approved' and 'approved_at', body unchanged (hash ${hash:0:12}); link it in todo.md on a line of its own (→ plans/…); commit the plan alone (docs-only) before the code."
jq -n --arg m "$msg" '{hookSpecificOutput:{hookEventName:"PostToolUse", additionalContext:$m}}'
exit 0

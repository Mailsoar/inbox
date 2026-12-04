#!/usr/bin/env bash
# PreToolUse (ExitPlanMode): refuse to present a plan for approval while a mandatory section of
# plans/_TEMPLATE.md is missing or empty (AEDA T-035).
# The plan is read FROM DISK (tool_input.planFilePath): the captured payload showed tool_input.plan
# can be stale — prepared before a Write to the same file in the same turn landed.
# Warn-only until PLAN_LOCK_ENFORCE_FROM (.claude/guards.conf). Threat model: errors, not malice.
set -uo pipefail
HOOK_NAME=plan-exit-check
DIR="$(dirname "$0")"
source "$DIR/lib/common.sh"
source "$DIR/plan-lib.sh"
HOOK_INPUT=$(cat)
require_tools jq || exit 0
f=$(payload .tool_input.planFilePath)
if [[ -n "$f" && -f "$f" ]]; then text=$(cat "$f"); else text=$(payload .tool_input.plan); fi
[[ -z "$text" ]] && { hook_log "no plan text in payload"; exit 0; }

missing=$(plan_missing_sections "$text")
todo=$(plan_front todo <<<"$text")
[[ "$todo" =~ ^T-[0-9]{3,}$ ]] || missing+=$'\n'"frontmatter todo: T-NNN"
missing=$(grep -v '^$' <<<"$missing" || true)
[[ -z "$missing" ]] && { hook_log "plan ok (${todo})"; exit 0; }

msg="Plan incomplete — plans/_TEMPLATE.md requires (missing or empty): $(tr '\n' ';' <<<"$missing" | sed 's/;$//; s/;/; /g')."
if guard_enforced PLAN_LOCK_ENFORCE_FROM; then
    hook_log "refused incomplete plan: $(tr '\n' ',' <<<"$missing")"
    hook_deny "$msg Complete it, then present it again."
else
    hook_log "warned incomplete plan: $(tr '\n' ',' <<<"$missing")"
    hook_alert "$msg (warning until $(guard_conf PLAN_LOCK_ENFORCE_FROM ?), then refused)"
fi
exit 0

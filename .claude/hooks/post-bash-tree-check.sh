#!/usr/bin/env bash
# PostToolUse (Bash): the plan lock sees Edit/Write only; a write made through Bash (sed -i, a
# heredoc, cp) bypasses it. This compares the dirty files after the call with the snapshot taken
# before it (pre-bash-record-head.sh) and ALERTS — never blocks, the write already happened —
# when a file that needs a plan changed while this session has no open plan, or changed outside
# its plan. In this shared checkout the change may come from another session: the alert says so.
# Threat model: errors, not malice (lib/common.sh).
set -uo pipefail
HOOK_NAME=tree-check
DIR="$(dirname "$0")"
source "$DIR/lib/common.sh"
source "$DIR/plan-lib.sh"
HOOK_INPUT=$(cat)
require_tools jq git || exit 0
id=$(payload .tool_use_id); sid=$(payload .session_id)
[[ "$id" =~ ^[A-Za-z0-9_-]+$ && "$sid" =~ ^[A-Za-z0-9_-]+$ ]] || exit 0
snap="$INBOX_STATE/snap/$id"
[[ -e "$snap" ]] || exit 0
before=$(cat "$snap"); rm -f "$snap"

after=$("$DIR/lib/dirty-snapshot.sh" "$INBOX_ROOT" 2>/dev/null || true)
# Changed = a line of `after` not in `before` (new content, new file, deletion), or a path of
# `before` absent from `after` whose file now differs from the snapshot (reverted, removed) —
# not one that only became clean with the same content (committed during the call).
changed=$( { awk -F'\t' 'NR==FNR {seen[$0]=1; next} !($0 in seen) {print $2}' <(printf '%s\n' "$before") <(printf '%s\n' "$after")
             awk -F'\t' 'NR==FNR {now[$2]=1; next} !($2 in now) && $2 != "" {print $1 "\t" $2}' <(printf '%s\n' "$after") <(printf '%s\n' "$before") \
               | while IFS=$'\t' read -r h f; do
                   if [[ ! -e "$INBOX_ROOT/$f" ]]; then [[ "$h" != DELETED ]] && printf '%s\n' "$f"
                   elif [[ "$h" == DELETED || "$(sha1sum <"$INBOX_ROOT/$f" | cut -c1-40)" != "$h" ]]; then printf '%s\n' "$f"; fi
                 done; } \
          | while IFS= read -r f; do [[ -n "$f" ]] && path_needs_plan "$f" && printf '%s\n' "$f"; done || true)
changed=${changed%$'\n'}
[[ -z "$changed" ]] && exit 0

if reason=$(bypass_active "$sid"); then hook_log "bash writes under bypass ($reason): $(tr '\n' ' ' <<<"$changed")"; exit 0; fi
if plan=$(approved_plan_open "$sid"); then
    planned=$(plan_files "$(cat "$INBOX_ROOT/$plan")")
    outside=$(grep -vxF -f <(printf '%s\n' "$planned") <<<"$changed" || true)
    [[ -z "$outside" ]] && exit 0
    msg="tree-check: changed during this Bash call, outside 'Fichiers prévus' of $plan: $(tr '\n' ' ' <<<"$outside")(may come from another session)."
else
    msg="tree-check: changed during this Bash call with NO open plan for this session (id $sid): $(tr '\n' ' ' <<<"$changed")— edits through Bash are not exempt from the plan lock (may come from another session; bypass: scripts/plan-bypass.sh \"<reason>\" $sid)."
fi
hook_log "$msg"
jq -n --arg m "$msg" '{hookSpecificOutput:{hookEventName:"PostToolUse", additionalContext:$m}}'
exit 0

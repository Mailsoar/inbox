#!/usr/bin/env bash
# SessionStart reminders. Silent when there is nothing to say; always exits 0; one additionalContext
# for all of them, each journaled on its own line.
#  1. core.hooksPath does not point at THIS checkout's .githooks: the git hooks (commit-msg, pre-commit,
#     pre-push gate) do not run. Typical after a new Forge release directory.
#  2. The site symlink (/home/forge/inbox-dev.myaeda.com/current) does not resolve to this checkout:
#     a Forge deployment moved the live site elsewhere and this tree is no longer what is served.
#  3. bootstrap/cache/config.php exists: the test suite would ignore phpunit.xml and run on the live
#     database (the Bash guard refuses the run; this says it before anyone tries).
#  4. The whole-codebase audit is due: 30 days or more since the last FULL one recorded by /audit
#     (lines opening on a YYYY-MM-DD date in .claude/state/audit-YYYY-MM), or none recorded. The method
#     and the record format live in ONE place, .claude/commands/audit.md.
# Threat model: errors, not malice (lib/common.sh).
source "$(dirname "$0")/lib/common.sh"
HOOK_NAME=session-start-reminders
notes=()
root=$(realpath -m "$INBOX_ROOT")

# ── 1. git hooks wired? ─────────────────────────────────────────────────────────────────────────
hp=$(git -C "$INBOX_ROOT" config --get core.hooksPath 2>/dev/null || true)
if [[ "$(realpath -m "${hp:-/nonexistent}")" != "$root/.githooks" ]]; then
    notes+=("The git hooks of this checkout are NOT active: core.hooksPath is '${hp:-unset}', not $root/.githooks — commit-msg, pre-commit and the pre-push review gate do not run. Tell the user in French and give them the command to run themselves: git -C $root config core.hooksPath $root/.githooks (the Bash guard refuses a core.hooksPath change made by Claude).")
fi
hook_log "hooksPath reminder: ${hp:-unset}"

# ── 2. is this checkout the one served? ─────────────────────────────────────────────────────────
site=/home/forge/inbox-dev.myaeda.com/current
if [[ -L "$site" ]]; then
    served=$(realpath -m "$site")
    if [[ "$served" != "$root" ]]; then
        notes+=("This checkout ($root) is NOT the live dev site: $site points at $served (a Forge deployment moved it?). Edits here are not served, and the review state (.claude/state, .claude/reviews) lives in this directory only. Tell the user in French before working, and ask which checkout to use.")
    fi
    hook_log "served-checkout reminder: $served"
else
    # No symlink at all: the site moved (Forge renamed its folder) or is gone — say it, do not stay
    # silent (review of 81416e6, HIGH).
    notes+=("$site is not a symlink: the dev site has moved or no longer exists, so it is unknown whether this checkout ($root) is served. Tell the user in French before working, and ask which checkout to use.")
    hook_log "served-checkout reminder: no symlink at $site"
fi

# ── 3. cached configuration ─────────────────────────────────────────────────────────────────────
if [[ -f "$INBOX_ROOT/bootstrap/cache/config.php" ]]; then
    notes+=("bootstrap/cache/config.php exists: the test suite would ignore phpunit.xml and run on the LIVE database inbox (RefreshDatabase wipes it). The Bash guard refuses every test run until « php artisan config:clear » has been run; say so in French if a test run is planned.")
    hook_log "config-cache reminder: said"
fi

# ── 4. the whole-codebase audit ─────────────────────────────────────────────────────────────────
today=$(date +%F)
last=""; bad_date=""
while IFS= read -r d; do
    [[ "$(date -d "$d" +%F 2>/dev/null)" == "$d" ]] || { bad_date="$d"; continue; }   # impossible date
    [[ "$d" > "$today" ]] && { bad_date="$d"; continue; }                               # future date
    [[ -z "$last" || "$d" > "$last" ]] && last="$d"
done < <(grep -hoE '^[0-9]{4}-[0-9]{2}-[0-9]{2}( |$)' "$INBOX_MAIN_STATE"/audit-[0-9][0-9][0-9][0-9]-[0-9][0-9] 2>/dev/null | tr -d ' ')
audit_note=""
if [[ -n "$bad_date" ]]; then
    audit_note="A whole-codebase audit record is unreadable (a date in the future or impossible: $bad_date in $INBOX_MAIN_STATE/audit-YYYY-MM): fix the record, and tell the user in French; offer /audit if it is due."
elif [[ -z "$last" ]]; then
    audit_note="No whole-codebase audit has been recorded ($INBOX_MAIN_STATE/audit-YYYY-MM). At the first opportunity, remind the user in French and offer to launch /audit (.claude/commands/audit.md)."
else
    due=$(date -d "$last + 30 days" +%F 2>/dev/null)
    if [[ -z "$due" || ! "$today" < "$due" ]]; then
        audit_note="The whole-codebase audit is due: the last full one ran on $last (next due $due). At the first opportunity, remind the user in French and offer to launch /audit (.claude/commands/audit.md)."
    fi
fi
hook_log "audit reminder: ${audit_note:+said}${audit_note:-silent}${last:+ (last $last)}"
[[ -n "$audit_note" ]] && notes+=("$audit_note")

(( ${#notes[@]} == 0 )) && exit 0
# Without jq the JSON envelope cannot be built: plain stdout is still added to a SessionStart context.
if ! command -v jq >/dev/null 2>&1; then printf '%s\n' "${notes[@]}"; exit 0; fi
printf '%s\n' "${notes[@]}" | jq -Rs '{hookSpecificOutput: {hookEventName: "SessionStart", additionalContext: .}}'
exit 0

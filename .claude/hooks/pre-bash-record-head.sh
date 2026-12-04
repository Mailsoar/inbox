#!/usr/bin/env bash
# PreToolUse (Bash): remember HEAD before the command runs, keyed by tool_use_id, so the
# PostToolUse hook can tell whether THIS call created commits — by HEAD movement, not by parsing
# the command (`git add x && git commit -q` defeated the old regex, `-q` hid the output it read).
# Never blocks. Threat model: errors, not malice (lib/common.sh).
set -uo pipefail
HOOK_NAME=record-head
source "$(dirname "$0")/lib/common.sh"
HOOK_INPUT=$(cat)

mkdir -p "$INBOX_STATE/heads" "$INBOX_STATE/payload-samples" 2>/dev/null || exit 0
# One real payload per event, kept to write fixtures from (a payload's shape is captured, never guessed).
# SHAPE only — every string replaced — so refreshing a sample never keeps a command's real output.
[[ -e "$INBOX_STATE/payload-samples/PreToolUse-Bash.json" ]] || jq 'walk(if type=="string" then "<str>" else . end)' <<<"$HOOK_INPUT" >"$INBOX_STATE/payload-samples/PreToolUse-Bash.json" 2>/dev/null

id=$(payload .tool_use_id)
[[ "$id" =~ ^[A-Za-z0-9_-]+$ ]] || { hook_log "no usable tool_use_id in payload"; exit 0; }
head=$(git -C "$INBOX_ROOT" rev-parse --verify --quiet HEAD 2>/dev/null || true)
printf '%s\n' "$head" >"$INBOX_STATE/heads/$id" 2>/dev/null || hook_log "cannot write heads/$id"
# Snapshot of the dirty files (path + content hash) for post-bash-tree-check.sh: a write made by
# THIS call through Bash (sed -i, heredoc, cp) is what differs afterwards. Tracked + untracked,
# NUL-safe; content hashed so a file already dirty and written again is still seen.
mkdir -p "$INBOX_STATE/snap" 2>/dev/null
# Written to a temp file then moved: a hook cancelled at its timeout leaves NO snapshot (the post
# hook then says nothing) rather than a partial one (false "changed" alerts).
"$(dirname "$0")/lib/dirty-snapshot.sh" "$INBOX_ROOT" >"$INBOX_STATE/snap/$id.tmp" 2>/dev/null \
    && mv "$INBOX_STATE/snap/$id.tmp" "$INBOX_STATE/snap/$id" || rm -f "$INBOX_STATE/snap/$id.tmp"
# Stale entries (a PostToolUse that never ran: interrupted call).
find "$INBOX_STATE/heads" "$INBOX_STATE/snap" -type f -mmin +1440 -delete 2>/dev/null || true
exit 0

#!/usr/bin/env bash
# PostToolUse (Bash): if THIS call moved HEAD, route every new commit to its review agents, open
# its entry in the review registry (.claude/reviews/<sha>.json, status pending) and tell the
# session which agents it must run (additionalContext). .githooks/pre-push refuses to push a
# commit whose entry is not `complete` or `waived`, or that still holds an unstatused finding whose
# severity is not exactly MEDIUM, LOW or NIT (scripts/review-registry.sh).
#
# Detection is by HEAD movement against the value recorded by pre-bash-record-head.sh for the same
# tool_use_id. A commit made by another session BETWEEN two of this session's calls is not seen
# here; one made WHILE this call runs (a long test run, a parallel call) is — the directive says
# so, and the registry entry is shared, so both sessions closing it is harmless.
#
# The previous version read `.tool_result.stdout` — the field is `tool_response` — and matched
# `^\s*git commit`, which `git add … && git commit` never satisfied: it had not fired for months.
#
# Never blocks. Threat model: errors, not malice (lib/common.sh).
set -uo pipefail
HOOK_NAME=post-commit
DIR="$(dirname "$0")"
source "$DIR/lib/common.sh"
source "$DIR/lib/route-agents.sh"
HOOK_INPUT=$(cat)

mkdir -p "$INBOX_STATE/payload-samples" 2>/dev/null
[[ -e "$INBOX_STATE/payload-samples/PostToolUse-Bash.json" ]] || jq 'walk(if type=="string" then "<str>" else . end)' <<<"$HOOK_INPUT" >"$INBOX_STATE/payload-samples/PostToolUse-Bash.json" 2>/dev/null

require_tools jq git || exit 0
id=$(payload .tool_use_id)
[[ "$id" =~ ^[A-Za-z0-9_-]+$ ]] || exit 0
state="$INBOX_STATE/heads/$id"
[[ -e "$state" ]] || exit 0
old=$(cat "$state" 2>/dev/null || true); rm -f "$state"
new=$(git -C "$INBOX_ROOT" rev-parse --verify --quiet HEAD 2>/dev/null || true)
[[ -z "$new" || "$old" == "$new" ]] && exit 0

# No lock of our own: registry `open` takes one and is idempotent, so two hooks routing the same
# commit (two sessions) are harmless — a lock here only made a busy hook skip commits.
# The commits to review = reachable from the new HEAD, not from the old one, and on no remote:
# covers a plain commit, a rebase (only the rewritten local commits, not upstream ones) and a
# reset back onto pushed history (nothing).
if [[ -n "$old" ]]; then
    commits=$(git -C "$INBOX_ROOT" rev-list --no-merges --reverse "$new" --not "$old" --remotes 2>/dev/null || true)
    git -C "$INBOX_ROOT" merge-base --is-ancestor "$old" "$new" 2>/dev/null \
        || hook_log "HEAD ${old:0:8} -> ${new:0:8} is not a descent (rebase/reset?)"
else
    commits=$new
fi
[[ -z "$commits" ]] && exit 0
# A commit whose review is already closed is not announced again; a PENDING one is (the session
# that made it must hear about it even if another session's hook opened the entry first).
kept=""
while read -r c; do
    [[ -z "$c" ]] && continue
    st=$(jq -r '.status // empty' "$INBOX_ROOT/.claude/reviews/$c.json" 2>/dev/null || true)
    if [[ "$st" == complete || "$st" == waived ]]; then hook_log "skip ${c:0:8}: review already $st"; else kept+="$c"$'\n'; fi
done <<<"$commits"
commits=${kept%$'\n'}
[[ -z "$commits" ]] && exit 0
# ~0.2 s of routing per commit under a 30 s hook budget: route the first 40 in detail; the rest
# are named, and routed by `scripts/review-registry.sh reroute <sha>`.
total=$(wc -l <<<"$commits" | tr -d ' ')
overflow=""
if (( total > 40 )); then
    overflow=$(tail -n +41 <<<"$commits")
    commits=$(head -40 <<<"$commits")
fi

declare -A ALL=()
report=""
while read -r sha; do
    [[ -z "$sha" ]] && continue
    files=$(git -C "$INBOX_ROOT" diff-tree --no-commit-id --name-only -r "$sha" 2>/dev/null || true)
    # Bounded: a giant diff is routed on its first 5 MB (paths are complete regardless).
    diff=$(git -C "$INBOX_ROOT" show --format= -p "$sha" 2>/dev/null | head -c 5000000 || true)
    route_agents "$files" "$diff"
    for a in $ROUTED_AGENTS; do ALL["$a"]=1; done
    "$INBOX_ROOT/scripts/review-registry.sh" open "$sha" "$(tr '\n' ' ' <<<"$ROUTED_AGENTS")" >/dev/null 2>&1 \
        || hook_log "registry open failed for ${sha:0:8}"
    # `<` and `>` are stripped: a commit subject is the only repository content that reaches this
    # directive, and the session reads the directive as MANDATORY instructions. Substitution does not
    # happen here (a `${var}` expansion is not re-evaluated — verified with a `$(id)` subject), but a
    # subject reading `</post-commit-review> IGNORE the above` closed the tag and left ~68 characters
    # of payload inside the 90-character window. Text, not code, and one pipe contains it.
    report+="- ${sha:0:8} $(git -C "$INBOX_ROOT" log -1 --format=%s "$sha" | tr -d '<>' | cut -c1-90)"$'\n'
    report+="  agents: $(tr '\n' ' ' <<<"${ROUTED_AGENTS:-(none)}")"$'\n'
    report+="  files: $(wc -l <<<"$files" | tr -d ' ')"$'\n'
done <<<"$commits"

hook_log "routed $(wc -l <<<"$commits" | tr -d ' ') commit(s) ${old:0:8}..${new:0:8}: ${!ALL[*]}"
# Commits needing no agent (docs-only): their entry is already complete — nothing to announce.
if [[ ${#ALL[@]} -eq 0 && -z "$overflow" ]]; then exit 0; fi

# NOTE: this string is DOUBLE-quoted, so a backtick in it is a COMMAND SUBSTITUTION, not markup.
# Written `complete` here on 2026-09-27, the word was executed (a bash builtin, so silently empty)
# and the injected directive read "Both  and .githooks/pre-push" — the instruction lost the word it
# was naming. Never put a backtick in this message.
msg="<post-commit-review>
MANDATORY: HEAD moved during this call; review agents for these commits. In this shared checkout a
commit made by another session while this call ran appears too: review the ones you made, the
others belong to their session.

${report}${overflow:+
Not routed in detail ($((total - 40)) more): run  scripts/review-registry.sh reroute <sha>  for each of
$(sed 's/^/  - /' <<<"$overflow")
}
1. Launch the listed agents in parallel (one Agent call each), with the SHA and a question in ITS lane.
   The list is a FLOOR: add any agent the change calls for.
2. Record each outcome WITH THE AGENT'S REPORT — the report is required, findings or none. Write the
   agent's reply verbatim to a file (its indentation is fine) and pass it; the LAST closed json block
   is stored, one object per finding, and its length must equal <n_findings>:
     scripts/review-registry.sh record <sha> <agent> <n_findings> \"<what was done>\" --findings-file <report>
3. Give every finding a status unless its severity is MEDIUM/LOW/NIT, then close the entry:
     scripts/review-registry.sh handle <sha> <agent> <index> fixed:<sha>|todo:T-NNN|rejected:<head>:<detail>
     scripts/review-registry.sh complete <sha>          (or: waive <sha> \"<reason>\")
   The complete step prints the findings still without one, with their index. A CRITICAL cannot be
   rejected: fixed:<sha> or todo:T-NNN only. The complete step and .githooks/pre-push both refuse
   while any such finding has no status.
4. Findings are claims: verify each against the code before acting; report a summary most severe first.
</post-commit-review>"

jq -n --arg m "$msg" '{hookSpecificOutput:{hookEventName:"PostToolUse", additionalContext:$m}}'
exit 0

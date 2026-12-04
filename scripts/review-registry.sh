#!/usr/bin/env bash
# Review registry: one JSON file per commit under .claude/reviews/<sha>.json (gitignored, local to
# this machine). The post-commit hook creates it `pending` with the agents the routing requires;
# the session records each agent's outcome and closes it; .githooks/pre-push refuses to push a
# commit that is neither `complete` nor `waived`, or that still holds a finding whose severity is not
# exactly MEDIUM/LOW/NIT without a status.
#
#   review-registry.sh open <sha> "<agent> <agent>..."      (hook; no-op if it exists)
#   review-registry.sh record <sha> <agent> <n_findings> "<what was done>" --findings-file <report>
#                                                  the report's LAST closed fenced json block is
#                                                  kept as handled[]; the report is ALWAYS required
#                                                  (a clean review is an empty array, not no block)
#   review-registry.sh handle <sha> <agent> <index> <fixed:SHA|todo:T-NNN|rejected:HEAD:DETAIL>
#   review-registry.sh complete <sha>                          (refuses if a required agent is missing)
#   review-registry.sh waive <sha> "<reason>"
#   review-registry.sh reroute <sha>                           (route a commit the hook missed)
#   review-registry.sh status [<rev-range>]                    (default origin/main..HEAD)
#
# Fails loudly (exit 1 + message) whenever it wrote nothing. Threat model: errors, not malice —
# see .claude/hooks/lib/common.sh.
set -uo pipefail

ROOT="${CLAUDE_PROJECT_DIR:-$(git rev-parse --show-toplevel)}"
DIR="$ROOT/.claude/reviews"
mkdir -p "$DIR"
# Truncated, because a refusal names each blocking finding and a scenario from the security lane
# routinely quotes the offending literal — this journal lives 14 days. The newlines are flattened by
# hook_log itself, which is where that invariant belongs (every caller passes free text).
die() { echo "review-registry: $*" >&2
       # No bounding here: hook_log flattens, strips controls and bounds, and it is the only place
       # that should. Cutting here too is what produced a journal naming one blocking finding where
       # the previous form named two.
       declare -F hook_log >/dev/null && HOOK_NAME=review-registry hook_log "REFUSED: $*"
       exit 1; }
# todo_item_exists(): ONE predicate, shared with scripts/check-commit-dod.sh (AEDA T-081). Read its
# comment before touching either caller — it carries the HEAD fallback and the read-into-a-variable
# rule, each paid for by an incident.
# Sourced BEFORE the jq check on purpose: `die` journals through hook_log, so with the order reversed
# the ONE refusal that fires on a broken environment was the only one leaving no trace at all.
source "$ROOT/.claude/hooks/lib/common.sh"
command -v jq >/dev/null || die "jq is required"

full_sha() { git -C "$ROOT" rev-parse --verify --quiet "$1^{commit}" || { echo "review-registry: unknown commit: $1" >&2; return 1; }; }
# `sha=$(full_sha …)` runs in a subshell: its die() cannot stop THIS script, hence the explicit check.
need_sha() { [[ "$1" =~ ^[0-9a-f]{40}$ ]] || die "not a commit: ${2:-?}"; }

with_lock() { exec 9>"$DIR/.lock"; flock -w 10 9 || die "registry lock busy"; "$@"; }

# Every read of an entry goes through this. A guard that cannot parse its own state must not read
# as clean: `cmd_complete` used to do `missing=$(jq …)` with no status check, so a corrupt entry
# yielded an empty string and the commit closed.
read_json() { # <file> <jq args… filter> → value, or die
    local file="$1" out; shift
    out=$(jq -r "$@" "$file") || die "cannot read $file (corrupt entry?) — delete it and run: reroute $(basename "${file%.json}" | cut -c1-8)"
    printf '%s' "$out"
}

# The findings a reviewer produced: the report's LAST fenced json block. The contract mandates ONE
# such block as the whole output, but a report can CITE another block (this file's own history has
# examples), so the last one wins rather than the first.
#
# Two things the first version got wrong, both found by review and both reproduced:
#  - The fence was anchored flush-left and lowercase. The harness that hands an agent's report to
#    the session INDENTS every line by two spaces, so the extractor found nothing in either report
#    of this very lot — the mechanism could not have worked once on real input.
#  - "last block wins" silently meant "the last CLOSED block": a report truncated mid-block (token
#    limit, a `| head`, a partial copy) recorded the block CITED above it. Measured: a cited LOW was
#    stored in place of a CRITICAL summary, and the count cross-check passed because both held 1.
#    An unterminated block is not a block, so it is a refusal, not a fallback.
last_json_block() { # report file → the block's text; non-zero if the last fence never closed
    awk '
        /^[[:space:]]*```[[:space:]]*[Jj][Ss][Oo][Nn][[:space:]]*$/ {inb=1; buf=""; next}
        /^[[:space:]]*```[[:space:]]*$/ {if (inb) {last=buf; inb=0}; next}
        inb {buf = buf $0 "\n"}
        END {if (inb) exit 1; printf "%s", last}' "$1"
}

# A finding blocks unless its severity is PROVABLY below the bar. Whitelist, not blacklist: nothing
# validates `severity` upstream (it is a prompt instruction, not a schema), so "Critical", "error",
# null and a missing key must all block — a misspelling must never silently disarm the gate.
# Every reader of this list must first check that the severity is a STRING: jq's `index()` with an
# ARRAY argument searches for a sub-sequence, so `index(["MEDIUM"])` is 0 and not null, and a severity
# written `["MEDIUM"]` on a CRITICAL scenario disarmed both gates. Measured before fixing.
# Accepted limit, written here rather than guarded: a hand-edited block with a DUPLICATE `severity`
# key stores the last one (jq semantics) while a human reads the first. It needs a malformed file.
BELOW_BAR='["MEDIUM","LOW","NIT"]'

write_json() { # file json  — an empty json means the jq that built it failed: refuse, never truncate
    local tmp="$1.tmp.$$"
    [[ -n "$2" ]] || die "refusing to write an empty entry to $1 (corrupt source file?)"
    printf '%s\n' "$2" >"$tmp" && mv "$tmp" "$1" || die "could not write $1"
    [[ -s "$1" ]] || die "wrote nothing to $1"
}

cmd_open() {
    local sha file subject agents
    sha=$(full_sha "$1") || exit 1; need_sha "$sha" "$1"; file="$DIR/$sha.json"
    if [[ -e "$file" ]]; then
        # Created by record/waive before the hook ran: take the routed agents now.
        local isnull
        isnull=$(jq -r '.required == null' "$file") || die "corrupt entry $file — delete it and run: reroute ${sha:0:8}"
        if [[ "$isnull" == true ]]; then
            agents=$(jq -Rn --arg a "${2:-}" '$a | split(" ") | map(select(length>0))')
            write_json "$file" "$(jq --argjson req "$agents" '.required=$req' "$file")"
        fi
        return 0
    fi
    subject=$(git -C "$ROOT" log -1 --format=%s "$sha")
    agents=$(jq -Rn --arg a "${2:-}" '$a | split(" ") | map(select(length>0))')
    write_json "$file" "$(jq -n --arg sha "$sha" --arg s "$subject" --argjson req "$agents" \
        '{sha:$sha, subject:$s, created_at:(now|todate), status:(if ($req|length)==0 then "complete" else "pending" end), required:$req, reviews:{}}')"
}

MAX_FINDINGS_BYTES=262144   # the script already bounds untrusted volume twice (see cmd_reroute)

cmd_record() {
    local sha sha_arg file agent n desc fpath="" block count sz existing dropped
    [[ $# -ge 4 ]] || die "usage: record <sha> <agent> <n_findings> \"<what was done>\" [--findings-file <report>]"
    sha_arg="$1"; agent="$2"; n="$3"; desc="$4"; shift 4
    while [[ $# -gt 0 ]]; do
        case "$1" in
            # `shift 2` with a single positional left does NOT shift (it returns 1), so the
            # loop spun for ever holding the registry flock. Reproduced before fixing.
            --findings-file) [[ $# -ge 2 ]] || die "--findings-file needs a path"; fpath="$2"; shift 2 ;;
            *) die "unknown option: $1" ;;
        esac
    done
    [[ "$n" =~ ^[0-9]+$ ]] || die "n_findings must be an integer"
    sha=$(full_sha "$sha_arg") || exit 1; need_sha "$sha" "$sha_arg"; file="$DIR/$sha.json"
    [[ -e "$file" ]] || die "no entry for ${sha:0:8}: route it first — scripts/review-registry.sh reroute ${sha:0:8}"

    # The report is MANDATORY, findings or none. Requiring it only when `n > 0` left the same
    # disarm one field over — `record … 0 "rien trouve"` — and that is the path of the existing
    # habit: 257 of 257 lane-runs in the live registry are bare integers. 14 of the 15 agents emit
    # `[]` on a clean review, so there is nothing to excuse: the operator no longer asserts the
    # count at all, the block does, and `count -eq n` only checks that the two agree.
    [[ -n "$fpath" ]] || die "pass the agent's report, findings or none: record $sha_arg $agent $n \"…\" --findings-file <report>
An agent with nothing to report still emits an empty json array, so there is no case where the
report is missing — a count with no report is how this gate was disarmed 257 times."
    [[ -r "$fpath" ]] || die "cannot read the report: $fpath"
    # `[[ "" -le N ]]` is TRUE, so an empty substitution (no wc, a directory, a special file) skipped
    # the bound entirely. The bound stays BEFORE the parse: a looping agent must not be parsed first.
    sz=$(wc -c <"$fpath" 2>/dev/null) && [[ "$sz" =~ ^[0-9]+$ ]] || die "cannot size the report: $fpath"
    [[ "$sz" -le $MAX_FINDINGS_BYTES ]] || die "report over ${MAX_FINDINGS_BYTES} bytes — a looping agent? trim it before recording"
    block=$(last_json_block "$fpath") || die "the last json block of $fpath is unterminated (a truncated report?) — the block cited ABOVE it would have been recorded instead"
    [[ -n "$block" ]] || die "no fenced json block in $fpath (the contract requires one as the whole output; the fence may be indented, and \`\`\`JSON is accepted too)"
    jq -e 'type == "array"' >/dev/null 2>&1 <<<"$block" || die "the last json block of $fpath is not an array"
    count=$(jq 'length' <<<"$block") || die "cannot count the findings of $fpath"
    [[ "$count" -eq "$n" ]] || die "the count and the block disagree: announced $n, the block holds $count"

    # A lane holding a BLOCKING finding nobody has statused is not replaceable. `record` replaces the
    # lane wholesale, so the legitimate sequence of flow step 6 — fix the CRITICAL, re-run the agent,
    # it now reports `[]` — ERASED the CRITICAL, its index and the link to its fix, and both gates then
    # passed. Measured: handled went 1 → 0 and `complete` returned 0, with nothing journalled. That is
    # the same disarm `waive` was closed for in this very lot, one command over, and on the path the
    # flow encourages rather than an exotic one. Statusing first is what RECORDS the fix.
    existing=$(read_json "$file" --arg a "$agent" '
        [ (.reviews[$a].handled // []) | to_entries[]
          | select(.value.status == null)
          | select((if (.value.severity|type) == "string" then .value.severity else "UNKNOWN" end) as $s
                    | ('"$BELOW_BAR"' | index($s)) == null)
          | "  [\(.key)] \(.value.severity // "severity missing/unknown") \(.value.file // "?"):\(.value.line // "?")"
        ] | join("\n")') \
        || die "${sha:0:8}: cannot read the rows already recorded for $agent — fix the entry, never record over it"
    [[ -z "$existing" ]] || die "$agent already has blocking findings on ${sha:0:8} that carry no status, and this record would REPLACE them:
$existing
Give each one a status first — handle ${sha:0:8} $agent <index> fixed:<sha>|todo:T-NNN|rejected:<head>:<detail> — because that is what records the fix. A second record is not how a CRITICAL disappears.
(If you are re-running the SAME report after a transient failure, the rows above are already stored and there is nothing to do.)"

    # A re-record that drops rows ALREADY statused destroys the finding→fix link with no refusal to
    # stop it (the guard above only covers unstatused blocking rows). It is allowed — a lane must be
    # re-recordable — but it is no longer silent. AEDA T-088 carries the structural remedy.
    dropped=$(read_json "$file" --arg a "$agent" \
        '[(.reviews[$a].handled // [])[] | select(.status != null) | "\(.severity // "?") \(.file // "?"):\(.line // "?") → \(.status)"] | join(" ; ")') \
        || die "${sha:0:8}: cannot read the rows already recorded for $agent — fix the entry, never record over it"
    [[ -z "$dropped" ]] || { declare -F hook_log >/dev/null && HOOK_NAME=review-registry \
        hook_log "DROPPED ${sha:0:8} $agent statused row(s) replaced by a new record: $dropped"; }

    # `handled` lives INSIDE .reviews[$agent], so a corrective re-record replaces that lane's rows
    # instead of doubling them, indices stay per-agent and stable, and no cross-lane merge key is
    # needed. `anchor` is the sha this review was recorded against: one batch is routinely recorded
    # against several commits (11 entries prove it), and without the anchor those copies cannot be
    # collapsed later — AEDA T-082 would then read a count inflated by a quarter.
    write_json "$file" "$(jq --arg a "$agent" --argjson n "$n" --arg d "$desc" --argjson h "$block" --arg sha "$sha" \
        '.reviews[$a] = {findings:$n, action:$d, at:(now|todate),
                         handled:($h | map(
                             if type == "object" then . else {severity:null, scenario:(.|tostring)} end
                             | . + {anchor:$sha, status:null}))}
         | if (.status == "complete" or .status == "waived")
           then .status = "pending" | del(.completed_at) | del(.waiver) else . end' "$file")"
}

# Every finding that BLOCKS and has no status yet, one bounded line each. Control characters are
# stripped with [[:cntrl:]] and NOT with "[\\u0000-\\u001f]", which jq reads as the class [0-u]:
# that stripped every digit, every capital and a-u out of the message, leaving punctuation and v-z.
# The first live refusal printed the mangled line; the test case that claimed to check it asserted on
# the FILE PATH, which survived, so a green harness said nothing about the only text the operator
# needs. The scenario truncated: a multi-line scenario is normal agent output, and a garbled
# message does not say WHICH finding blocks — which is the only thing the operator needs.
blocking_unstatused() { # file → lines, or empty
    read_json "$1" '
        [ .reviews // {} | to_entries[] as $e
          | ($e.value.handled // []) | to_entries[]
          | select(.value.status == null)
          | select((if (.value.severity|type) == "string" then .value.severity else "UNKNOWN" end) as $s
                    | ('"$BELOW_BAR"' | index($s)) == null)
          | "  \($e.key) [\(.key)] \(.value.severity // "severity missing/unknown") \(.value.file // "?"):\(.value.line // "?") — \((.value.scenario // "") | gsub("[[:cntrl:]]"; " ") | .[0:110])"
        ] | join("\n")'
}

cmd_handle() {
    local sha file agent idx st head detail sev n_h fix
    [[ $# -eq 4 ]] || die "usage: handle <sha> <agent> <index> <fixed:SHA|todo:T-NNN|rejected:HEAD:DETAIL>"
    sha=$(full_sha "$1") || exit 1; need_sha "$sha" "$1"; agent="$2"; idx="$3"; st="$4"; file="$DIR/$sha.json"
    [[ -e "$file" ]] || die "no entry for ${sha:0:8}"
    # NOT ^[0-9]+$: bash reads `010` as octal 8 for the range check while jq --argjson reads 10,
    # so the status landed on a DIFFERENT finding — the wrong one stopped blocking, invisibly.
    [[ "$idx" =~ ^(0|[1-9][0-9]*)$ ]] || die "index must be a decimal integer with no leading zero (complete prints them)"
    # Does that finding exist at all? A read error and an absent index are different things: the
    # first must die loudly (a guard that cannot parse its state is not clean), the second is a
    # usage error naming what to do instead.
    n_h=$(read_json "$file" --arg a "$agent" '(.reviews[$a].handled // []) | length')
    [[ "$n_h" -gt 0 ]] || die "no findings recorded for $agent on ${sha:0:8} — record them first, with --findings-file"
    [[ "$idx" -lt "$n_h" ]] || die "no finding $idx for $agent on ${sha:0:8} ($n_h recorded, indices 0..$((n_h-1)); \`complete\` prints them)"
    sev=$(read_json "$file" --arg a "$agent" --argjson i "$idx" '(.reviews[$a].handled[$i].severity) // "MISSING"')
    [[ "$sev" != "null" && -n "$sev" ]] || sev=MISSING

    case "$st" in
        fixed:*)
            fix=$(full_sha "${st#fixed:}") || die "fixed:<sha> names no commit: ${st#fixed:}"
            # "It fixes itself" validated: the reviewed commit, an ancestor, or HEAD all resolved.
            # A fix comes AFTER the finding, so it must be a strict descendant of the anchor.
            [[ "$fix" != "$sha" ]] || die "fixed:<sha> cannot be the reviewed commit itself — the fix comes after the finding"
            git -C "$ROOT" merge-base --is-ancestor "$sha" "$fix" \
                || die "fixed:${fix:0:8} is not a descendant of ${sha:0:8} — it cannot be the fix for a finding raised on it" ;;
        todo:*)
            todo_item_exists "${st#todo:}" "$ROOT" \
                || die "todo:${st#todo:} is not a live item of todo.md (nor of HEAD:todo.md)" ;;
        rejected:*)
            # A CRITICAL is not dismissed by writing a sentence. Only a fix or a tracked item count
            # there — otherwise `rejected:` would be a cheaper formula than the dead-id check forbids.
            # WHITELIST, for the same reason as BELOW_BAR twenty lines up — and the first version
            # of this line was the blacklist that reason forbids. `[[ $sev == CRITICAL ]]` is an
            # exact match, so an agent writing "Critical" produced a finding that BLOCKED (the
            # whitelist works) yet could be REJECTED (this did not). The misspelling the whitelist
            # exists to defeat was what made the CRITICAL cheap to dismiss. Reproduced.
            case "$(tr '[:lower:]' '[:upper:]' <<<"${sev//[[:space:]]/}")" in
                HIGH|MEDIUM|LOW|NIT) : ;;
                *) die "only a finding whose severity is provably HIGH, MEDIUM, LOW or NIT can be rejected; this one reads '$sev'. A CRITICAL — or a severity nothing recognises — needs fixed:<sha> or todo:T-NNN. Disagreeing with the finding itself is a decision to take with the user." ;;
            esac
            # The detail is NOT optional. `${detail#*:}` finds no colon in `rejected:duplicate` and
            # leaves detail == head, so `-n "$detail"` and even the 10-character check passed on the
            # head itself: `rejected:out-of-scope` was accepted and cleared a HIGH with a status
            # carrying no information. The two checks written to cost something were unreachable for
            # exactly the input a hurried operator types. Reproduced.
            [[ "$st" == rejected:*:* ]] || die "rejected:<head>:<detail> — the detail is not optional (got: $st)"
            detail="${st#rejected:}"; head="${detail%%:*}"; detail="${detail#*:}"
            case "$head" in
                false-positive)
                    # The expensive one, deliberately: a file:line is what turns "I disagree" into a
                    # fact. Three of this session's own rejections were the author's own errors, and
                    # a file:line is what settled each of them.
                    [[ "$detail" =~ ^[^:]+:[0-9]+$ ]] || die "rejected:false-positive needs the file:line that contradicts the finding, e.g. rejected:false-positive:app/X.php:42" ;;
                duplicate)
                    [[ -n "$detail" ]] || die "rejected:duplicate needs the agent that already raised it" ;;
                out-of-scope)
                    [[ "${#detail}" -ge 10 ]] || die "rejected:out-of-scope needs a reason of at least 10 characters" ;;
                *) die "unknown rejection head: $head — use false-positive, duplicate or out-of-scope" ;;
            esac ;;
        *) die "unknown status: $st — use fixed:SHA, todo:T-NNN or rejected:HEAD:DETAIL" ;;
    esac

    write_json "$file" "$(jq --arg a "$agent" --argjson i "$idx" --arg s "$st" \
        '.reviews[$a].handled[$i].status = $s
         | .reviews[$a].handled[$i].status_at = (now|todate)' "$file")"
    # Journalled, because until now ONLY refusals were: a successful handle, a `record` that drops a
    # statused row, and an `rm` of the entry all left no trace anywhere on the machine. The journal is
    # the one record that survives the entry itself (14 days), and the finding→fix link is what AEDA T-082
    # is built on. The structural half — carrying statused rows forward — is AEDA T-088.
    declare -F hook_log >/dev/null && HOOK_NAME=review-registry \
        hook_log "STATUS ${sha:0:8} $agent[$idx] $sev → $st"
    echo "${sha:0:8} $agent[$idx] → $st"
}

cmd_complete() {
    local sha file missing blocking
    sha=$(full_sha "$1") || exit 1; need_sha "$sha" "$1"; file="$DIR/$sha.json"
    [[ -e "$file" ]] || die "no registry entry for $sha (record the agents first)"
    [[ "$(jq -r '.required == null' "$file")" == true ]] && die "${sha:0:8}: required agents unknown (the hook never routed it) — route it: scripts/review-registry.sh reroute ${sha:0:8}"
    # A `die` inside $( ) exits the SUBSHELL only — the very trap this file warns about at
    # full_sha(). Without the `|| die`, `.required` holding a string instead of an array made jq
    # fail, `missing` came back empty, and the entry closed with zero agents recorded. Reproduced.
    missing=$(read_json "$file" '.required - (.reviews|keys) | join(" ")') \
        || die "${sha:0:8}: cannot evaluate the required agents — fix the entry, never complete over it"
    [[ -z "$missing" ]] || die "required agents not recorded for ${sha:0:8}: $missing"
    # A handled that is not an array is unreadable state, not an absence: refuse rather than read
    # it as clean. A legacy entry has NO handled at all, which is the allowed case below.
    [[ "$(read_json "$file" '[(.reviews // {}) | to_entries[] | .value | select(has("handled")) | .handled | type] | all(. == "array")')" == true ]] \
        || die "${sha:0:8}: a handled field is unreadable (not an array) — fix the entry, never complete over it"
    # Same mechanism, worse consequence: `handled: ["CRITICAL"]` passes the array-type check
    # above, then `.value.status` errors, `blocking` comes back empty, and the entire findings gate
    # is skipped. Reproduced: status went to `complete`, exit 0.
    blocking=$(blocking_unstatused "$file") \
        || die "${sha:0:8}: cannot evaluate the findings (a handled row that is not an object?) — fix the entry, never complete over it"
    [[ -z "$blocking" ]] || die "${sha:0:8}: a CRITICAL/HIGH or unknown-severity finding has no status. Give each one fixed:<sha>, todo:T-NNN or rejected:HEAD:DETAIL via \`handle\`:
$blocking"
    write_json "$file" "$(jq '.status="complete" | .completed_at=(now|todate)' "$file")"
}

cmd_waive() {
    local sha file blocking
    [[ -n "${2:-}" ]] || die "usage: waive <sha> \"<reason>\""
    sha=$(full_sha "$1") || exit 1; need_sha "$sha" "$1"; file="$DIR/$sha.json"
    [[ -e "$file" ]] || write_json "$file" "$(jq -n --arg sha "$sha" --arg s "$(git -C "$ROOT" log -1 --format=%s "$sha")" '{sha:$sha, subject:$s, created_at:(now|todate), status:"pending", required:null, reviews:{}}')"
    # `waive` means "this commit needed no review", and the pre-push skips the findings gate for a
    # waived entry. So it must not double as a way round findings that were actually recorded:
    # a one-character reason was cheaper than any `handle`, and it silenced them all.
    blocking=$(blocking_unstatused "$file") \
        || die "${sha:0:8}: cannot evaluate the findings — fix the entry, never waive over it"
    [[ -z "$blocking" ]] || die "${sha:0:8}: findings are recorded and blocking — waive is for a commit that needed no review, not for skipping them. Use \`handle\`:
$blocking"
    write_json "$file" "$(jq --arg r "$2" '.status="waived" | .waiver={reason:$r, at:(now|todate)}' "$file")"
}

cmd_status() {
    local range="${1:-origin/main..HEAD}" sha st bl bad=0
    # An unresolvable range made rev-list print its own fatal, the loop read nothing, and `status`
    # exited 0 — "everything reviewed". And `status origin/main..HEAD` is verbatim what CLAUDE.md and
    # the pre-push refusal hand the operator, so the one place it is typed is the one place it lied.
    git -C "$ROOT" rev-list --no-merges "$range" >/dev/null 2>&1 \
        || die "cannot resolve the range: $range (a missing origin/main? try: status HEAD~5..HEAD)"
    while read -r sha; do
        [[ -z "$sha" ]] && continue
        st=$(jq -r '.status' "$DIR/$sha.json" 2>/dev/null || echo "missing")
        # `status` is offered by CLAUDE.md as the way to see what the push will do, so it must read
        # the SAME predicate. Reading `.status` alone printed `complete` for an entry the pre-push
        # refuses — reachable exactly as the pre-push's own comment describes, an entry closed by an
        # older copy of the script while the new one had written unstatused findings.
        # `waived` is covered too: `record` now reopens it, but an entry waived by an OLDER copy of
        # this script can still carry findings, and the pre-push refuses it while this printed
        # `waived`, rc 0. And the read is CAPTURED: swallowing it with 2>/dev/null printed `complete`
        # for an entry the pre-push calls unreadable — a die inside $( ) exits only the subshell.
        if [[ "$st" == complete || "$st" == waived ]]; then
            if ! bl=$(blocking_unstatused "$DIR/$sha.json" 2>/dev/null); then st="UNREADABLE"
            elif [[ -n "$bl" ]]; then st="BLOCKED"; fi
        fi
        # `<` and `>` stripped, as in the post-commit directive: a commit subject is repository content
        # reaching text a session reads, and one subject in this repository's own test fixtures closes
        # an XML-ish tag. Here the consequence is only a confusing line, so this is consistency.
        printf '%s %-8s %s\n' "${sha:0:8}" "$st" "$(git -C "$ROOT" log -1 --format=%s "$sha" | tr -d '<>' | cut -c1-80)"
        [[ "$st" == complete || "$st" == waived ]] || bad=1
    done < <(git -C "$ROOT" rev-list --no-merges "$range")
    return $bad
}

# Route a commit the hook did not see (lock timeout, rebase) and fill its required agents.
cmd_reroute() {
    local sha files diff
    sha=$(full_sha "$1") || exit 1; need_sha "$sha" "$1"
    source "$ROOT/.claude/hooks/lib/route-agents.sh"
    files=$(git -C "$ROOT" diff-tree --no-commit-id --name-only -r "$sha")
    diff=$(git -C "$ROOT" show --format= -p "$sha" | head -c 5000000 || true)
    route_agents "$files" "$diff"
    if [[ -e "$DIR/$sha.json" ]]; then
        write_json "$DIR/$sha.json" "$(jq --argjson req "$(jq -Rn --arg a "$(tr '\n' ' ' <<<"$ROUTED_AGENTS")" '$a | split(" ") | map(select(length>0))')" '.required=$req' "$DIR/$sha.json")"
    else
        cmd_open "$sha" "$(tr '\n' ' ' <<<"$ROUTED_AGENTS")"
    fi
    echo "${sha:0:8}: $(tr '\n' ' ' <<<"${ROUTED_AGENTS:-(none)}")"
}

case "${1:-}" in
    open)     shift; with_lock cmd_open "$@" ;;
    record)   shift; with_lock cmd_record "$@" ;;
    handle)   shift; with_lock cmd_handle "$@" ;;
    complete) shift; with_lock cmd_complete "$@" ;;
    waive)    shift; with_lock cmd_waive "$@" ;;
    reroute)  shift; with_lock cmd_reroute "$@" ;;
    status)   shift; cmd_status "$@" ;;
    *) die "usage: open|record|handle|complete|waive|reroute|status (see header)" ;;
esac

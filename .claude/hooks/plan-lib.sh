#!/usr/bin/env bash
# The plan lock's single point of truth (AEDA T-035): what needs a plan, what a plan's identity is,
# whether this session has one OPEN. Sourced by plan-exit-check.sh, plan-approved.sh,
# pre-edit-plan-lock.sh, post-bash-tree-check.sh and scripts/plan-review-route.sh.
#
# A plan is OPEN for a session when:
#   .claude/state/sessions/<session_id>/approved.json   holds the hash + todo of the text the user
#                                                         approved (written at ExitPlanMode Post);
#   plans/<todo>-*.md                                    has the same body hash and status: approved;
#   todo.md                                              links it on a line of its own (→ plans/…).
# The check is recomputed on every call — never "sticky" — so editing the plan after approval,
# unlinking it or deleting it closes it at once.
#
# Threat model: errors, not malice (lib/common.sh). Every function ends with `return 0` or an
# explicit status; nothing here writes to stdout except the values it returns.

PLAN_SECTIONS=("Contexte" "Challenge" "Fichiers prévus" "Verdict architecture-steward" \
               "Représentation (tests d'abord)" "Définition de fini" "Vérification")

# Path relative to the repo, resolved through symlinks (/current); empty when outside the repo.
rel_repo_path() {
    local root abs
    root=$(realpath -m "$INBOX_ROOT")
    abs=$(realpath -m "$1")
    if [[ "$abs" == "$root"/* ]]; then printf '%s' "${abs#"$root"/}"; fi
    return 0
}

# Does writing this repo-relative path require an open plan? (0 = yes)
# Exempt: prose, the plans themselves, and the tooling that installs/repairs the lock (a lock that
# blocks its own repair wedges every session).
path_needs_plan() {
    local p="$1"
    [[ -z "$p" ]] && return 1
    case "$p" in
        *.md|plans/*|.claude/hooks/*|.claude/settings.json|.claude/settings.local.json|.claude/state/*|\
        .claude/reviews/*|.claude/guards.conf|.githooks/*|.claude/worktrees/*|\
        scripts/todo-ids.mjs|scripts/sync-review-contract.mjs|scripts/plan-bypass.sh|\
        scripts/test-hooks.sh|scripts/plan-review-route.sh|scripts/check-commit-dod.sh|\
        scripts/review-registry.sh) return 1 ;;
    esac
    return 0
}

# stdin → the plan body: frontmatter dropped, leading/trailing blank lines trimmed.
plan_body() {
    # CR and trailing blanks dropped per line: an editor that normalises them must not close a plan.
    tr -d '\r' | sed -E 's/[[:space:]]+$//' \
        | awk 'NR==1 && /^---[ \t]*$/ {fm=1; next} fm && /^---[ \t]*$/ {fm=0; next} !fm' \
        | sed -e ':a' -e '/^\n*$/{$d;N;ba' -e '}' | sed '/./,$!d'
    return 0
}

# stdin → sha256 of the body (identity of a plan across its draft, approval and repo copy).
plan_hash_text() {
    plan_body | sha256sum | cut -d' ' -f1
    return 0
}

# frontmatter value: plan_front <key> < file
plan_front() {
    tr -d '\r' | awk -v k="$1" 'NR==1 && /^---/ {fm=1; next} fm && /^---/ {exit}
        fm { split($0,a,":"); if (a[1]==k) { sub("^[^:]*:[ \t]*",""); sub("[ \t]+$",""); gsub(/^["\x27]|["\x27]$/,""); print; exit } }'
    return 0
}

# $1 = plan text → names of the mandatory sections missing or empty, one per line.
plan_missing_sections() {
    local text s body
    text=$(tr -d '\r' <<<"$1")
    for s in "${PLAN_SECTIONS[@]}"; do
        # "Fichiers prevus" (no accent) is accepted, as by plan_files.
        body=$(awk -v h="## $s" -v h2="$( [[ "$s" == "Fichiers prévus" ]] && echo "## Fichiers prevus" )" \
            '{sub(/[ \t]+$/,"")} $0==h || (h2!="" && $0==h2) {p=1; next} /^## / {p=0} p' <<<"$text" | grep -v '^[[:space:]]*$' || true)
        [[ -z "$body" ]] && printf '%s\n' "$s"
    done
    return 0
}

# $1 = plan text → repo-relative paths listed under "## Fichiers prévus" (backticks, bold,
# absolute, ./, :line and ::method forms normalised).
plan_files() {
    local section p root
    root=$(realpath -m "$INBOX_ROOT")
    section=$(awk '/^## Fichiers pr(é|e)vus/{p=1; next} /^## /{p=0} p' <<<"$1")
    grep -oE '`[^`]+`|^[[:space:]]*[-*][[:space:]]+[^[:space:]]+' <<<"$section" \
        | sed -E 's/^[[:space:]]*[-*][[:space:]]+//; s/[`*]//g; s/[[:space:]].*$//' \
        | sed -E 's#^\./##; s#::.*$##; s#:[0-9]+(-[0-9]+)?$##' \
        | while read -r p; do
            if [[ "$p" == /* ]]; then p=$(realpath -m "$p"); p=${p#"$root"/}; fi
            printf '%s\n' "$p"
          done | grep -E '/|\.' | sort -u || true
    return 0
}

# Is plans/<file> linked from the body of item <todo> in todo.md (outside code fences)?
# Accepts `→ plans/x.md`, `- → plans/x.md`, `* → plans/x.md` and `[…](plans/x.md)`.
todo_links_plan() {
    awk -v id="$1" -v f="$2" '
        /^[ \t]*(```|~~~)/ { fence = !fence; next }
        fence { next }
        /^## / { in_item = (index($0, "## " id " ") == 1 || $0 == "## " id); next }
        in_item && (index($0, "→ " f) || index($0, "](" f ")")) { found = 1 }
        END { exit found ? 0 : 1 }' "$INBOX_ROOT/todo.md" 2>/dev/null && return 0
    return 1
}

session_dir() { printf '%s' "$INBOX_STATE/sessions/$1"; return 0; }

# $1 = session id → prints the repo-relative path of this session's OPEN plan; status 1 if none.
approved_plan_open() {
    local sid="$1" a hash todo f
    a="$(session_dir "$sid")/approved.json"
    [[ -s "$a" ]] || return 1
    hash=$(jq -r '.hash // empty' "$a" 2>/dev/null); todo=$(jq -r '.todo // empty' "$a" 2>/dev/null)
    [[ -n "$hash" && "$todo" =~ ^T-[0-9]{3,}$ ]] || return 1
    for f in "$INBOX_ROOT"/plans/"$todo"-*.md; do
        [[ -f "$f" ]] || continue
        [[ "$(plan_front status <"$f")" == approved ]] || continue
        [[ "$(plan_hash_text <"$f")" == "$hash" ]] || continue
        todo_links_plan "$todo" "plans/$(basename "$f")" || continue
        printf 'plans/%s' "$(basename "$f")"
        return 0
    done
    return 1
}

# $1 = session id → reason of a valid bypass (status 0), or status 1.
bypass_active() {
    local b="$INBOX_STATE/bypass/$1.json" until
    [[ -s "$b" ]] || return 1
    until=$(jq -r '.until // 0' "$b" 2>/dev/null || echo 0)
    (( until > $(date +%s) )) || return 1
    jq -r '.reason // "?"' "$b"
    return 0
}

# PreToolUse decisions. deny → the session sees the reason; allow+message → systemMessage for the
# user AND additionalContext for the session.
hook_deny() {
    jq -n --arg r "$1" '{hookSpecificOutput:{hookEventName:"PreToolUse", permissionDecision:"deny", permissionDecisionReason:$r}}'
    return 0
}
hook_alert() {
    jq -n --arg r "$1" '{systemMessage:$r, hookSpecificOutput:{hookEventName:"PreToolUse", permissionDecision:"allow", permissionDecisionReason:$r, additionalContext:$r}}'
    return 0
}

#!/usr/bin/env bash
# Tests of the inbox tooling: the Bash guard, the agent routing, the plan lock, the commit DoD, the
# review registry and the pre-push gate. Everything that writes runs in a SANDBOX repository under
# /tmp (a copy of the tooling, a bare remote, its own guards.conf): never in this checkout, whose
# .env points at the live database.
#   bash scripts/test-hooks.sh            exit 0 = all green; prints each failure
# Run by .githooks/pre-push whenever a pushed commit touches .claude/hooks, .githooks, scripts/,
# .claude/settings.json or .claude/guards.conf.
set -uo pipefail
unset GIT_DIR GIT_WORK_TREE GIT_INDEX_FILE GIT_PREFIX GIT_COMMON_DIR GIT_OBJECT_DIRECTORY
SRC=$(cd "$(dirname "$(readlink -f "$0")")/.." && pwd)
pass=0; failn=0
ok()   { pass=$((pass + 1)); }
bad()  { failn=$((failn + 1)); echo "FAIL: $*" >&2; }
expect() { # <description> <expected rc> <actual rc>
    if [[ "$2" == "$3" ]]; then ok; else bad "$1 (expected rc $2, got $3)"; fi
}

SB=$(mktemp -d /tmp/inbox-hooks-test.XXXXXX)
trap 'rm -rf "$SB"' EXIT
REPO="$SB/repo"; BARE="$SB/remote.git"
mkdir -p "$REPO"
cp -a "$SRC/.claude" "$REPO/.claude" 2>/dev/null
rm -rf "$REPO/.claude/state" "$REPO/.claude/reviews" "$REPO/.claude/settings.local.json" "$REPO/.claude/worktrees"
cp -a "$SRC/scripts" "$SRC/.githooks" "$REPO/"
mkdir -p "$REPO/plans" "$REPO/app/Services" "$REPO/bootstrap/cache"
cp "$SRC/plans/_TEMPLATE.md" "$REPO/plans/" 2>/dev/null || true
printf '%s\n' '# TODO' '' '> Prochain ID : T-003' '' '## T-001 [NORMAL][tests] un item' '' '- Verifier : `true`' '' '## T-002 [NORMAL][code] un autre' '' '- Verifier : `true`' >"$REPO/todo.md"
# Every warn-then-block guard enforced from the past, so the tests see the BLOCKING behaviour.
printf '%s\n' DOD_ENFORCE_FROM=2000-01-01 PLAN_LOCK_ENFORCE_FROM=2000-01-01 SUITE_ENFORCE_FROM=2000-01-01 PINT_ENFORCE_FROM=2000-01-01 >"$REPO/.claude/guards.conf"
cd "$REPO" || exit 1
git init -q -b main . && git config user.email t@example.invalid && git config user.name test
git config core.hooksPath "$REPO/.githooks"
git add -A && git -c core.hooksPath=/dev/null commit -qm "init" && ok
git init -q --bare "$BARE" && git remote add origin "$BARE" && git -c core.hooksPath=/dev/null push -q origin main 2>/dev/null && ok
export CLAUDE_PROJECT_DIR="$REPO"

# ── 1. Bash guard ────────────────────────────────────────────────────────────────────────────────
guard() { jq -n --arg c "$1" --arg d "$REPO" '{tool_input:{command:$c},cwd:$d,session_id:"s1",tool_use_id:"u1"}' \
          | bash "$REPO/.claude/hooks/pre-bash-guard.sh" >/dev/null 2>&1; echo $?; }
for c in "php artisan migrate:fresh" "php artisan db:w" "php artisan -n migrate:rollback" "php artisan --env=testing db:wipe" \
         "cd /tmp && php artisan migrate:reset" "php artisan db:seed" "php artisan schema:dump" "php artisan config:cache" \
         "php artisan optimize" "git checkout main" "git reset --hard HEAD" "git clean -fd" "git restore app/x.php" \
         "git commit --no-verify -m x" "git commit -nm x" "git -c core.hooksPath=/dev/null commit -m x" 'bash -c "php artisan migrate:fresh"' \
         "INBOX_GUARD_BYPASS=x git commit --no-verify -m x" "cat <(php artisan db:wipe)" \
         "diff <(ls) >(php artisan migrate:fresh)" "find . -maxdepth 0 -exec php artisan db:wipe \;" \
         "find . -execdir php artisan migrate:fresh {} +" "watch -n 5 php artisan db:wipe" \
         "find . -exec true {} + -exec php artisan db:wipe \\;" \
         "find . -exec echo {} \\; -exec php artisan db:wipe \\;" \
         "find . -maxdepth 0 -exec env -u + php artisan db:wipe {} \\;" \
         "find . -exec nice -n + php artisan migrate:fresh {} \\;" \
         "nice --adjustment 5 php artisan db:wipe" "sudo --user forge php artisan db:wipe" \
         "echo x | xargs --max-args 1 php artisan db:wipe" "ionice --class 2 php artisan db:wipe" \
         "env --split-string='php artisan db:wipe'" "env -S 'php artisan migrate:fresh'" \
         "setsid php artisan db:wipe" "chrt -o 0 php artisan db:wipe" "taskset -c 0 php artisan db:wipe" \
         "nice --adjustment=5 php artisan db:wipe" "env - php artisan db:wipe" "watch -d -n 1 php artisan db:wipe" \
         "doas -u forge php artisan db:wipe" "runuser -u forge -- php artisan migrate:fresh" \
         "sudo -Eu forge php artisan db:wipe" "xargs -tn 1 php artisan db:wipe" "su forge -c 'php artisan db:wipe'" \
         "flock /tmp/l -c 'php artisan migrate:fresh'" "/usr/bin/time -f x php artisan db:wipe" \
         "exec -a x php artisan db:wipe" "unknownwrapper --opt v php artisan db:wipe" \
         "bash -Ec 'php artisan db:wipe'" "bash -c -- 'php artisan db:wipe'" "bash <<< 'php artisan db:wipe'" \
         "sh -s <<< 'php artisan migrate:fresh'" "php --define x=1 artisan db:wipe" "php -B x artisan db:wipe" \
         "bash -c \"bash -c \\\"bash -c 'bash -c ls'\\\"\""; do
    expect "guard refuses: $c" 2 "$(guard "$c")"
done
for c in "php artisan migrate --force" "php artisan test" "vendor/bin/phpunit" "git status" "git log --oneline" \
         "git commit -m 'mentions --no-verify in the message'" "git restore --staged x" "php artisan optimize:clear" \
         'INBOX_GUARD_BYPASS="go-ahead" php artisan db:seed' "cat <<'EOF'
php artisan migrate:fresh
EOF"; do
    expect "guard allows: $c" 0 "$(guard "$c")"
done
touch "$REPO/bootstrap/cache/config.php"
expect "guard refuses a test run with a cached config" 2 "$(guard "php artisan test")"
expect "guard refuses phpunit with a cached config" 2 "$(guard "vendor/bin/phpunit tests/Unit")"
expect "no bypass for a test run with a cached config" 2 "$(guard 'INBOX_GUARD_BYPASS=x php artisan test')"
rm -f "$REPO/bootstrap/cache/config.php"
# Cache de config dans le répertoire où la commande s'exécute, pas dans le dépôt (T-060)
OTHER="$SB/other-checkout"; mkdir -p "$OTHER/bootstrap/cache"; touch "$OTHER/bootstrap/cache/config.php"
expect "guard refuses a test run where the cwd has a cached config" 2 "$(jq -n --arg d "$OTHER" '{tool_input:{command:"php artisan test"},cwd:$d,session_id:"s1",tool_use_id:"u1"}' | bash "$REPO/.claude/hooks/pre-bash-guard.sh" >/dev/null 2>&1; echo $?)"
expect "guard refuses a test run after a cd into a cached checkout" 2 "$(guard "cd $OTHER && php artisan test")"
expect "guard refuses a test run of another checkout's artisan" 2 "$(guard "php $OTHER/artisan test")"
expect "guard refuses a test run in a directory it cannot read" 2 "$(guard 'cd "$OTHER" && php artisan test')"
expect "guard refuses another checkout's phpunit with a cached config" 2 "$(guard "$OTHER/vendor/bin/phpunit tests/Unit")"
expect "guard allows a test run after a cd it can read" 0 "$(guard "cd $SB && php artisan test")"
expect "guard refuses another checkout's paratest with a cached config" 2 "$(guard "$OTHER/vendor/bin/paratest")"
expect "guard refuses another checkout's phpunit binary with a cached config" 2 "$(guard "php $OTHER/vendor/phpunit/phpunit/phpunit")"
expect "guard allows pint in a checkout with a cached config" 0 "$(guard "$OTHER/vendor/bin/pint --test")"
unreadable_out=$(jq -n --arg d "$REPO" '{tool_input:{command:"cd \"$X\" && php artisan test"},cwd:$d,session_id:"s1",tool_use_id:"u1"}' \
    | bash "$REPO/.claude/hooks/pre-bash-guard.sh" 2>&1 >/dev/null; true)
expect "the unreadable-directory refusal names its own remedy" 0 "$(grep -q 'Write the directory literally' <<<"$unreadable_out" && ! grep -q 'cached config ignores' <<<"$unreadable_out"; echo $?)"
expect "no bypass for a command nested too deep" 2 "$(guard "INBOX_GUARD_BYPASS=x bash -c \"bash -c \\\"bash -c 'bash -c ls'\\\"\"")"

# ── 2. Routing ───────────────────────────────────────────────────────────────────────────────────
source "$REPO/.claude/hooks/lib/route-agents.sh"
route() { route_agents "$1" "${2:-}"; tr '\n' ' ' <<<"$ROUTED_AGENTS"; }
has() { [[ " $1 " == *" $2 "* ]]; }
r=$(route "app/Services/EmailServices/GmailService.php")
has "$r" mailbox-integration-reviewer && has "$r" laravel-security-reviewer && ok || bad "routing GmailService: $r"
r=$(route "app/Services/TestResultProcessor.php")
has "$r" business-rules-scope-reviewer && has "$r" laravel-performance-reviewer && ok || bad "routing TestResultProcessor: $r"
r=$(route "resources/views/test/create.blade.php")
has "$r" ui-consistency-reviewer && ok || bad "routing blade: $r"
r=$(route "database/migrations/2026_12_04_000000_x.php")
has "$r" laravel-best-practices && has "$r" gdpr-compliance-reviewer && ok || bad "routing migration: $r"
r=$(route ".githooks/pre-push")
has "$r" laravel-security-reviewer && has "$r" claude-docs-auditor && ok || bad "routing tooling: $r"
r=$(route "README.md")
[[ "$r" == "documentation-maintainer " ]] && ok || bad "routing README: $r"
r=$(route "plans/T-001-x.md")
[[ -z "${r// /}" ]] && ok || bad "routing a plan alone must call nobody: $r"
r=$(route "app/Models/Test.php" $'diff --git a/app/Models/Test.php b/app/Models/Test.php\n--- a/app/Models/Test.php\n+++ b/app/Models/Test.php\n+    // a comment\n')
[[ "$r" == "documentation-maintainer " ]] && ok || bad "routing a comments-only change: $r"

# ── 3. Plan lock ─────────────────────────────────────────────────────────────────────────────────
edit() { jq -n --arg p "$1" '{tool_input:{file_path:$p},session_id:"s1"}' | bash "$REPO/.claude/hooks/pre-edit-plan-lock.sh" 2>/dev/null; }
out=$(edit "$REPO/app/Services/X.php"); grep -q '"deny"' <<<"$out" && ok || bad "plan lock must deny code without a plan: $out"
out=$(edit "$REPO/docs/x.md"); [[ -z "$out" ]] && ok || bad "plan lock must not touch prose: $out"
out=$(edit "$REPO/plans/T-001-x.md"); [[ -z "$out" ]] && ok || bad "plan lock must not touch plans/: $out"
out=$(edit "/tmp/elsewhere.php"); [[ -z "$out" ]] && ok || bad "plan lock must ignore paths outside the repo: $out"
bash "$REPO/scripts/plan-bypass.sh" "incident de test" s1 >/dev/null 2>&1
out=$(edit "$REPO/app/Services/X.php"); grep -q '"deny"' <<<"$out" && bad "a plan bypass must open the lock" || ok
rm -rf "$REPO/.claude/state/bypass"
# An approved plan, copied, linked: the lock opens; a path outside "Fichiers prévus" alerts.
plan=$(sed -e 's/^todo: T-NNN/todo: T-001/' -e 's/^status: draft/status: approved/' "$REPO/plans/_TEMPLATE.md" | sed 's#`chemin/du/fichier.php`#`app/Services/X.php`#')
printf '%s\n' "$plan" >"$REPO/plans/T-001-x.md"
printf '\n→ plans/T-001-x.md\n' >>"$REPO/todo.md"
sed -i 's/^## T-001 \[NORMAL\]\[tests\] un item$/&\n\n→ plans\/T-001-x.md/' "$REPO/todo.md"
jq -n --arg p "$plan" '{session_id:"s1", tool_response:{plan:$p, filePath:"/tmp/p.md"}}' | bash "$REPO/.claude/hooks/plan-approved.sh" >/dev/null 2>&1
out=$(edit "$REPO/app/Services/X.php"); [[ -z "$out" ]] && ok || bad "an open plan must allow its file: $out"
out=$(edit "$REPO/app/Services/Y.php"); grep -q 'hors plan' <<<"$out" && ok || bad "a file outside the plan must alert: $out"
out=$(jq -n '{tool_input:{plan:"---\ntodo: T-001\n---\n## Contexte\nx"}}' | bash "$REPO/.claude/hooks/plan-exit-check.sh" 2>/dev/null)
grep -q '"deny"' <<<"$out" && ok || bad "an incomplete plan must be refused at ExitPlanMode: $out"
r=$(bash "$REPO/scripts/plan-review-route.sh" "$REPO/plans/T-001-x.md" 2>/dev/null | tr '\n' ' ')
has "$r" feature-challenger && has "$r" architecture-steward && ok || bad "plan routing: $r"

# ── 4. Commit DoD (commit-msg) ───────────────────────────────────────────────────────────────────
dod() { printf '%b' "$1" >"$SB/msg"; (cd "$REPO" && bash "$REPO/scripts/check-commit-dod.sh" "$SB/msg" >/dev/null 2>&1); echo $?; }
expect "DoD accepts complete trailers" 0 "$(dod 'feat: x\n\nbody\n\nTodo: T-001\nTests: n/a: tooling only\nCo-Authored-By: x <x@example.invalid>\n')"
expect "DoD refuses missing trailers" 1 "$(dod 'feat: x\n\nbody\n')"
expect "DoD refuses an unknown T-NNN" 1 "$(dod 'feat: x\n\nTodo: T-999\nTests: n/a: tooling only\n')"
expect "DoD refuses a Tests: path that does not exist" 1 "$(dod 'feat: x\n\nTodo: T-001\nTests: tests/Nope/MissingTest.php\n')"
expect "DoD refuses a \$NAME in the subject" 1 "$(dod 'feat: \$ACTIVATE_RELEASE x\n\nTodo: T-001\nTests: n/a: tooling only\n')"
expect "DoD exempts a merge" 0 "$(dod 'Merge branch x\n')"

# ── 5. Review registry + pre-push gate ───────────────────────────────────────────────────────────
mkdir -p "$REPO/app/Services"; echo '<?php // x' >"$REPO/app/Services/Z.php"
git add app/Services/Z.php && git -c core.hooksPath=/dev/null commit -qm "feat: z" && ok
sha=$(git rev-parse HEAD)
RR="$REPO/scripts/review-registry.sh"
bash "$RR" open "$sha" "laravel-security-reviewer documentation-maintainer" >/dev/null 2>&1; expect "registry open" 0 $?
push() { printf 'refs/heads/main %s refs/heads/main %s\n' "$(git rev-parse HEAD)" "$(git rev-parse origin/main)" \
         | PREPUSH_SUITE_TIMEOUT=5 bash "$REPO/.githooks/pre-push" origin "$BARE" >/dev/null 2>&1; echo $?; }
expect "pre-push refuses an unreviewed commit" 1 "$(push)"
printf 'report\n```json\n[{"severity":"HIGH","file":"app/Services/Z.php","line":1,"scenario":"x"}]\n```\n' >"$SB/rep-high"
printf 'clean\n```json\n[]\n```\n' >"$SB/rep-clean"
bash "$RR" record "$sha" laravel-security-reviewer 0 "x" >/dev/null 2>&1; expect "record without a report is refused" 1 $?
bash "$RR" record "$sha" laravel-security-reviewer 2 "x" --findings-file "$SB/rep-high" >/dev/null 2>&1; expect "record with a wrong count is refused" 1 $?
bash "$RR" record "$sha" laravel-security-reviewer 1 "x" --findings-file "$SB/rep-high" >/dev/null 2>&1; expect "record a HIGH" 0 $?
bash "$RR" record "$sha" documentation-maintainer 0 "x" --findings-file "$SB/rep-clean" >/dev/null 2>&1; expect "record a clean lane" 0 $?
bash "$RR" complete "$sha" >/dev/null 2>&1; expect "complete refused while a HIGH has no status" 1 $?
bash "$RR" waive "$sha" "pas besoin" >/dev/null 2>&1; expect "waive refused over a blocking finding" 1 $?
bash "$RR" record "$sha" laravel-security-reviewer 0 "x" --findings-file "$SB/rep-clean" >/dev/null 2>&1; expect "a re-record cannot erase an unstatused HIGH" 1 $?
bash "$RR" handle "$sha" laravel-security-reviewer 0 "rejected:out-of-scope" >/dev/null 2>&1; expect "a rejection needs its detail" 1 $?
bash "$RR" handle "$sha" laravel-security-reviewer 0 "todo:T-999" >/dev/null 2>&1; expect "todo: must name a live item" 1 $?
bash "$RR" handle "$sha" laravel-security-reviewer 0 "fixed:$sha" >/dev/null 2>&1; expect "fixed: cannot be the reviewed commit" 1 $?
bash "$RR" handle "$sha" laravel-security-reviewer 0 "todo:T-002" >/dev/null 2>&1; expect "handle todo:T-002" 0 $?
bash "$RR" complete "$sha" >/dev/null 2>&1; expect "complete once every blocking finding has a status" 0 $?
# The suite cannot run in the sandbox (no artisan): the gate refuses for THAT reason only, not the review.
out=$(printf 'refs/heads/main %s refs/heads/main %s\n' "$sha" "$(git rev-parse origin/main)" | PREPUSH_SUITE_TIMEOUT=5 bash "$REPO/.githooks/pre-push" origin "$BARE" 2>&1)
grep -q 'not reviewed' <<<"$out" && bad "pre-push still reports the reviewed commit as unreviewed" || ok
# A CRITICAL cannot be rejected.
echo '<?php // y' >"$REPO/app/Services/W.php"; git add app/Services/W.php && git -c core.hooksPath=/dev/null commit -qm "feat: w"
sha2=$(git rev-parse HEAD)
bash "$RR" open "$sha2" "laravel-security-reviewer" >/dev/null 2>&1
printf '```json\n[{"severity":"CRITICAL","file":"app/Services/W.php","line":1,"scenario":"x"}]\n```\n' >"$SB/rep-crit"
bash "$RR" record "$sha2" laravel-security-reviewer 1 "x" --findings-file "$SB/rep-crit" >/dev/null 2>&1
bash "$RR" handle "$sha2" laravel-security-reviewer 0 "rejected:false-positive:app/Services/W.php:1" >/dev/null 2>&1; expect "a CRITICAL cannot be rejected" 1 $?
printf '```json\n[{"severity":"Medium","file":"x","line":1,"scenario":"x"}]\n```\n' >"$SB/rep-misspelt"
bash "$RR" record "$sha2" documentation-maintainer 1 "x" --findings-file "$SB/rep-misspelt" >/dev/null 2>&1
bash "$RR" status "origin/main..HEAD" >/dev/null 2>&1; expect "status reports unreviewed/blocked commits" 1 $?

# ── 6. Post-commit hook: HEAD movement routes and opens the entry ───────────────────────────────
echo '<?php // v' >"$REPO/app/Services/V.php"
jq -n '{tool_use_id:"pc1",session_id:"s1",tool_input:{command:"git commit"}}' | bash "$REPO/.claude/hooks/pre-bash-record-head.sh" >/dev/null 2>&1
git add app/Services/V.php && git -c core.hooksPath=/dev/null commit -qm "feat: v"
out=$(jq -n '{tool_use_id:"pc1",session_id:"s1",tool_input:{command:"git commit"}}' | bash "$REPO/.claude/hooks/post-commit-review.sh" 2>/dev/null)
grep -q 'post-commit-review' <<<"$out" && ok || bad "post-commit hook must emit its directive: ${out:0:200}"
[[ -f "$REPO/.claude/reviews/$(git rev-parse HEAD).json" ]] && ok || bad "post-commit hook must open the registry entry"

# ── 7. Contract in sync (on the real checkout, read-only) ───────────────────────────────────────
if command -v node >/dev/null; then
    node "$SRC/scripts/sync-review-contract.mjs" --check >/dev/null 2>&1; expect "review contract in sync in every agent" 0 $?
fi

# ── 8. Session start: silent JSON or nothing, never an error ────────────────────────────────────
out=$(bash "$REPO/.claude/hooks/session-start-reminders.sh" 2>/dev/null); rc=$?
expect "session-start exits 0" 0 "$rc"
[[ -z "$out" ]] || jq -e '.hookSpecificOutput.additionalContext' >/dev/null <<<"$out" && ok || bad "session-start output is not valid JSON: ${out:0:200}"

echo "test-hooks: $pass passed, $failn failed"
(( failn == 0 ))

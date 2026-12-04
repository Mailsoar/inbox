#!/usr/bin/env bash
# PreToolUse (Bash): refuse the commands that would cost inbox data or a working tree. This checkout
# IS the live dev site (`current` points at it) and its .env points at the live database `inbox` as
# the `forge` superuser: a wipe, a rollback or a test suite run with a cached config destroys it.
#
# Ported from AEDA's guard on 2026-12-04 (« AEDA T-NNN » in comments = AEDA's backlog). The command
# is parsed by lib/cmdsplit.py into the simple commands it runs (heredoc bodies dropped,
# `NAME=v`/env/sudo/timeout prefixes stripped, `sh -c` bodies examined, the directory of each
# command tracked through `cd` and `git -C`), then each is matched. Each artisan rule matches the
# command name as Symfony resolves it (abbreviations such as `db:w`, global options before the name,
# both readings of `--env X`).
#
# Escape hatch, for the rare deliberate case — it covers ONLY the command it prefixes:
#   INBOX_GUARD_BYPASS="<reason>" <command>
# Journaled, and the session is told which rule it waved through. EXCEPT three rules with NO bypass:
#   - what switches the git hooks off (--no-verify, `git commit -n`, core.hooksPath): a refused
#     trailer, review or gate is fixed, not skipped; a real emergency is the user's own terminal;
#   - a test run while bootstrap/cache/config.php exists: the cached config ignores phpunit.xml and
#     RefreshDatabase would wipe the live database. Run `php artisan config:clear` first. A test run
#     in a directory the guard cannot read (`cd "$X"`, `cd $(…)`, `cd -`) is refused the same way:
#     write the directory literally;
#   - a command nested too deep to be read (`#too-deep`): it may hide one of the above.
# Out of reach by design (threat model: errors, not malice — lib/common.sh): a command run by another
# interpreter (`php -r 'passthru(…)'`), a name produced by a substitution (`"$(echo db:wipe)"`),
# a git alias, git's config environment variables, a redirection placed before the command.
# Safety net (cmdsplit.artisan_anywhere): any `artisan` token or any string holding `artisan` in a
# command other than git is read as an artisan call, whatever wraps it (`eval`, `su -c`, unknown
# wrappers). Cost: `echo`, `grep`, `gh --body`, `python3 -c` mentioning a guarded artisan command are
# refused too (split the command or use INBOX_GUARD_BYPASS). A command nested more than 3 levels deep
# cannot be read and is refused, with no bypass. Git rules inside `eval` or a here-string are not read.
# Exit 2 = refused, 0 = allowed. Tests: scripts/test-hooks.sh.
set -uo pipefail
HOOK_NAME=bash-guard
DIR="$(dirname "$0")"
source "$DIR/lib/common.sh"
HOOK_INPUT=$(cat)

# crude_check <why>: the parser cannot run (a tool is missing) or crashed. That must not switch the
# guard off: fall back to a crude match on the whole text (false positives possible, never a silent
# pass), and say why. Before the audit of 2026-12-04 a missing jq/python3 let everything through.
crude_check() {
    local why=$1
    hook_log "$why — crude fallback: ${cmd:0:120}"
    # What switches the git hooks off is refused even with the bypass prefix (AEDA T-289). Anchored `-…n…` so
    # `git commit --amend --no-edit` does not match through `-amen`; `no-veri` also catches
    # --no-verify-signatures here, an accepted cost of a parser crash only.
    if grep -qiE 'no-veri|hookspath' <<<"$cmd" \
       || grep -qE 'git[[:space:]].*commit.*(^|[[:space:]])-[a-zA-Z]*n[a-zA-Z]*([[:space:]]|$)' <<<"$cmd"; then
        hook_log "refused (no bypass): git hooks off, $why — ${cmd:0:200}"
        echo "bash-guard: REFUSED — $why and the text looks like it switches the git hooks off (--no-verify, commit -n, core.hooksPath). There is no bypass for that: fix the trailer, the review status or the gate; split the command if this is a false match." >&2
        exit 2
    fi
    # Any `artisan` at all: the rules match Symfony abbreviations (`db:w`) and global options, which a
    # regex on the raw text cannot follow, so the fallback refuses every artisan call (review of
    # e6745a973, LOW). Only a pathological input (1200 nested `$(`) has been seen to crash the parser.
    if grep -qE 'artisan|git[[:space:]].*(checkout|switch|restore|reset[[:space:]].*--hard|clean[[:space:]].*-[a-zA-Z]*f)' <<<"$cmd" \
       && ! grep -qE '^[[:space:]]*INBOX_GUARD_BYPASS=[^[:space:]]' <<<"$cmd"; then
        echo "bash-guard: REFUSED — $why and the text contains an artisan call or a guarded git command; split the command, or prefix INBOX_GUARD_BYPASS=\"<reason>\"." >&2
        exit 2
    fi
    exit 0
}

if ! require_tools jq python3; then
    # Without jq the payload cannot be read: match the raw JSON (an escaped quote stays a quote).
    if command -v jq >/dev/null 2>&1; then cmd=$(payload .tool_input.command); else cmd=$HOOK_INPUT; fi
    crude_check "a required tool (jq or python3) is missing"
fi
cmd=$(payload .tool_input.command)
[[ -z "$cmd" ]] && exit 0
cwd=$(payload .cwd); [[ -z "$cwd" ]] && cwd="$INBOX_ROOT"
root=$(realpath -m "$INBOX_ROOT")

parsed=$(python3 "$DIR/lib/cmdsplit.py" "$cwd" <<<"$cmd" 2>/dev/null) || crude_check "the command parser failed"

raw=${cmd//$'\\\n'/}   # the raw text with its line continuations joined (the --env check below)
refused=""; waived=""; warned=""; hard=""
flag() { # bypass rule why
    if [[ "$1" != "-" ]]; then
        waived+="  - $2 (bypass: $1)"$'\n'; hook_log "BYPASS ($1): $2 — ${cmd:0:200}"
    else
        refused+="  - $2 — $3"$'\n'; hook_log "refused: $2 — ${cmd:0:200}"
    fi
    return 0
}
in_this_tree() { # dir → is it this checkout (not a worktree, not elsewhere)? Unknown ('?') = yes.
    [[ "$1" == "?" || "$1" == "-" ]] && return 0
    local d; d=$(realpath -m "$1")
    [[ "$d" == "$root" || "$d" == "$root"/* ]] && [[ "$d" != "$root/.claude/worktrees"* ]]
}

# artisan_args <simple command> → sets `a_reads` to the readings "artisan <command> <args…>" of an
# artisan call, Symfony's GLOBAL options removed from in front of the command name (empty when the
# command is not an artisan call), and `a_env` to 1 when a `--env` stood among them. Every artisan rule
# below matches each reading, never the raw command: `php artisan -n migrate:fresh` or
# `--env=testing db:wipe` runs the command exactly like the bare form, and before this normalisation
# every rule anchored the command name right after `artisan` and let them all through (review of
# b694cb6e7, HIGH).
# Read like Symfony's ArgvInput: a token starting with `-` is an option and is skipped; `--` ends the
# options; `--env` is the one global option taking a value (Laravel declares it VALUE_OPTIONAL).
# Its space form `--env X` is ambiguous, so BOTH readings are kept and checked (fail closed):
#   * X is the value and the command comes after it — the case when Laravel's first, application-level
#     bind parsed `--env` (`php artisan --env a:b migrate:fresh` runs migrate:fresh);
#   * X is the command — getFirstArgument() (ArgvInput.php:284-288) consumes X only when that bind
#     read `--env` to the value X, and the bind's errors are discarded (Application.php:267-272): an
#     option the application does not know placed before `--env` (`--force`, `--seed`, `--database=`)
#     or a later `--env=` leaves X as the command, so `php artisan --force --env db:wipe` runs db:wipe
#     (review of e6745a973, HIGH; measured with `php artisan --raw --env list about`, which runs list).
# X is never taken when it starts with `-` (ArgvInput.php:247-249). What cmdsplit cannot hand over
# faithfully — a quoted, escaped or substituted `--env` value, whose token boundaries are lost — is
# refused by the caller. php's own options (`php -d x=y artisan`) are already removed by cmdsplit.
artisan_args() {
    a_reads=(); a_env=0
    local -a t
    read -ra t <<<"$1"
    local i=0 n=${#t[@]}
    [[ "${t[0]:-}" =~ ^php[0-9.]*$ ]] && i=1
    [[ "${t[i]:-}" =~ ^([^[:space:]]*/)?artisan$ ]] || return 0
    i=$((i + 1))
    # `pre`: the options typed before the command name, `--env` and its value excepted. Symfony binds
    # the WHOLE argv against the command's definition once the command is found, so
    # `php artisan --purge stats:dispatch-collection --date=2020-01-01` purges exactly like the
    # option written after the name; they are put back right after the command name in every reading,
    # in their order, so a rule reading the last occurrence still reads the right one (AEDA T-330).
    local -a pre=() alt=()
    while (( i < n )); do
        case "${t[i]}" in
            --) i=$((i + 1)); break ;;
            --env) a_env=1
                if [[ -n "${t[i+1]:-}" && "${t[i+1]}" != -* ]]; then
                    alt+=("$(artisan_reading $((i + 1)) "${pre[@]}")"); i=$((i + 2))
                else
                    i=$((i + 1))
                fi ;;
            --env=*) a_env=1; i=$((i + 1)) ;;
            -*) pre+=("${t[i]}"); i=$((i + 1)) ;;
            *) break ;;
        esac
    done
    a_reads=("$(artisan_reading "$i" "${pre[@]}")" "${alt[@]}")
}

# artisan_reading <index of the command name in t> <options to put back…> → "artisan <name> <options…>
# <rest…>" (reads the caller's `t`). No name: just "artisan", so no rule matches an option as a name.
artisan_reading() {
    local s=$1; shift
    [[ -n "${t[s]:-}" ]] || { echo "artisan"; return; }
    local -a r=(artisan "${t[s]}" "$@" "${t[@]:s+1}")
    echo "${r[*]}"
}

# artisan_opt <name> → reads the option --<name> in the reading `a` the way Symfony's ArgvInput binds
# it, and sets `opt_given` (1 when the option appears, as `--name=v` or `--name v`) and `opt_val`.
# The LAST occurrence decides, even when its value cannot be read: `--days=3 --days $(echo 180)`
# runs with 180, and cmdsplit has erased the `$(…)`, so the last value is empty and the caller refuses
# it — keeping the earlier `3` was a fail-open (AEDA T-330, laravel-security-reviewer). A `--name` with no
# next token, or followed by an option, is empty too. `--` ends the options. The one place each artisan
# rule reads an option value; three hand-copied loops before it, each trap of the purge rule's comment
# below was a fail-open born in one copy (architecture-steward, AEDA T-330).
artisan_opt() {
    opt_given=0; opt_val=""
    local -a w; read -ra w <<<"$a"
    local k=2 m=${#w[@]}
    while (( k < m )); do
        case "${w[k]}" in
            --) break ;;
            "--$1="*) opt_given=1; opt_val="${w[k]#--"$1"=}" ;;
            "--$1") opt_given=1; opt_val=""
                if [[ -n "${w[k+1]:-}" && "${w[k+1]}" != -* ]]; then opt_val="${w[k+1]}"; k=$((k + 1)); fi ;;
        esac
        k=$((k + 1))
    done
}

# artisan_is <full command name> → does the command name of `a` run that command? Matched the way
# Symfony's Application::find() resolves a name: exact, or the same number of `:` segments with each
# typed segment a prefix of the full one (`db:w`, `mi:fr`, `:fr`), case folded.
artisan_is() {
    [[ -n "$a" ]] || return 1
    local -a w; read -ra w <<<"$a"
    local typed="${w[1]:-}" full="$1"
    [[ -n "$typed" ]] || return 1
    typed="${typed,,}"
    local -a ts fs
    IFS=: read -ra ts <<<"$typed:"; IFS=: read -ra fs <<<"$full:"
    # (the trailing `:` keeps an empty last segment: `migrate:` has two segments, like Symfony's explode)
    (( ${#ts[@]} == ${#fs[@]} )) || return 1
    local k
    for k in "${!ts[@]}"; do
        [[ "${fs[k]}" == "${ts[k]}"* ]] || return 1
    done
    return 0
}

# Is a test runner about to run (artisan test, phpunit, paratest, pest)?
is_test_run() { # <simple command> → 0 when it runs the suite
    local -a t; read -ra t <<<"$1"
    local first="${t[0]:-}"
    [[ "$first" =~ ^php[0-9.]*$ ]] && first="${t[1]:-}"
    [[ "$first" =~ (^|/)(phpunit|paratest|pest)$ ]] && return 0
    artisan_is test && return 0
    return 1
}

# artisan_rules → the artisan rules, applied to the reading in `a` (called once per reading).
artisan_rules() {
    # DB-wiping, rollback and reseeding commands: .env points at the LIVE database `inbox`.
    for wipe in migrate:fresh migrate:refresh migrate:reset migrate:rollback db:wipe; do
        artisan_is "$wipe" && flag "$bypass" "artisan $wipe" "no DB-wiping or rollback command here: .env points at the live dev database inbox (superuser forge); a rollback runs the down() of a whole batch"
    done
    artisan_is db:seed && flag "$bypass" "artisan db:seed" "seeds the LIVE database inbox; run it only on the user's explicit go-ahead"
    # schema:dump rewrites database/schema/pgsql-schema.sql from the LIVE database (and --prune deletes
    # every migration file): the committed dump is what a fresh install and inbox_testing load.
    artisan_is schema:dump && flag "$bypass" "artisan schema:dump" "rewrites database/schema/pgsql-schema.sql from the live database (--prune deletes the migrations); only on the user's go-ahead"
    # The config cache makes the test suite ignore phpunit.xml and run on the live database.
    if artisan_is config:cache || artisan_is optimize; then
        flag "$bypass" "artisan ${a#artisan }" "caches the configuration: the test suite would then ignore phpunit.xml and run on the live database; this dev checkout runs uncached"
    fi
    return 0
}
while IFS=$'\t' read -r bypass dir c; do
    [[ -z "${c:-}" ]] && continue
    # cmdsplit's marker for a command nested too deep to be read: refused, with no bypass — what it
    # hides may switch the git hooks off, which nothing may bypass (reviews of 34c7a96 and b71ce40).
    if [[ "$c" == '#too-deep' ]]; then
        hard+="  - a command nested more than 3 levels deep (bash -c inside bash -c …) cannot be checked"$'\n'
        hook_log "refused (no bypass): too deep — ${cmd:0:200}"
        continue
    fi
    # AEDA T-289: cmdsplit's marker for a call that switches the git hooks off. Refused in every directory
    # and whatever `bypass` says (the attempt is journaled with it): no rule for it honours the prefix.
    if [[ "$c" == '#git-hooks-off '* ]]; then
        hard+="  - git: ${c#\#git-hooks-off } switches the git hooks off"$'\n'
        hook_log "refused (no bypass${bypass:+, bypass \"$bypass\" ignored}): ${c} — ${cmd:0:200}"
        continue
    fi
    artisan_args "$c"
    # A `--env` before the command name whose value is quoted, escaped or substituted
    # (`--env "a b"`, `--env="a b"`, `"--env=a b"`, `--env=a\ b`, `--env $(…)`, `--env `…``):
    # cmdsplit dropped the quotes or erased the substitution, so where the value ends — and
    # therefore which token is the command — cannot be read. Refuse rather than guess (review of
    # 06f50778a, MEDIUM). Read on the raw text, which still has them — but only on the stretch that
    # starts at an `artisan` and runs to the next `;`, `&` or `|` outside quotes, so a quote around
    # `--env` in another command of the line (`… | grep -- '--env'`, `git commit -m "--env=x"`) does
    # not refuse the call (review of e6745a973, LOW). Line continuations are joined first.
    if [[ "$a_env" == 1 ]] && grep -qE -- "artisan([^;&|\"']|\"[^\"]*\"|'[^']*')*([\"']--env|--env(=|[[:space:]]+)[^[:space:]]*([\"'\`\\]|[$][(]))" <<<"$raw"; then
        flag "$bypass" "artisan --env <quoted, escaped or substituted value>" "the command name cannot be located after such an --env value; write --env=<name>, unquoted"
    fi
    # Each reading of the call (see artisan_args): the first is the command as Symfony usually finds
    # it, the others the `--env X` readings where X is the command.
    test_run=0
    for a in "${a_reads[@]}"; do artisan_rules; is_test_run "$c" && test_run=1; done
    a=""; is_test_run "$c" && test_run=1
    # A test run with a cached config: phpunit.xml is ignored and RefreshDatabase wipes the LIVE
    # database inbox. No bypass: `php artisan config:clear` is the fix, and it costs nothing.
    # Cache de config cherché aussi dans le répertoire où la commande s'exécute (session en
    # worktree, tests lancés dans un autre checkout), pas seulement dans $INBOX_ROOT (T-060)
    # Et dans le répertoire de la commande elle-même ($dir, après un `cd`) ou celui de son artisan
    # (`php /autre/artisan test`) : la session seule laissait passer les deux (revue r15).
    # Répertoire inconnu (`?` : `cd "$X"`, `cd -`…) : refusé, on ne peut pas vérifier (revue r16).
    # Jetons lus sans glob (`read -ra`), seulement pour un lancement de tests ; phpunit/pest appelés
    # par leur chemin comptent comme artisan.
    # Limite connue : cmdsplit rend la commande sans ses guillemets, et `read -ra` coupe alors un
    # chemin contenant une espace ; ce checkout-là n'est pas vérifié et le lancement passe.
    cached_config=0
    if (( test_run )); then
        if [[ "$dir" == "?" ]]; then
            hard+="  - test suite in a directory the guard cannot read (cd \"\$X\", cd \$(…), cd -): it cannot check that directory for bootstrap/cache/config.php. Write the directory literally"$'\n'
            hook_log "refused (no bypass): test run in an unreadable directory — ${cmd:0:200}"
        fi
        base="$dir"; [[ -z "$base" || "$base" == "-" || "$base" == "?" ]] && base="$cwd"
        config_roots=("$INBOX_ROOT" "$cwd" "$base")
        read -ra toks <<<"$c"
        for tok in "${toks[@]}"; do
            case "$tok" in
                */artisan) root="${tok%/artisan}" ;;
                */vendor/bin/*) root="${tok%/vendor/bin/*}" ;;
                */vendor/phpunit/phpunit/phpunit) root="${tok%/vendor/phpunit/*}" ;;
                *) continue ;;
            esac
            [[ "$root" == /* ]] || root="$base/$root"
            config_roots+=("$root")
        done
        for root in "${config_roots[@]}"; do
            [[ -n "$root" && -f "$root/bootstrap/cache/config.php" ]] && cached_config=1
        done
    fi
    if (( test_run && cached_config )); then
        hard+="  - test suite with bootstrap/cache/config.php present: the cached config ignores phpunit.xml, the tests would run (and RefreshDatabase wipe) the live database inbox. Run « php artisan config:clear » first"$'\n'
        hook_log "refused (no bypass): test run with a cached config — ${cmd:0:200}"
    fi
    # A command name built at run time (`$'migrate:fresh'`, `migrate$EMPTY:fresh`, `db:w${x:-}`):
    # cmdsplit keeps the `$`, so no rule can match it. Refused on the first reading only — an `--env $X`
    # value read as a command would refuse every `--env "$APP_ENV"`-style call. A name produced by a
    # substitution (`"$(echo db:wipe)"`) is erased by cmdsplit and stays out of reach (documented limit).
    if (( ${#a_reads[@]} )); then
        read -ra aw <<<"${a_reads[0]}"
        if [[ "${aw[1]:-}" == *'$'* ]]; then
            flag "$bypass" "artisan ${aw[1]} (command name built at run time)" "the guard cannot tell which command this runs; write the command name literally"
        fi
    fi

    # ── git: only in THIS checkout (/current serves it; other sessions work in it).
    [[ "$c" =~ ^git[[:space:]] ]] || continue
    in_this_tree "$dir" || continue
    if [[ "$c" =~ ^git[[:space:]]+(checkout|switch)([[:space:]]|$) ]]; then
        flag "$bypass" "git ${BASH_REMATCH[1]}" "/current serves this tree and other sessions work in it; use a worktree"
    fi
    if [[ "$c" =~ ^git[[:space:]]+restore([[:space:]]|$) ]]; then
        # --staged alone only touches the index; anything reaching the worktree discards edits.
        if ! [[ "$c" =~ [[:space:]](--staged|-S)([[:space:]]|$) ]] || [[ "$c" =~ [[:space:]](--worktree|-W)([[:space:]]|$) ]]; then
            flag "$bypass" "git restore (worktree)" "discards uncommitted edits, possibly another session's"
        fi
    fi
    if [[ "$c" =~ ^git[[:space:]]+reset([[:space:]].*)?[[:space:]]--hard([[:space:]]|$) ]]; then
        flag "$bypass" "git reset --hard" "other sessions keep uncommitted work in this tree"
    fi
    if [[ "$c" =~ ^git[[:space:]]+clean([[:space:]].*)?[[:space:]](-[a-zA-Z]*f[a-zA-Z]*|--force)([[:space:]]|$) ]]; then
        flag "$bypass" "git clean -f" "deletes untracked files, including other sessions' new files"
    fi
    if [[ "$c" =~ ^git[[:space:]]+stash([[:space:]]|$) ]] && ! [[ "$c" =~ ^git[[:space:]]+stash[[:space:]]+(list|show|pop|apply|drop|branch)([[:space:]]|$) ]] && ! [[ "$c" =~ [[:space:]]--([[:space:]]|$) ]]; then
        warned+="bare \`git stash\` takes every session's changes in this shared checkout — prefer \`git stash push -- <paths>\`. "
        hook_log "warned: bare git stash — ${cmd:0:120}"
    fi
done <<<"$parsed"

if [[ -n "$refused" || -n "$hard" ]]; then
    {
        echo "bash-guard: REFUSED"
        printf '%s' "$hard" "$refused"
        if [[ -n "$hard" ]]; then
            echo "No bypass for the rules above. Test run: « php artisan config:clear », then run the tests again. Git hooks: a refused commit-msg or pre-commit means fixing the trailer (it may say n/a: <reason>) or the guard; a refused push means review-registry.sh (waive, handle … todo:T-NNN) or fixing the gate. Re-pointing core.hooksPath after a release move is the user's to run: git config core.hooksPath $INBOX_ROOT/.githooks"
        fi
        if [[ -n "$refused" ]]; then
            echo "Deliberate and understood? Prefix THAT command with INBOX_GUARD_BYPASS=\"<reason>\" (journaled)."
        fi
    } >&2
    exit 2
fi
msg=""
[[ -n "$waived" ]] && msg+="bash-guard: bypass applied to: ${waived//$'\n'/ } "
[[ -n "$warned" ]] && msg+="bash-guard: $warned"
[[ -n "$msg" ]] && jq -n --arg m "$msg" '{systemMessage:$m}'
exit 0

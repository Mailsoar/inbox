#!/usr/bin/env python3
"""Split a Bash tool command into the simple commands it will run, for the guard hooks.

Output: one line per simple command, tab-separated:
    <bypass reason or ->  <directory the command runs in, or ->  <normalized command>

What the regex approach it replaces got wrong (security review of 7d9c69b4, all reproduced):
  - a leading `NAME=value`, `env`, `sudo -u x`, `timeout 600`, `time`, `nohup`, `nice` hid the
    command (`DB_DATABASE=forge_testing php artisan migrate:fresh` passed);
  - `bash -c "…"` / `sh -c '…'` bodies were deleted with the quotes, never checked;
  - an apostrophe inside double quotes paired with a later `'` and swallowed the chain;
  - every line of a heredoc body was checked as a command (commit messages refused);
  - `cd ../worktree && git checkout -b x` was refused although it never touches this tree.
Threat model: errors, not malice (.claude/hooks/lib/common.sh).
"""
import os
import re
import shlex
import sys

OPERATORS = {';', '&&', '||', '|', '&', '(', ')', '|&', ';;', '\n'}
WRAPPERS = {'env', 'sudo', 'time', 'timeout', 'nohup', 'nice', 'command', 'exec', 'xargs',
            'builtin', 'stdbuf', 'ionice', 'chronic', 'flock', 'watch', 'setsid', 'chrt',
            'taskset', 'unbuffer', 'doas', 'runuser'}
# Options of a wrapper that take a separate value: the value is NOT the wrapped command.
VALUE_OPTS = {
    'sudo': {'-u', '-g', '-C', '-D', '-h', '-p', '-r', '-t', '-U', '-T', '--user', '--group',
             '--close-from', '--chdir', '--host', '--prompt', '--role', '--type', '--other-user',
             '--command-timeout'},
    'nice': {'-n', '--adjustment'},
    'env': {'-u', '--unset', '-C', '--chdir'},
    'ionice': {'-c', '-n', '-p', '-P', '-u', '--class', '--classdata', '--pid', '--pgid', '--uid'},
    'xargs': {'-n', '-L', '-P', '-s', '-I', '-d', '-E', '-a', '--max-args', '--max-lines',
              '--max-procs', '--max-chars', '--delimiter', '--arg-file', '--process-slot-var'},
    'flock': {'-w', '-E', '--timeout', '--conflict-exit-code'},
    'timeout': {'-k', '-s', '--kill-after', '--signal'},
    'watch': {'-n', '--interval', '-d', '--differences', '-q', '--equexit'},
    'stdbuf': {'-i', '-o', '-e', '--input', '--output', '--error'},
}
# `find … -exec CMD … ;` runs CMD: the tokens after these actions are a command (audit 2026-12-04).
FIND_EXEC = {'-exec', '-execdir', '-ok', '-okdir'}
KEYWORDS = {'if', 'then', 'else', 'elif', 'fi', 'do', 'done', 'while', 'until', '!', '{', '}'}
SHELLS = {'bash', 'sh', 'zsh', 'dash'}
ASSIGN = re.compile(r'^[A-Za-z_][A-Za-z0-9_]*=')
# `<<` not `<<<` (a here-string has no body).
UNKNOWN_DIR = '?'
# Heredoc delimiter: a word (letters, digits, _ . -), optionally quoted or backslash-quoted.
OPENER_WORD = re.compile(r"(-?)[ \t]*(\\|['\"]?)([A-Za-z_][A-Za-z0-9_.-]*)(?:['\"]?)")
SHELL_WORD = re.compile(r"(^|[\s|;&(])(\S*/)?(bash|sh|zsh|dash)(\s|$)")


def scan(text):
    """Public entry: returns (cleaned text, [bodies to check as commands])."""
    out, subs, _ = _scan(text, 0, False)
    return out, subs


def _scan(text, i, in_subst):
    """ONE quote-aware pass, the way bash reads a command:
      - `# …` is a comment only at the start of a word, outside quotes, up to the end of the line;
      - `\\`+newline is a line continuation (joined, not a separator);
      - `<<WORD` (not `<<<`, not inside `$((…))`) opens a heredoc: its body is data and dropped,
        unless the line feeds a shell (`bash <<X`, `sudo -u x bash <<X`, `cat <<E | sh`): then the
        body is commands and goes to the bodies to check;
      - `` `…` `` and `$(…)` — unquoted or inside "…", never inside '…' — are command
        substitutions: scanned recursively (heredocs and quotes included, so a quoted-delimiter
        heredoc inside `"$(cat <<'EOF' … EOF)"` stays data), body returned, replaced by a space;
      - `$'…'` honours `\\'`.
    With in_subst, stops at the `)` closing the substitution and returns its index + 1."""
    out, subs, n = [], [], len(text)
    q = None            # None, "'", '"', "$'"
    pending = []        # heredocs opened on the current line: (dash, word)
    line_start = i
    depth = 0
    while i < n:
        c = text[i]
        if q == "'":
            out.append(c); i += 1
            if c == "'":
                q = None
            continue
        if q == "$'":
            out.append(c)
            if c == '\\' and i + 1 < n:
                out.append(text[i + 1]); i += 2; continue
            i += 1
            if c == "'":
                q = None
            continue
        if c == '\\' and i + 1 < n:
            if text[i + 1] == '\n':          # line continuation
                i += 2; continue
            out.append(c); out.append(text[i + 1]); i += 2; continue
        if c == '`':
            j, body = i + 1, []
            while j < n and text[j] != '`':
                if text[j] == '\\' and j + 1 < n:
                    body.append(text[j + 1]); j += 2; continue
                body.append(text[j]); j += 1
            subs.append(''.join(body)); out.append(' '); i = j + 1
            continue
        if c == '$' and text.startswith('$((', i):
            # arithmetic: copy through to the matching `))` (a `<<` in it is a shift)
            j = text.find('))', i)
            j = n if j == -1 else j + 2
            out.append(text[i:j]); i = j
            continue
        if c == '$' and text.startswith('$(', i):
            body, bsubs, j = _scan(text, i + 2, True)
            subs.append(body); subs.extend(bsubs); out.append(' '); i = j
            continue
        if q == '"':
            out.append(c); i += 1
            if c == '"':
                q = None
            continue
        # unquoted
        if c in '<>' and text.startswith('(', i + 1):
            # process substitution `<(…)` / `>(…)` runs its body like `$(…)` (audit 2026-12-04:
            # `cat <(php artisan db:wipe)` went through)
            body, bsubs, j = _scan(text, i + 2, True)
            subs.append(body); subs.extend(bsubs); out.append(' '); i = j
            continue
        if in_subst:
            if c == '(':
                depth += 1
            elif c == ')':
                if depth == 0:
                    return ''.join(out), subs, i + 1
                depth -= 1
        if c == "'":
            q = "$'" if out and out[-1] == '$' else "'"
            out.append(c); i += 1; continue
        if c == '"':
            q = '"'; out.append(c); i += 1; continue
        if c == '#' and (i == 0 or text[i - 1] in ' \t\n;&|()'):
            while i < n and text[i] != '\n':
                i += 1
            continue
        if c == '<' and text.startswith('<<', i) and not text.startswith('<<<', i) and (i == 0 or text[i - 1] != '<'):
            m = OPENER_WORD.match(text, i + 2)
            if m:
                # quoted ('EOF', "EOF", \EOF): the body is pure data; unquoted: bash expands $(…)
                # and backticks in it — those run.
                pending.append((m.group(1), m.group(3), m.group(2) != ''))
                out.append(text[i:m.end()]); i = m.end(); continue
        if c == '\n':
            out.append(c); i += 1
            if pending:
                keep = bool(SHELL_WORD.search(text[line_start:i]))
                for dash, word, quoted in pending:
                    body = []
                    while i < n:
                        e = text.find('\n', i)
                        e = n if e == -1 else e
                        line = text[i:e]
                        i = e + 1 if e < n else n
                        cmp = (line.lstrip('\t') if dash else line).rstrip('\r')
                        # `EOF)` closes both the heredoc and an enclosing `$(`
                        if cmp == word:
                            break
                        if in_subst and cmp == word + ')':
                            i = text.rfind(')', 0, e)   # the `)` is read next: closes the `$(`
                            break
                        body.append(line)
                    if keep and body:
                        subs.append('\n'.join(body))  # scanned in its turn by emit()
                    elif body and not quoted:
                        # data, but its substitutions execute
                        _, bsubs, _ = _scan('\n'.join(body).replace("'", ' ').replace('"', ' '), 0, False)
                        subs.extend(bsubs)
                pending = []
            line_start = i
            continue
        out.append(c); i += 1
    return ''.join(out), subs, n


def tokens(text):
    """Newlines stay separators (a token '\\n'); comments are removed beforehand, by scan(),
    never by shlex."""
    lex = shlex.shlex(text, posix=True, punctuation_chars=';&|()<>\n')
    lex.whitespace = ' \t\r'
    lex.whitespace_split = True
    lex.commenters = ''
    try:
        return list(lex)
    except ValueError:
        # Unbalanced quotes: fall back to a plain split rather than hiding the command.
        return text.replace('\n', ' ; ').split()


def unwrap(seg):
    """Strip assignments, wrappers and shell keywords; return (bypass, tokens)."""
    bypass = None
    i = 0
    while i < len(seg):
        t = seg[i]
        if ASSIGN.match(t):
            if t.startswith('INBOX_GUARD_BYPASS='):
                # An empty reason is not a bypass: the reason is what makes it deliberate.
                bypass = t.split('=', 1)[1].strip() or bypass
            i += 1
            continue
        if t in KEYWORDS:
            i += 1
            continue
        base = os.path.basename(t)
        if base == 'find' or t in FIND_EXEC:
            # handle() splits every -exec/-execdir/-ok of the line, not only the first one
            return bypass, seg[i:]
        if base in WRAPPERS:
            i += 1
            # options of the wrapper, and the value of those that take one, short or long
            # (`nice --adjustment 5 php …`, `sudo --user forge php …`: revue de ffc43d8)
            while i < len(seg) and seg[i].startswith('-') and seg[i] != '-':
                opt = seg[i]
                i += 1
                name, eq, inline = opt.partition('=')
                if base == 'env' and (name in ('-S', '--split-string') or opt.startswith('-S')):
                    # -S CHAINE : la chaîne EST la commande ; on la remet dans le flot
                    value = inline if eq else (opt[2:] if name.startswith('-S') and len(opt) > 2 and not opt.startswith('--') else None)
                    if value is None and i < len(seg):
                        value, i = seg[i], i + 1
                    try:
                        seg = seg[:i] + shlex.split(value or '') + seg[i:]
                    except ValueError:
                        seg = seg[:i] + (value or '').split() + seg[i:]
                    continue
                if eq:
                    continue  # --opt=valeur : la valeur est dans le jeton
                if name in VALUE_OPTS.get(base, ()):
                    i += 1
            # chrt PRIORITÉ CMD, taskset MASQUE CMD : un argument positionnel avant la commande
            if base in ('chrt', 'taskset') and i < len(seg):
                i += 1
            if base == 'timeout' and i < len(seg) and re.match(r'^\d', seg[i]):
                i += 1
            if base == 'flock' and i < len(seg):
                i += 1  # the lock file
            continue
        break
    return bypass, seg[i:]


def emit(text, cwd, depth, out, inherited_bypass=None):
    if depth > 3:
        # Trop imbriqué pour être lu : refusé, jamais ignoré (revue de 34c7a96, HIGH : quatre
        # `bash -c` emboîtés passaient sans contrôle)
        out.append((inherited_bypass, cwd, '#too-deep'))
        return
    text, substitutions = scan(text)
    # Command substitution with backticks runs a command too.
    for body in substitutions:
        emit(body, cwd, depth + 1, out, inherited_bypass)
    stack, seg = [], []
    for t in tokens(text) + [';']:
        # `t and`: an empty argument (`""`) is a token too; the empty set is a subset of anything, so it
        # used to end the command right there (`git config core.hooksPath ""` lost its value, AEDA T-289).
        if t in OPERATORS or (t and set(t) <= set(';&|()\n')):
            if seg:
                cwd = handle(seg, cwd, depth, out, inherited_bypass)
            seg = []
            # A subshell's `cd` does not outlive it.
            for ch in t:
                if ch == '(':
                    stack.append(cwd)
                elif ch == ')' and stack:
                    cwd = stack.pop()
        else:
            seg.append(t)


# git's global options that take their value as the NEXT token (git 2.43). `--config-env` and
# `--attr-source` were not skipped before AEDA T-289, so `git --config-env k=v checkout main` read as the
# subcommand `k=v` and escaped the checkout rule (architecture-steward, laravel-security-reviewer).
GIT_GLOBAL_WITH_VALUE = ('-c', '--git-dir', '--work-tree', '--namespace', '--exec-path', '--config-env', '--attr-source')


def git_argv(cmd, cwd):
    """The ONE reader of a git call's argv: (directory, -c/--config-env pairs, subcommand, its args).

    The pre-bash guard's git rules and AEDA T-289's hook check read it; AEDA T-290 is meant to read push refspecs
    from the same result rather than walk the options again.
    """
    gdir, j, configs = cwd, 1, []
    while j < len(cmd) and cmd[j].startswith('-'):
        opt = cmd[j]
        if opt == '-C' and j + 1 < len(cmd):
            t = cmd[j + 1]
            gdir = UNKNOWN_DIR if ('$' in t or gdir == UNKNOWN_DIR) else os.path.normpath(os.path.join(gdir, t))
            j += 2
        elif opt in GIT_GLOBAL_WITH_VALUE and j + 1 < len(cmd):
            if opt in ('-c', '--config-env'):
                configs.append(cmd[j + 1])
            j += 2
        elif opt.startswith('--config-env='):
            configs.append(opt[len('--config-env='):])
            j += 1
        elif opt.startswith('-c') and not opt.startswith('--'):
            configs.append(opt[2:])   # git 2.43 refuses the attached form; refusing it here costs nothing
            j += 1
        else:
            j += 1
    sub = cmd[j] if j < len(cmd) else ''
    return gdir, configs, sub, cmd[j + 1:]


def _no_verify(tok):
    """A unique abbreviation of --no-verify, as git's parse-options accepts it. `--no-veri` is the
    shortest (`--no-ver` is ambiguous with --no-verbose); NEVER `startswith('--no-veri')`, which
    would hard-refuse `git merge --no-verify-signatures`."""
    return len(tok) >= 9 and '--no-verify'.startswith(tok)


def _hookspath(key):
    return key.split('=', 1)[0].strip().lower() == 'core.hookspath'


# Options taking their value as the next token, per subcommand (`git <sub> -h`, git 2.43). Skipping one
# that takes no value could only cause a false positive, never a miss.
_LONG_WITH_VALUE = {
    'commit': {'--message', '--file', '--reuse-message', '--reedit-message', '--fixup', '--squash',
               '--author', '--date', '--template', '--cleanup', '--trailer', '--pathspec-from-file'},
    'push': {'--push-option', '--repo', '--receive-pack', '--exec', '--recurse-submodules'},
    'merge': {'--message', '--file', '--strategy', '--strategy-option', '--into-name', '--cleanup'},
    'pull': {'--strategy', '--strategy-option', '--cleanup', '--upload-pack', '--depth', '--deepen',
             '--shallow-since', '--shallow-exclude', '--negotiation-tip', '--server-option'},
}
_SHORT_WITH_VALUE = {'commit': 'mFCct', 'push': 'o', 'merge': 'mFsX', 'pull': 'sXo'}


def git_hooks_off(configs, sub, args):
    """The fixed reason when this git call switches the repository's hooks off, else None (AEDA T-289).

    commit: --no-verify or `-n` (alone or in a cluster: `-nm x`, `-an`; a cluster stops at the first
    letter taking a value, so `-mn` is the message "n"; `-S`/`-u` take an attached optional value).
    push/merge/pull: --no-verify only (their `-n` is --dry-run / --no-stat). Anywhere: `-c` or
    `--config-env` on core.hooksPath. config: a write of core.hooksPath (a value, --unset*, --add,
    --replace-all) or --remove-section/--rename-section core; reading it stays free.
    """
    if any(_hookspath(c) for c in configs):
        return 'c-core.hooksPath'
    if sub in _LONG_WITH_VALUE:
        long_val, short_val = _LONG_WITH_VALUE[sub], _SHORT_WITH_VALUE[sub]
        i = 0
        while i < len(args):
            t = args[i]
            if t == '--':
                break
            if t.startswith('--'):
                if _no_verify(t):
                    return sub + '-no-verify'
                if '=' not in t and t in long_val:
                    i += 1
            elif t.startswith('-') and len(t) > 1:
                for k, ch in enumerate(t[1:]):
                    if sub == 'commit' and ch == 'n':
                        return 'commit-n'
                    if ch in short_val:
                        if k == len(t) - 2:
                            i += 1      # the value is the next token
                        break
                    if sub == 'commit' and ch in 'Su':
                        break           # optional value, attached
            i += 1
        return None
    if sub == 'config':
        low = [a.lower() for a in args]
        # git accepts a unique abbreviation of a long option, so a write is matched by prefix: the
        # shortest unambiguous form of each (git 2.43) — `--unset-al` really unsets the key (review
        # of 30050de3f, MEDIUM). `--unset` itself has no shorter unique form (`--unse` is ambiguous).
        def _write(t):
            return t == '--unset' or t in ('-e',) or any(
                len(t) >= len(short) and full.startswith(t)
                for short, full in (('--unset-', '--unset-all'), ('--rep', '--replace-all'),
                                    ('--a', '--add'), ('--ed', '--edit'),
                                    ('--rem', '--remove-section'), ('--ren', '--rename-section')))
        for i, t in enumerate(low):
            if any(len(t) >= 5 and f.startswith(t) for f in ('--remove-section', '--rename-section')) \
                    and i + 1 < len(low) and low[i + 1] == 'core':
                return 'config-core-section'
        for k, a in enumerate(args):
            if not a.startswith('-') and _hookspath(a):
                writes = any(_write(t) for t in low)
                # A read may take a value pattern (`--get core.hooksPath /x`): not a write (review of
                # d14b6bcea, NIT). The whole list is searched for a write, not the tokens before the
                # key: `--get core.hooksPath --unset` mixes one in after it (review of ccbad9e01, LOW).
                reads = {'--get', '--get-all', '--get-regexp', '--get-urlmatch', 'get'}
                if reads & set(low[:k]) and not writes:
                    return None
                if writes or (k > 0 and low[0] in ('set', 'unset')) or k + 1 < len(args):
                    return 'config-core.hooksPath'
                return None
    return None


def find_commands(cmd):
    """Every command a `find` line runs: each -exec/-execdir/-ok/-okdir up to its `+`, its `;`
    (already split off as an operator, so a later `-exec` starts the NEXT segment — handled by
    the caller, a segment that starts with -exec is one of these) or the next action.
    `find . -exec true {} + -exec php artisan db:wipe \\;` used to show only `true` (review of
    6149d3a, HIGH)."""
    cmds, k = [], 0
    while k < len(cmd):
        if cmd[k] in FIND_EXEC:
            j = k + 1
            # find ne termine sur `+` que juste après `{}` : `-exec env -u + php artisan …` lance
            # bien `php` (revue de 99cc1b8, HIGH)
            while j < len(cmd) and not (cmd[j] == '+' and cmd[j - 1] == '{}') and cmd[j] not in FIND_EXEC:
                j += 1
            if j > k + 1:
                cmds.append(cmd[k + 1:j])
            k = j
        else:
            k += 1
    return cmds


def handle(seg, cwd, depth, out, inherited_bypass):
    """Emit one simple command; return the directory the NEXT command runs in."""
    bypass, cmd = unwrap(seg)
    bypass = bypass or inherited_bypass
    if not cmd:
        return cwd
    if os.path.basename(cmd[0]) == 'find' or cmd[0] in FIND_EXEC:
        for sub in find_commands(cmd):
            handle(sub, cwd, depth, out, bypass)
        return cwd
    name = os.path.basename(cmd[0])
    if name == 'cd':
        target = cmd[1] if len(cmd) > 1 else os.path.expanduser('~')
        # `cd -`, `cd $VAR`, `cd $(…)`: not knowable here — UNKNOWN, which the guard treats as this
        # tree (the safe side).
        if target == '-' or '$' in target or '`' in target or cwd == UNKNOWN_DIR:
            return UNKNOWN_DIR
        return os.path.normpath(os.path.join(cwd, os.path.expanduser(target)))
    if name in SHELLS:
        for j, t in enumerate(cmd[1:], 1):
            # `-c`, `-ec`, `-Ec`, `-xc`… ; la chaîne peut suivre un `--`
            if re.match(r'^-[A-Za-z]*c[A-Za-z]*$', t) and j + 1 < len(cmd):
                k = j + 2 if cmd[j + 1] == '--' and j + 2 < len(cmd) else j + 1
                emit(cmd[k], cwd, depth + 1, out, bypass)
                break
        # Filet : `bash <<< '…'`, `sh -s <<< '…'` et toute autre forme (revue de 34c7a96)
        artisan_anywhere(cmd, cwd, depth, out, bypass)
        return cwd
    if name == 'git':
        gdir, configs, sub, args = git_argv(cmd, cwd)
        out.append((bypass, gdir, ' '.join(['git'] + ([sub] if sub else []) + args)))
        reason = git_hooks_off(configs, sub, args)
        if reason:
            # A marker the guard refuses with NO bypass, in any directory (AEDA T-289). The real bypass is
            # passed on so the hook journals the attempt; the reason is one of a fixed set, never built
            # from a token (a token may hold a newline, which would split this TSV record).
            out.append((bypass, gdir, '#git-hooks-off ' + reason))
        return cwd
    if re.match(r'^php[0-9.]*$', name):
        # php's own options before the script: -d k=v, -dk=v, -n, -c file, -f script
        #
        # `-f` is NOT skipped with its value. Its value IS the script, which is the `artisan` token
        # every artisan rule in pre-bash-guard.sh anchors on. Consuming it emitted
        # `php migrate:fresh` for `php -f artisan migrate:fresh`, matching no rule at all, so the
        # project's highest-severity guards -- migrate:fresh, db:wipe, db:purge-all-organizations --
        # were silently disarmed by four characters. The crude fallback in the hook never fired
        # because the parse SUCCEEDED. Reported by laravel-security-reviewer on 00a5dbf2.
        j = 1
        while j < len(cmd) and cmd[j].startswith('-'):
            if cmd[j] == '-f':
                j += 1          # separated form: step past `-f`, the next token is the script
                # PHP eats a bare `--` after the script, so `php -f artisan -- migrate:fresh` runs
                # `artisan migrate:fresh`. Emitting the `--` leaves the command token no longer
                # adjacent to `artisan`, and every artisan rule anchors on that adjacency: the
                # whole guard was traversed by two characters. Drop it the way PHP does.
                if j + 1 < len(cmd) and cmd[j + 1] == '--':
                    del cmd[j + 1]
                break
            if cmd[j].startswith('-f'):
                # Attached form `-fartisan`: getopt accepts it, so the script is glued to the
                # option. Rewrite the token in place and stop, otherwise the whole thing is
                # skipped as an option and `artisan` disappears exactly as in the separated case.
                cmd[j] = cmd[j][2:]
                break
            j += 2 if cmd[j] in ('-d', '-c', '-z') else 1
        out.append((bypass, cwd, ' '.join(['php'] + cmd[j:])))
        # Filet : options de php à valeur non reconnues (`--define x=1`, `-B x`) (revue de 34c7a96)
        artisan_anywhere(cmd, cwd, depth, out, bypass)
        return cwd
    out.append((bypass, cwd, ' '.join([name] + cmd[1:]) if name == 'artisan' else ' '.join(cmd)))
    if name != 'artisan':
        artisan_anywhere(cmd, cwd, depth, out, bypass)
    return cwd


def artisan_anywhere(cmd, cwd, depth, out, bypass):
    """Filet sous l'analyse des enveloppes : une enveloppe inconnue, des options groupées
    (`sudo -Eu forge`), une valeur optionnelle (`watch -d`), `env -`, `su u -c '…'`, `flock f -c '…'`
    laissaient chacune passer `php artisan db:wipe` (revues de ffc43d8 et 61ea585). Toute
    occurrence d'`artisan` dans les jetons d'une commande qui n'est ni php ni git est donc relue
    comme un appel artisan, et toute chaîne qui contient `artisan` est relue comme une commande.
    Prix : `echo php artisan migrate:fresh` est refusé aussi."""
    for k, t in enumerate(cmd[1:], 1):
        if re.match(r'^([^\s]*/)?artisan$', t):
            out.append((bypass, cwd, ' '.join(['php'] + cmd[k:])))
        elif 'artisan' in t and re.search(r'\s', t):
            emit(t, cwd, depth + 1, out, bypass)


def main():
    text = sys.stdin.read()
    cwd = sys.argv[1] if len(sys.argv) > 1 else os.getcwd()
    out = []
    emit(text, cwd, 0, out)
    for bypass, d, cmd in out:
        # A TAB or a newline in the bypass reason or a directory would shift the fields, and the
        # guard would no longer see the `#git-hooks-off` marker in the command field (review of
        # d14b6bcea, LOW).
        bypass, d = (re.sub(r'[\t\n]', ' ', x) if x else x for x in (bypass, d))
        # A newline in the command (a multi-line `-m` message) would start a forged record: the rules
        # read the command as words, so it becomes a space (review of ccbad9e01, LOW).
        cmd = cmd.replace('\n', ' ')
        print(f"{bypass or '-'}\t{d or '-'}\t{cmd}")


if __name__ == '__main__':
    main()

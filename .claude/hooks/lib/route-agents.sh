#!/usr/bin/env bash
# Which review agents a change calls for — ONE table, shared by the post-commit hook
# (.claude/hooks/post-commit-review.sh), scripts/review-registry.sh reroute, scripts/plan-review-route.sh
# (a plan's "Fichiers prévus", routed before any code exists) and the /audit shards.
#
# Usage (sourced):  route_agents "<newline-separated paths>" "<unified diff text, may be empty>"
# Result: ROUTED_AGENTS (sorted, newline-separated). A FLOOR, not a ceiling: paths and diff text
# cannot see intent, and a session must add the agent a change actually calls for.
#
# The diff is a PARAMETER, not a `git diff` call, so a plan (no diff yet), a commit range and a
# test fixture all go through the same code. Covered by scripts/test-hooks.sh.

_route_add() { local a; for a in "$@"; do _ROUTE["$a"]=1; done; return 0; }

# Herestring grep: never `| grep -q` (SIGPIPE under pipefail reports a match as a failure).
_has() { grep -qE "$2" <<<"$1" && return 0; return 1; }

# Added lines of the diff match the ERE?
diff_has() {
    local added
    added=$(grep -E '^\+[^+]' <<<"$1" || true)
    _has "$added" "$2" && return 0
    return 1
}

# True when every changed line of a code file in the diff is a comment or blank.
# Conservative: any line it cannot classify makes the file "code".
_comments_only_diff() {
    local body
    body=$(grep -E '^[+-]' <<<"$1" | grep -vE '^(\+\+\+|---) ' || true)
    [[ -z "$body" ]] && return 1
    # `#[Attribute]` is PHP 8 code, not a comment: `#` counts only when not followed by `[`.
    if grep -vqE '^[+-][ \t]*($|//|#($|[^[])|\*|/\*|\*/|\{\{--|--\}\}|<!--|-->)' <<<"$body"; then return 1; fi
    return 0
}

route_agents() {
    local files="$1" diff="${2:-}" php blade phpdiff code nondoc
    declare -gA _ROUTE=()
    ROUTED_AGENTS=""

    php=$(grep -E '\.php$' <<<"$files" || true)
    blade=$(grep -E '\.blade\.php$' <<<"$files" || true)
    # Diff-content rules (queries, thresholds, secrets) are about APPLICATION code: read them on the
    # PHP files' hunks only, never on the tooling that names the very patterns.
    phpdiff=$(awk '/^diff --git /{keep = ($NF ~ /\.php$/)} keep' <<<"$diff" || true)

    # Comments-only change of code files (and nothing else but docs): the documentation lane only.
    code=$(grep -E '\.(php|js|sh|mjs|py)$' <<<"$files" || true)
    nondoc=$(grep -vE '\.md$|^$' <<<"$files" || true)
    if [[ -n "$diff" && -n "$code" && "$code" == "$nondoc" ]] && _comments_only_diff "$diff"; then
        _route_add documentation-maintainer
        ROUTED_AGENTS="documentation-maintainer"
        return 0
    fi

    # Any PHP: security + documentation (the floor of every code change).
    [[ -n "$php" ]] && _route_add laravel-security-reviewer documentation-maintainer

    # Conventions: controllers, models, services, middleware, requests, providers, tests.
    _has "$php" '^app/(Http/Controllers|Models|Services|Http/Middleware|Http/Requests|Providers|Rules|Observers)/' \
        && _route_add laravel-best-practices
    _has "$files" '^tests/|^phpunit\.xml$' && _route_add laravel-best-practices

    # Auth, access, the public test flow and its iframe embed.
    _has "$php" '^app/Http/(Middleware|Controllers/(Auth|Admin/(LoginController|OAuthController|AdminUserController)))/|^app/Http/Controllers/Admin/(LoginController|OAuthController|AdminUserController)\.php$|^app/Http/Controllers/(TestController|HomeController)\.php$|^app/Models/(AdminUser|TrustedDevice|EmailVerification|VerificationRateLimit)\.php$' \
        && _route_add laravel-security-reviewer
    _has "$files" '^routes/|^config/(auth|session|cors|services|sanctum)\.php$' && _route_add laravel-security-reviewer

    # Mailbox providers: IMAP, Gmail API, Microsoft Graph, OAuth refresh, backoff, folders.
    _has "$php" '^app/Services/(EmailServices/|EmailServiceFactory|OAuthTokenService|ImapIdleService|ImapRealtimeService|FolderRoleDetector|GmailApiStub|EmailProcessingOrchestrator|OptimizedEmailCheckService|MxDetectionService)|^app/Console/Commands/(CheckEmailConnections|ProcessEmails|ProcessOptimizedEmailChecks|RefreshOAuthTokens|RepairMicrosoftAccounts|WatchEmails|DiagnoseEmailProcessing|ProcessEmailAddresses)|^app/Models/(EmailAccount|EmailProvider|EmailFolderMapping|EmailAccountFailure)\.php$|^app/Http/Controllers/Admin/(EmailAccountController|EmailProviderController|ImapProviderController|ProviderController|OAuthController)\.php$|^config/(imap|services)\.php$' \
        && _route_add mailbox-integration-reviewer
    diff_has "$phpdiff" '(Webklex|Client::|->getFolders\(|->messages\(\)|Google\\|Microsoft\\Graph|refresh_token|access_token|token_expires)' \
        && _route_add mailbox-integration-reviewer

    # Deliverability rules: tests lifecycle, placement, antispam, filter rules, domain analysis, scores.
    _has "$php" '^app/Services/(TestService|TestResultProcessor|ComplianceScoreService|HeaderAnalyzer|EmailAuthenticationParser|SendingDomainAnalyzer|SpamAlertService|VerificationRateLimiter|PublicTestPreview|DomainAuthentication/)|^app/Models/(Test|TestResult|AntispamSystem|FilterRule|RateLimit|ReceivedEmail)\.php$|^app/Jobs/|^app/Console/Commands/(FixTestStatus|SendSpamAlert|CleanOldTests)|^app/Observers/' \
        && _route_add business-rules-scope-reviewer
    diff_has "$phpdiff" '(const [A-Z_]*(THRESHOLD|LIMIT|MAX|MIN|TIMEOUT|DAYS|HOURS|MINUTES|RETRY|SCORE|WEIGHT)|Business Rule:)' \
        && _route_add business-rules-scope-reviewer
    _has "$files" '^todo\.md$' && _route_add business-rules-scope-reviewer

    # Personal data: testers and recipients, received contents, consent, HubSpot, retention.
    _has "$php" '^app/Services/(HubSpotLeadService|TestService|LoggerService)|^app/Models/(Test|ReceivedEmail|EmailVerification|TrustedDevice|AdminUser|UserPreference)\.php$|^app/Console/Commands/(CleanOld|ArchiveTestMetrics)|^app/Http/Controllers/Admin/(NewsletterSubscriberController|LogsController|TestAdminController)\.php$|^app/Mail/' \
        && _route_add gdpr-compliance-reviewer
    diff_has "$phpdiff" '(marketing_consent|hubspot|HubSpot|->email\b|recipient|Log::(info|debug|warning|error)\(.*email)' \
        && _route_add gdpr-compliance-reviewer

    # Performance: jobs, commands, dashboards, and any query construct in the diff.
    _has "$php" '^app/(Jobs|Console/Commands)/|^app/Http/Controllers/Admin/(DashboardController|QueueStatusController|LogsController|TestAdminController)\.php$|^app/Services/(EmailProcessingOrchestrator|OptimizedEmailCheckService|TestResultProcessor)' \
        && _route_add laravel-performance-reviewer
    diff_has "$phpdiff" '(->with\(|->load\(|whereHas\(|selectRaw|DB::raw|DB::select|->chunk|->cursor\(|->each\(|orderByRaw|->get\(\)->(count|filter|map)|::all\(\))' \
        && _route_add laravel-performance-reviewer

    # Views, layouts, the standalone embed, translations, email templates.
    [[ -n "$blade" ]] && _route_add ui-consistency-reviewer
    _has "$files" '^lang/|^resources/(css|js)/|^tailwind\.config\.js$' && _route_add ui-consistency-reviewer
    _has "$php" '^app/Http/Middleware/StandaloneEmbed\.php$' && _route_add ui-consistency-reviewer

    # Migrations and the schema dump: conventions, personal data, and the docs that describe the schema.
    _has "$files" '^database/(migrations|schema)/' && _route_add laravel-best-practices gdpr-compliance-reviewer laravel-performance-reviewer
    _has "$files" '^database/seeders/' && _route_add laravel-best-practices

    # Documentation.
    _has "$files" '^(docs/.*|README|CHANGELOG)\.md$|^docs/' && _route_add documentation-maintainer
    # The documents that are EXECUTED (CLAUDE.md orders reading them) and what they describe.
    _has "$files" '^\.claude/.*\.md$|^CLAUDE\.md$' && _route_add claude-docs-auditor
    _has "$files" '^config/|^routes/|^composer\.json$|^package\.json$|^phpunit\.xml$' && _route_add claude-docs-auditor

    # The tooling itself: hooks and scripts run with the session's rights on the live tree.
    _has "$files" '^\.claude/hooks/|^\.githooks/|^scripts/|^\.claude/settings\.json$|^\.claude/guards\.conf$|^\.github/' \
        && _route_add laravel-security-reviewer claude-docs-auditor
    # Dependencies: a version bump routed to nobody would pass with no reader at all.
    _has "$files" '^(composer|package)(-lock)?\.(json|lock)$' && _route_add laravel-security-reviewer

    if [[ ${#_ROUTE[@]} -eq 0 && -n "$php" ]]; then _route_add laravel-security-reviewer documentation-maintainer; fi

    if [[ ${#_ROUTE[@]} -gt 0 ]]; then
        ROUTED_AGENTS=$(printf '%s\n' "${!_ROUTE[@]}" | sort)
    fi
    return 0
}

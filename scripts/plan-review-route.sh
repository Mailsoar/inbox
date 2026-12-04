#!/usr/bin/env bash
# Which agents review a PLAN, before any code exists: the paths listed under its
# "## Fichiers prévus" section go through the same routing table as a commit
# (.claude/hooks/lib/route-agents.sh, with no diff), plus the two process agents every plan gets.
#
#   scripts/plan-review-route.sh plans/AEDA T-042-slug.md
# Prints one agent per line; exit 1 (with a message) when the plan has no usable section.
set -uo pipefail
ROOT=$(git rev-parse --show-toplevel)
plan="${1:?usage: plan-review-route.sh <plan.md>}"
[[ -f "$plan" ]] || { echo "plan-review-route: no such file: $plan" >&2; exit 1; }
source "$ROOT/.claude/hooks/lib/common.sh"
source "$ROOT/.claude/hooks/lib/route-agents.sh"
source "$ROOT/.claude/hooks/plan-lib.sh"

grep -qE '^## Fichiers pr(é|e)vus' "$plan" || { echo "plan-review-route: section '## Fichiers prévus' not found in $plan" >&2; exit 1; }
files=$(plan_files "$(cat "$plan")")
[[ -z "$files" ]] && { echo "plan-review-route: no paths under '## Fichiers prévus' in $plan" >&2; exit 1; }

route_agents "$files" ""
{ printf '%s\n' feature-challenger architecture-steward; [[ -n "$ROUTED_AGENTS" ]] && printf '%s\n' "$ROUTED_AGENTS"; } | sort -u

#!/usr/bin/env node
// Keeps the Review Contract identical in every review agent.
//
// Source: .claude/review-contract.md. Each agent in .claude/agents/*.md carries it between
//   <!-- review-contract:begin -->  and  <!-- review-contract:end -->
// Anything outside the markers (an agent's own tail, e.g. the FAQ exception) is the agent's own.
// An agent that is not a reviewer opts out with the line  <!-- review-contract:exempt -->.
//
//   node scripts/sync-review-contract.mjs --check   exit 1 if any agent lacks the block or differs
//   node scripts/sync-review-contract.mjs           rewrite the blocks; ALSO exit 1 if an agent
//                                                   lacks the markers (it is never silently skipped)
// Called by .githooks/pre-push. The copy-by-hand this replaces had not drifted yet across 12
// agents; it is the thirteenth copy that drifts.
import { readFileSync, writeFileSync, readdirSync, renameSync, unlinkSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const BEGIN = '<!-- review-contract:begin -->';
const END = '<!-- review-contract:end -->';
const EXEMPT = '<!-- review-contract:exempt -->';
const check = process.argv[2] === '--check';
if (process.argv[2] && !check) {
    console.error('usage: node scripts/sync-review-contract.mjs [--check]');
    process.exit(1);
}

let contract;
try {
    contract = readFileSync(join(root, '.claude/review-contract.md'), 'utf8').replace(/\s+$/, '');
} catch (e) {
    console.error(`sync-review-contract: cannot read .claude/review-contract.md: ${e.message}`);
    process.exit(1);
}
// The contract must not contain the markers themselves: an END inside it truncated every agent a
// little more on each write, and an EXEMPT copied into every agent disabled the check for good.
for (const m of [BEGIN, END, EXEMPT]) {
    if (contract.includes(m)) {
        console.error(`sync-review-contract: .claude/review-contract.md contains the marker ${m} — refusing`);
        process.exit(1);
    }
}
const block = `${BEGIN}\n${contract}\n${END}`;

const dir = join(root, '.claude/agents');
const problems = [];
let written = 0;
for (const f of readdirSync(dir).filter((n) => n.endsWith('.md')).sort()) {
    const path = join(dir, f);
    const text = readFileSync(path, 'utf8');
    // Exempt only when declared near the top, outside any contract block (prose elsewhere that
    // mentions the marker does not exempt the agent).
    if (text.split('\n').slice(0, 15).some((l) => l.trim() === EXEMPT)) continue;
    const b = text.indexOf(BEGIN);
    const e = text.indexOf(END);
    if (b === -1 || e === -1 || e < b || text.indexOf(BEGIN, b + 1) !== -1) {
        problems.push(`${f}: missing or duplicated review-contract markers (or add ${EXEMPT})`);
        continue;
    }
    const current = text.slice(b, e + END.length);
    if (current === block) continue;
    if (check) {
        problems.push(`${f}: review contract differs from .claude/review-contract.md`);
        continue;
    }
    const out = text.slice(0, b) + block + text.slice(e + END.length);
    // Atomic, and not over an edit another session made since we read the file.
    const tmp = `${path}.tmp-${process.pid}`;
    writeFileSync(tmp, out);
    if (readFileSync(path, 'utf8') !== text) {
        unlinkSync(tmp);
        problems.push(`${f}: changed while syncing — run again`);
        continue;
    }
    renameSync(tmp, path);
    if (readFileSync(path, 'utf8') !== out) {
        problems.push(`${f}: write did not persist`);
        continue;
    }
    written++;
}

if (problems.length) {
    console.error(`sync-review-contract: ${problems.length} problem(s)\n` + problems.map((p) => `  - ${p}`).join('\n'));
    process.exit(1);
}
console.log(check ? 'sync-review-contract: all agents in sync' : `sync-review-contract: ${written} agent(s) rewritten`);

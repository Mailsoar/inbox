#!/usr/bin/env node
// Backlog ID keeper for todo.md (rules at the top of that file).
//
//   node scripts/todo-ids.mjs --check    exit 1 on any problem, listing them
//   node scripts/todo-ids.mjs --assign   give the next ID to every `## ` item heading without one,
//                                        raise `> Prochain ID`; idempotent (a second run changes nothing)
//
// Checks: unique IDs; `> Prochain ID` above the largest used; every `→ plans/…` link exists; every
// plans/*.md (except _TEMPLATE.md) whose frontmatter `todo:` names an ID absent from todo.md is an
// orphan; every item heading carries an ID and the [BLOQUANT|NORMAL][couche] tags; and every
// item carries a proof (rule 3 of todo.md, AEDA T-638) — see proofProblems() for what counts as one.
// What it does NOT check: what a proof MEANS. A proof that counts a symbol the fix itself introduces
// or keeps (AEDA T-126) passes here and still reads « open » forever; that is the review's job, and
// running the proofs is AEDA T-301's runner. An « ok » from this script says nothing about either.
// Not wired into any hook yet (AEDA T-291, plans/AEDA T-075): until it is, a refusal only shows when run.
// Fails loudly: exit 1 + message whenever it cannot read or did not write.
import { readFileSync, writeFileSync, existsSync, readdirSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const todoPath = join(root, 'todo.md');
const plansDir = join(root, 'plans');
const mode = process.argv[2];
if (!['--check', '--assign'].includes(mode)) {
    console.error('usage: node scripts/todo-ids.mjs --check|--assign');
    process.exit(1);
}

let text;
try {
    text = readFileSync(todoPath, 'utf8');
} catch (e) {
    console.error(`todo-ids: cannot read ${todoPath}: ${e.message}`);
    process.exit(1);
}

// Headings that are NOT backlog items.
const NON_ITEMS = new Set(['Comment ce fichier reste honnête']);
const ID_HEADING = /^## (T-(\d{3,}))( |$)/;
const HEADER = /^> Prochain ID : T-(\d{3,})[ \t]*$/m;
const TAGS = /^## T-\d{3,} \[(BLOQUANT|NORMAL)\]\[[^\]]+\] \S/;

const eol = text.includes('\r\n') ? '\r\n' : '\n';
const lines = text.split(/\r?\n/);
const problems = [];
const seen = new Map();
let max = 0;
const untagged = [];

// Each item's body (the lines up to the next `## ` heading), with whether each line is a fence
// delimiter or inside a fenced block — the proof check reads it, AEDA T-301's runner will too.
const items = [];
let current = null;
let inFence = false;
lines.forEach((line, i) => {
    // `## ` inside a fenced code block (a shell comment, a markdown sample) is not an item.
    const fence = /^\s*(```|~~~)/.test(line);
    if (fence) inFence = !inFence;
    if (inFence || fence || !line.startsWith('## ')) {
        if (current) current.body.push({ text: line, fence, fenced: inFence || fence });
        return;
    }
    current = null;
    const m = line.match(ID_HEADING);
    if (!m && line.startsWith('## T-')) {
        // A malformed ID is refused, never renumbered: that would silently change a stable ID.
        problems.push(`line ${i + 1}: malformed ID heading (expected "## T-NNN [TAG][couche] titre")`);
        return;
    }
    if (!m) {
        if (!NON_ITEMS.has(line.slice(3).trim())) untagged.push(i);
        return;
    }
    const n = Number(m[2]);
    max = Math.max(max, n);
    if (seen.has(m[1])) problems.push(`duplicate ${m[1]} (lines ${seen.get(m[1]) + 1} and ${i + 1})`);
    else seen.set(m[1], i);
    current = { id: m[1], body: [] };
    items.push(current);
    if (!TAGS.test(line)) problems.push(`line ${i + 1}: ${m[1]} lacks [BLOQUANT|NORMAL][couche] tags`);
});

const header = text.match(HEADER);
let next = header ? Number(header[1]) : null;

if (mode === '--assign') {
    if (next === null) {
        console.error('todo-ids: no `> Prochain ID : T-NNN` header — add it under the title');
        process.exit(1);
    }
    next = Math.max(next, max + 1);
    for (const i of untagged) {
        const id = `T-${String(next).padStart(3, '0')}`;
        lines[i] = `## ${id} [NORMAL][?] ${lines[i].slice(3).replace(/^\d+\.\s*/, '')}`;
        console.log(`assigned ${id} → line ${i + 1} (set its tags)`);
        max = next;
        next += 1;
    }
    if (problems.length) {
        console.error('todo-ids: fix these before --assign:\n' + problems.map((p) => `  - ${p}`).join('\n'));
        process.exit(1);
    }
    let out = lines.join(eol).replace(HEADER, `> Prochain ID : T-${String(next).padStart(3, '0')}`);
    if (out !== text) {
        writeFileSync(todoPath, out);
        if (readFileSync(todoPath, 'utf8') !== out) {
            console.error('todo-ids: write did not persist');
            process.exit(1);
        }
    }
    text = out;
    untagged.length = 0;
}

if (next === null) problems.push('missing `> Prochain ID : T-NNN` header');
else if (next <= max) problems.push(`\`Prochain ID\` T-${String(next).padStart(3, '0')} is not above the largest ID T-${String(max).padStart(3, '0')}`);
for (const i of untagged) problems.push(`line ${i + 1}: item heading without T-NNN (run --assign)`);

// Proofs (rule 3 of todo.md). The start of a proof is a line, outside any fenced block, that opens
// (after an optional `- ` and bold marks) with one of the labels the backlog actually uses — measured
// on 2026-10-10: « Verifier » / « Vérifier » and their suffixed forms (« Vérifier qu'il est encore
// ouvert », « Verifier — … »), « Vérification », « Preuve » (« Preuve qu il est encore ouvert »,
// « Preuve que c est ouvert », « Preuve d ouverture », « Preuve : »). Its span runs to the next blank
// line outside a fence (one blank right after the label line is skipped, so a label followed by a
// fenced block keeps its block), and — when the label is itself a bullet — to the next bullet of the
// same level or shallower (AEDA T-869): until 2026-10-12 a « Verifier » bullet without any command passed
// on the inline code of the « Cree le …, `agent` » bullet right below it, so the check could not fail
// on it. A paragraph label (« **Preuve** : ») keeps the list below it as its body, and a sub-bullet
// indented deeper than the label stays in the span. The span must hold a command: an inline `code`, a fenced block,
// an explicit « manuel : » (a measure or decision recorded by hand), or « voir T-NNN » naming ANOTHER
// item still in todo.md (same fix, same closure). A « voir » naming the item itself is reported as a
// self-reference, not as a missing item (AEDA T-868): the item IS in todo.md, and both causes are reported
// when they coexist. The legend (« 1 = ouvert ») is NOT checked: some
// 190 items word it otherwise, and normalising them belongs to AEDA T-301.
const PROOF_START = /^\s*(?:- )?\**\s*(?:V[ée]rifier|V[ée]rification|Preuve)(?![\p{L}])/u;
function proofProblems(item, liveIds) {
    const body = item.body;
    let found = false;
    let deadRef = null;
    let selfRef = false;
    for (let k = 0; k < body.length; k++) {
        if (body[k].fenced || !PROOF_START.test(body[k].text)) continue;
        found = true;
        const span = [body[k]];
        // AEDA T-869: a bullet label ends at the next bullet of its own level or shallower.
        const labelIsBullet = /^\s*- /.test(body[k].text);
        const labelIndent = body[k].text.search(/\S/);
        let open = false;
        let skipped = false;
        for (let j = k + 1; j < body.length; j++) {
            const line = body[j];
            if (line.fence) open = !open;
            if (!open && !line.fence && line.text.trim() === '') {
                if (span.length === 1 && !skipped) {
                    skipped = true;
                    continue;
                }
                break;
            }
            if (!open && !line.fence && labelIsBullet && /^\s*- /.test(line.text) && line.text.search(/\S/) <= labelIndent) break;
            span.push(line);
        }
        for (const line of span) {
            if (line.fence || /`[^`]+`/.test(line.text) || /\bmanuel :/i.test(line.text)) return [];
            for (const ref of line.text.matchAll(/\bvoir (T-\d{3,})\b/g)) {
                if (ref[1] === item.id) {
                    selfRef = true;
                    continue;
                }
                if (liveIds.has(ref[1])) return [];
                deadRef = deadRef ?? ref[1];
            }
        }
    }
    if (!found) return [`${item.id}: no proof command (rule 3: a « Verifier » bullet or a « Preuve » line, outside a code block)`];
    const refProblems = [];
    if (deadRef) refProblems.push(`${item.id}: proof refers to ${deadRef}, which is not in todo.md (close this item with it, or write its own command)`);
    if (selfRef) refProblems.push(`${item.id}: proof refers to itself (voir ${item.id}) — a proof cannot delegate to its own item; write its own command or name the item carrying the same fix`);
    if (refProblems.length) return refProblems;
    return [`${item.id}: proof without a command (an inline \`command\`, a fenced block, « manuel : » or « voir T-NNN »)`];
}
for (const item of items) problems.push(...proofProblems(item, seen));

// → plans/… links
// A link is a line of its own (`→ plans/AEDA T-042-slug.md`), so prose that mentions the format is not one.
for (const m of text.matchAll(/^[ \t]*(?:- )?→ (plans\/[^\s)`]+\.md)[ \t]*$/gm)) {
    if (!existsSync(join(root, m[1]))) problems.push(`dead link → ${m[1]}`);
}
// orphan plans
if (existsSync(plansDir)) {
    for (const f of readdirSync(plansDir)) {
        if (!f.endsWith('.md') || f === '_TEMPLATE.md') continue;
        const body = readFileSync(join(plansDir, f), 'utf8');
        const t = body.match(/^todo:[ \t]*(T-\d{3,})[ \t]*$/m);
        if (!t) problems.push(`plans/${f}: no \`todo: T-NNN\` in frontmatter`);
        else if (!seen.has(t[1])) problems.push(`plans/${f}: orphan — ${t[1]} is not in todo.md`);
    }
}

if (problems.length) {
    console.error(`todo-ids: ${problems.length} problem(s)\n` + problems.map((p) => `  - ${p}`).join('\n'));
    process.exit(1);
}
console.log(`todo-ids: ok — ${seen.size} item(s), next ${`T-${String(next).padStart(3, '0')}`}`);

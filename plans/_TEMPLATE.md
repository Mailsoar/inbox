---
todo: T-NNN
status: draft
approved_at:
---

# T-NNN — <titre>

<!-- Copié en plans/T-NNN-slug.md, le plan est versionné et vit avec son item de todo.md (lien
     « → plans/T-NNN-slug.md » sur une ligne à lui). Le commit qui termine la tâche supprime le
     plan ET l'item. Sections obligatoires : toutes celles ci-dessous (le hook plan-exit-check
     refuse un brouillon où l'une manque ou est vide). -->

## Contexte

Pourquoi ce changement, ce qui l'a déclenché, le résultat attendu. Sources de vérité citées
(docs/, todo.md, code file:line) ; aucune règle métier devinée.

## Challenge

Verdict de feature-challenger (GO / RESHAPE / DROP) et réponses de l'utilisateur à ses questions.

## Fichiers prévus

- `chemin/du/fichier.php` — ce qui change

## Verdict architecture-steward

REFACTOR-FIRST | FEATURE-ON-CANONICAL-PATH | FEATURE-OK — et la première raison.

## Représentation (tests d'abord)

Les tests écrits AVANT le code, qui échouent sur le code actuel (rouge prouvé), puis passent.

## Définition de fini

Ce qui doit être vrai pour supprimer l'item T-NNN : code, tests, docs (README, docs/, agents), revue.

## Vérification

Comment le vérifier en conditions réelles (un vrai cycle complet, pas un test à blanc).

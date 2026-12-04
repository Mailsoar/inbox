---
description: Audit complet du code — toutes les lanes de revue sur tout le dépôt, par tranches, couverture vérifiée
---

# /audit — l'audit complet du code

À lancer quand le rappel de début de session le propose (30 jours après le dernier audit complet
enregistré) ou à la demande. **Ce fichier est la SEULE source de la méthode et du format
d'enregistrement** : `CLAUDE.md` et le hook `session-start-reminders.sh` y renvoient.

## Interdits (ils priment sur tout le reste)

- **Ne jamais pousser.** Le push est la décision de l'utilisateur.
- N'écrire que `todo.md` et l'enregistrement `.claude/state/audit-AAAA-MM` (étape 6).
- Commits `docs(todo)` seulement, indexés par CHEMIN EXPLICITE (checkout partagé), chacun revu comme
  tout commit (registre) avant le moindre push.
- Base : LECTURE seule (`SELECT` via `php artisan tinker --execute`). La connexion par défaut est la
  base VIVANTE `inbox` en superutilisateur `forge` : aucune commande artisan ni recette qui écrit,
  aucun appel à une boîte mail, à HubSpot ou à Slack.
- Chaque agent est en lecture seule (contrat de revue) ; le rappeler dans son prompt.

## Déroulé

1. **Tranches.** Lister le code suivi : `git ls-files`. Le découper par domaine (par exemple :
   authentification et admin ; test public et iframe ; services de boîtes mail ; traitement des
   résultats et règles de délivrabilité ; commandes et jobs ; vues et traductions ; migrations, schéma
   et config ; outillage `.claude/` `.githooks/` `scripts/`). Déclarer les exclusions (`vendor/`,
   lock files, `public/build`, fichiers générés) avant de commencer.
2. **Lanes par tranche.** `source .claude/hooks/lib/route-agents.sh; route_agents "<chemins>" ""`
   puis lire `$ROUTED_AGENTS`. C'est un **plancher** : sans diff, les règles sur le contenu ne se
   déclenchent pas — ajouter les lanes que la tranche appelle.
3. **Prompt de chaque agent** : « AUDIT — code existant, aucun diff ; lecture seule ; classe tes
   constats par risque ; dis ce que tu n'as PAS lu ; un bloc json final ».
4. **Revérifier chaque constat** contre le code ou la base (en lecture) AVANT qu'il entre dans
   `todo.md`. Un constat non revérifié y entre marqué « rapporté par <agent>, non revérifié ».
5. **Backlog.** Chaque constat retenu devient un item `T-NNN` (règles en tête de `todo.md`, preuve
   exécutable comprise) ; `node scripts/todo-ids.mjs --check` doit passer.
6. **Enregistrement.** Une ligne par audit complet dans `.claude/state/audit-AAAA-MM` (le mois
   courant), commençant par la date :
   ```
   2026-12-04 audit complet — 8 tranches, 11 lanes, 23 constats retenus (T-010..T-032), non lus : public/build
   ```
   Une tranche isolée s'écrit `shard: …` et ne compte pas comme audit complet. Le rappel de début de
   session lit uniquement la date en tête de ligne.
7. **Synthèse** à l'utilisateur, en français, du plus grave au moins grave.

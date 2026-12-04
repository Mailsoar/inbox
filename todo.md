# TODO — chantiers ouverts

> Prochain ID : T-067

Fichier unique des items ouverts qui survivent à une session. Règles reprises d'AEDA le 2026-12-04.

## Comment ce fichier reste honnête

0. **Chaque item a un ID stable `T-NNN`, jamais réutilisé**, dans son titre :
   `## T-042 [BLOQUANT|NORMAL][couche] titre`. `BLOQUANT` = faux aujourd'hui (donnée fausse, perte,
   faille ou panne possible) ; `NORMAL` = tout le reste (dette, doc, tests manquants). L'en-tête
   `Prochain ID` dépasse toujours le plus grand ID utilisé. Le code cite l'ID (`TODO(T-042)`), jamais
   un numéro de ligne. Un item planifié porte, sur une ligne à elle, le lien `→ plans/T-042-slug.md`.
   Contrôle : `node scripts/todo-ids.mjs --check` ; un titre sans ID reçoit le suivant avec `--assign`.
1. **Un item terminé est SUPPRIMÉ, pas coché**, dans le commit qui le termine (trailer
   `Todo: T-NNN`). Ce qui est fait vit dans git, pas ici.
2. **Aucune date relative.** Une date absolue, toujours, au format `AAAA-MM-JJ`.
3. **Chaque item porte une commande qui prouve qu'il est encore ouvert** (puce « Verifier » avec une
   commande entre backticks, ou `manuel :` pour une décision ou une mesure faite à la main). Si la
   commande ne dit plus ce que l'item affirme, il y a trois possibilités, à examiner dans cet ordre :
   la commande est fausse ; l'item est mal écrit ; le défaut est corrigé (alors seulement, supprimer).
   Une commande doit pouvoir lire « fermé » : demandez-vous ce qu'elle rendrait une fois le défaut
   corrigé — si c'est la même chose, elle ne prouve rien.
4. **La provenance est écrite** : « vérifié le X » et « rapporté par la revue Y, non revérifié » ne
   valent pas la même chose.

Rien n'est reporté « à plus tard » hors de ce fichier : ce qui est trouvé y entre comme item.

## T-049 [NORMAL][perf] Index unique de user_preferences.email sensible à la casse

Migration écrite (`2026_12_04_190000_make_user_preferences_email_unique_case_insensitive`) : index
unique `LOWER(email)` à la place de l'index sur `email` brut. Production vérifiée le 2026-12-04 en
lecture seule : 5 lignes, aucun doublon, aucune casse mixte ; dev : aucun doublon. Reste : la lancer
sur `inbox` (accord de l'utilisateur requis), puis en production au déploiement.

- Verifier : `php artisan migrate:status | grep 2026_12_04_190000` affiche « Ran »

## T-061 [NORMAL][ops] Application Microsoft (Azure) introuvable : OAuth Outlook impossible à reconfigurer

Constaté le 2026-12-04 : l'utilisateur n'a plus accès au compte Azure qui porte l'application OAuth
Microsoft (ou ne le retrouve pas). Sur inbox-dev, aucune application n'est configurée
(`MICROSOFT_CLIENT_ID` absent du `.env`) : la connexion OAuth d'une boîte Outlook y est impossible, et
on ne peut pas y ajouter l'URL `https://inbox-dev.myaeda.com/oauth/microsoft/callback`. Non vérifié en
production : les jetons déjà émis continuent de se rafraîchir sans URL de redirection, mais toute
nouvelle connexion, ou toute rotation du secret client, en dépend. À faire : retrouver le compte ou
créer une nouvelle inscription d'application (Entra ID, multi-tenant, IMAP.AccessAsUser.All +
offline_access) et renseigner `MICROSOFT_CLIENT_ID`, `MICROSOFT_CLIENT_SECRET`, `MICROSOFT_TENANT_ID`.
- Verifier : `grep -c '^MICROSOFT_CLIENT_ID=.' /home/forge/inbox-dev.myaeda.com/.env` (0 = ouvert)

## T-062 [NORMAL][rgpd] Trois décisions RGPD sur les consentements marketing, en attente

Reste des constats LOW/NIT des revues r2 à r7 (2026-12-04), le reste étant corrigé ou décidé (voir
plus bas). Ces trois points demandent une décision de l'utilisateur :
- Durée de conservation des consentements (`marketing_consents`), retirés compris : aucune purge.
  Piste : consentement actif gardé tant qu'il est actif ; retrait gardé N ans comme preuve et liste
  d'opposition.
- `gdpr:erase` supprime aussi un retrait de consentement : un test non vérifié coché ensuite
  recrée un consentement pour l'adresse. Piste : garder la ligne de retrait (liste d'opposition).
- Un premier consentement peut être enregistré pour l'adresse d'un autre (test non vérifié) :
  faut-il un double opt-in ?

Décidé le 2026-12-04, sans changement : logique de verrou et `ownsTest()` restent dans
`TestController` (code revu en profondeur par les revues r21 à r28, un déplacement n'apporte rien) ;
`BimiAnalyzer` reçoit `SafeFetcher` par injection, le `new` n'est qu'un repli ; l'apostrophe devant
une cellule CSV qui commence par - + = @ est voulue (injection de formule) ; `renderTrack()` appelle
`ownsTest()` à chaque affichage : lecture de session, sinon une ou deux requêtes indexées sur
l'appareil de confiance ou la vérification (coût accepté pour une page vue) ; épinglage DNS de `SafeFetcher` non testable
hors réseau, couvert par les cas d'IP interdites ; reprise des consentements (langue `fr`, date,
source) acceptée telle quelle ; compteurs par IP hors `gdpr:erase` (non rattachés à l'adresse,
purgés à 24 h) ; faux positifs du garde-fou sur `grep`, `gh --body`, `python3 -c` acceptés (sens
prudent) ; consentements anciens présents seulement dans HubSpot (désinscription HubSpot possible) ;
`verifiedAddress()` garde sa préférence prudente ; redirections 301 avec renommage de paramètre
gardées en closures ; classes `btn btn-primary` de la page de désinscription conformes au CSS
(`.btn` défini) ; index `LOWER(tests.visitor_email)` déjà créé par 2026_12_04_180000 ; l'ancien
`storage/logs/laravel.log` n'est plus lu par la page Logs et reste purgé par le logrotate de Forge
(`storage/logs/*.log`, voir `docs/CRON_SETUP.md`).

- Verifier : manuel : l'item se ferme quand les trois décisions sont prises et appliquées

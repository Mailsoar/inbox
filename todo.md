# TODO — chantiers ouverts

> Prochain ID : T-109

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


## T-068 [BLOQUANT][rgpd] Consentement non vérifié envoyé à HubSpot comme « Freely given consent »

Un premier consentement est enregistré sans vérifier à qui appartient l'adresse
(`MarketingConsent::record`), puis poussé à HubSpot avec `hs_legal_basis = Freely given consent`
(`HubSpotLeadService::properties`). Rapporté par feature-challenger et gdpr-compliance-reviewer le
2026-12-14, confirmé dans le code : euploading.com a ainsi fait passer 70 consentements scriptés du 2026-12-09 au
2026-12-11 (mesuré en production le 2026-12-14, lecture seule).
Comprend le nettoyage de ces consentements dans HubSpot et dans `marketing_consents` (décision de
l'utilisateur : retrait ou suppression). Écrire aussi la date de déploiement en production de 9db698a
dans `CHANGELOG.md` (ligne « Langue du test » de la section T-067), qui survit à cet item : avant elle,
chaque preuve de consentement porte `language = en` et le texte anglais, même quand la case était
affichée en français (rapporté par gdpr-compliance-reviewer le 2026-12-14 ; les deux textes disent la
même chose, le consentement reste valable).
- Verifier : manuel : un test Feature prouve qu'un consentement donné par une adresse non vérifiée n'est
  plus envoyé à HubSpot avec `hs_legal_basis`, le nettoyage des consentements euploading.com est fait, et
  `CHANGELOG.md` porte la date de déploiement de 9db698a (revue de 0180cb8)

## T-069 [BLOQUANT][securite] Clés reCAPTCHA absentes en production, sans aucun signal

Vérifié le 2026-12-10 dans la config en cache de production : ni clé de site ni secret, donc
`recaptchaRequired()` renvoie false et le formulaire public n'a aucun contrôle anti-robot, sans le
moindre journal (`TestController::recaptchaRequired`). À faire avant le déploiement de T-067 : poser
les clés (puis `config:cache` en production) et rendre leur absence visible en production (journal
d'erreur ou contrôle de santé). Clés absentes aussi sur inbox-dev (vérifié le 2026-12-14). Le code
de T-067 est pourtant en production depuis le 2026-12-14, 17:56 UTC (déployé par le push) : clé de
site absente de la config mise en cache par ce déploiement, relevé le même jour.
- Verifier : manuel : en production, `php artisan tinker --execute 'var_dump((bool) config("services.recaptcha.secret"));'` affiche false (= clés ouvertes) ; et une production sans aucune clé le signale (journal d'erreur ou contrôle de santé, à nommer ici une fois choisi)

## T-070 [NORMAL][alertes] Fils Slack groupés sur un domaine d'envoi partagé par un routeur

`openThreadFor` regroupe les alertes sur `sending_domain` pendant 7 jours (`SpamAlertService::openThreadFor`).
Mesuré en production le 2026-12-14 : 34 tests d'un seul client (bitgate.com) ont `pm.mtasv.net`
(Return-Path partagé de Postmark) pour domaine d'envoi. Que deux clients sans rapport de ce routeur
partagent un même fil est déduit du code, non mesuré.
- Verifier : manuel : un test Feature nommé ici prouve que deux clients d'un même domaine d'envoi partagé ont deux fils Slack distincts

## T-071 [NORMAL][ui] Refus de création de test en anglais en dur

Compté le 2026-12-14 après 9e22197 : 5 refus de création en anglais en dur dans `TestController` (les
refus de quota sont traduits depuis 9e22197), 1 message de succès et 4 messages
de l'annulation dans `TestController` ; 2 `withErrors` en français en dur sur le formulaire « mes
tests » (IP refusée, domaine refusé) ; les replis JS « Error » et « Network error » de `welcome.blade.php`.
Rapporté par ui-consistency-reviewer et business-rules-scope-reviewer. Les remplacer par des clés
`lang/fr` et `lang/en` ; aucun texte ne doit suggérer d'utiliser une autre adresse.
- Verifier : `grep -cE "'message' => '[A-Z]|withErrors\(\['[a-z_]+' => '" app/Http/Controllers/TestController.php; grep -cE "\|\| '(Error|Network error)'" resources/views/welcome.blade.php` (un total supérieur à 0 = ouvert)

## T-072 [NORMAL][crm] Événement de timeline HubSpot « Inbox test completed » : faisabilité

Demandé par les commerciaux le 2026-12-14. Aucun code de timeline ; le jeton actuel est celui d'une app
privée (`config/services.php`). Les modèles d'événements de timeline semblent réservés aux apps publiques
d'un compte développeur : non vérifié, à confirmer dans le portail et la documentation HubSpot.
- Verifier : manuel : décision écrite (faisable avec le jeton actuel, ou pas)

## T-073 [NORMAL][config] Défauts des quotas dans le code (50/100) différents des valeurs réelles (10/20)

`config/mailsoar.php` (défauts des variables d'environnement) et 2 replis dans `app/`
(`VerificationRateLimit::limitFor` ; celui de `TestController::myTestsAuthenticated` est parti avec
T-067, recompté le 2026-12-14)
restituent 50 tests par adresse et 100 par IP, alors que
le dev et la production tournent à 10 et 20 (`.env`, vérifié le 2026-12-10). Un serveur sans ces
variables a des quotas 5 fois plus lâches.
- Verifier : `grep -rnE "(rate_limit_per_(email|ip)'|RATE_LIMIT_PER_(EMAIL|IP)'), (50|100)" app config | wc -l` (plus de 0 = ouvert ; 4 le 2026-12-14, T-067 commit 2)

## T-074 [NORMAL][outillage] plan_files garde une virgule finale après un chemin

Une puce « - `a.php`, `b.php` » donne `a.php,` (`.claude/hooks/plan-lib.sh`, motif de début de puce) :
le verrou de plan signale ensuite ce fichier comme « hors plan ». Rapporté par claude-docs-auditor le
2026-12-14, reproduit.
- Verifier (affiche 1 = ouvert) :

```bash
printf '%s\n' '## Fichiers prévus' '' '- `a.php`, `b.php`' > /tmp/pf.md
bash -c 'source .claude/hooks/lib/common.sh; source .claude/hooks/plan-lib.sh; plan_files "$(cat /tmp/pf.md)"' | grep -c ','
```

## T-075 [NORMAL][doc] Commentaire du seuil d'alerte : « emails reçus » au lieu des boîtes joignables du test

Les commentaires de `config/mailsoar.php` (bloc `spam_alert`) parlent d'une part des emails reçus, alors
que le dénominateur est le nombre de boîtes du test moins les boîtes injoignables
(`ComplianceScoreService::placementCounts`, `unavailableCount`). Le commentaire de `SpamAlertService`
(« toutes les boîtes ») est imprécis lui aussi. Rapporté par business-rules-scope-reviewer le 2026-12-14,
confirmé dans le code.
- Verifier : `grep -c "emails reçus" config/mailsoar.php` (plus de 0 = ouvert)

## T-076 [BLOQUANT][securite] Adresses non vérifiées : quota de domaine contourné, une fiche HubSpot par adresse

Une adresse inventée sur un webmail (exempté), ou sur un domaine inventé pour chaque test (un domaine
sans MX est accepté par `MxDetectionService::analyzeEmail`, branche « Aucun enregistrement MX »),
échappe au quota par domaine de T-067 et crée sa propre fiche HubSpot à l'alerte ; des adresses
inventées sur UN même domaine sont, elles, comptées et regroupées (`EmailHelper::businessDomain` ne
lit pas les MX ; précisé par business-rules-scope-reviewer, revue de 672ddc8). Depuis 672ddc8, une
adresse non vérifiée peut aussi devenir la fiche HubSpot de tout son domaine : sa fiche, créée ou déjà
existante (celle d'un tiers), devient celle du domaine dès que son test est le plus récent à en
référencer une, et l'adresse la reprend à chacune de ses alertes (laravel-security-reviewer, revues de
672ddc8 et a861948 ; limite écrite dans `docs/HUBSPOT.md`). Rapporté
par laravel-security-reviewer le 2026-12-14, code vérifié ; BLOQUANT par la règle 0 (faille possible
aujourd'hui, et reCAPTCHA est éteint en production, T-069). Piste : ne retenir une fiche comme celle
du domaine, et ne créer de fiche, que pour une adresse vérifiée par code (limiter les seules créations
laisserait passer la fiche existante d'un tiers) ; à décider.
- Verifier : manuel : décision écrite sur la création de fiches pour les adresses non vérifiées, PUIS appliquée (un test Feature nommé ici prouve qu'une adresse non vérifiée ne crée plus de fiche, ou la décision contraire de l'utilisateur est datée ici)

## T-077 [NORMAL][perf] Public Suffix List absente en dev, absence non mémorisée

`storage/app/psl/public_suffix_list.dat` manque sur inbox-dev (présent en production) : le domaine
organisationnel y passe par le repli à deux libellés, et `DmarcAnalyzer::rules()` ne retient pas
l'absence, d'où un avertissement à chaque appel. Rapporté par architecture-steward et
laravel-security-reviewer le 2026-12-14, vérifié dans le code (aucun journal du dev à cette date : il n'a
aucun test). Aucune commande ni doc ne pose ce fichier (vérifié le 2026-12-14) : un nouveau serveur
retombe en silence sur le repli (trois libellés sous un ccTLD quand le deuxième est co, com, org,
net, gov, ac ou edu : juste pour co.uk, com.au, org.uk, co.jp, com.br…), faux pour les autres suffixes
à plusieurs libellés (gouv.fr, asso.fr, ltd.uk, ne.jp) : depuis T-067, tous les `*.gouv.fr` y partagent
un seul quota quotidien par domaine (précisé par business-rules-scope-reviewer et architecture-steward,
revue de 9e22197). Les tests imposent l'absence par `DmarcAnalyzer::useRules(false)` : mémoriser
l'absence ne doit pas casser ce point d'appui (architecture-steward, revue de 672ddc8).
- Verifier : `git grep -lE "publicsuffix(\.org|/list)" -- docs README.md app config | wc -l` (0 = aucune doc, commande ni config ne dit où prendre la liste, ouvert ; 0 le 2026-12-14 ; un lien seul, sans dire comment poser le fichier, ne compte pas) ; manuel : l'absence est mémorisée dans `DmarcAnalyzer::rules()` ; informatif : `test -f storage/app/psl/public_suffix_list.dat; echo $?` (1 = fichier absent, sur le dev le 2026-12-14)

## T-078 [NORMAL][ui] Langue résolue à huit endroits, deux replis navigateur qui divergent

Rapporté par architecture-steward le 2026-12-14 (revue de 9db698a), vérifié dans le code :
`HomeController` (index, standalone), `TestController` (create, instructions, track, trackStandalone,
store, `getLanguage`), `MarketingConsentController` et la route de connexion admin résolvent chacun la
langue. `detectLanguage` est copié dans deux contrôleurs et contredit le repli de
`TestController::getLanguage` : sans langue en session, `Accept-Language: de-DE,de;q=0.9,en;q=0.8` donne
l'anglais sur l'accueil et le suivi, le français sur « mes tests » (et l'inverse pour
`en-US,en;q=0.9,fr;q=0.5`) ; un visiteur de l'iframe, qui n'écrit jamais la session, y est exposé.
À faire : un seul résolveur (valeur explicite, enregistrement en session ou non, politique de repli).
- Verifier : `grep -c "function detectLanguage" app/Http/Controllers/HomeController.php app/Http/Controllers/TestController.php` (1 chacun = ouvert)

## T-079 [NORMAL][outillage] Fichiers d'agents : un fait périmé et des numéros de ligne qui ont dérivé

Rapporté par claude-docs-auditor le 2026-12-14 (revue de 9db698a), vérifié pour le premier point :
`.claude/agents/laravel-security-reviewer.md` dit que reCAPTCHA n'est vérifié que si le champ est
présent, faux depuis T-009 (exigé dès qu'il est configuré). Numéros de ligne périmés, à remplacer par
des noms de méthodes : `ui-consistency-reviewer.md` (lignes de `setLocale`), `feature-challenger.md`
(`default_test_size`), `laravel-security-reviewer.md` (`verifyRecaptcha`), `laravel-best-practices.md`
(taille de `TestController`). La liste des journaux de `gdpr-compliance-reviewer.md` omet le journal
`[TEST_CREATE]` de `store()` (corrigé avec T-067 commit 2, qui modifie ce fichier).
- Verifier : `grep -c "only verified when the field is present" .claude/agents/laravel-security-reviewer.md` (1 = ouvert) ; `grep -lE "\.php:[0-9]+" .claude/agents/*.md | wc -l` (plus de 0 = ouvert ; 9 fichiers le 2026-12-14 : la dérive touche aussi `business-rules-scope-reviewer.md`, revue de 0180cb8)

## T-080 [BLOQUANT][rgpd] Une erreur SQL peut écrire l'adresse et l'IP d'un testeur dans le journal

Rapporté par gdpr-compliance-reviewer le 2026-12-14 (revue de 4303e48), vérifié dans le code : le catch
de `TrustedDevice::create` dans `TestController::verifyCode` journalise `$e->getMessage()` et la trace ;
le message d'une `QueryException` reprend toutes les valeurs liées (adresse, navigateur, IP). Ailleurs,
`app/Exceptions/Handler.php` laisse le rapport par défaut écrire ces mêmes valeurs pour toute requête non
interceptée (`VerificationRateLimit::codeRequestRefusal`, `recordCodeRequest`, `resetsAt`…). Journal
gardé 7 jours et affiché dans l'admin (rôles `view_logs`). À faire : un rapporteur unique qui réduit une
`QueryException` à son SQLSTATE et sa classe, extrait du réducteur déjà écrit dans le catch de
`TestController::store` (SQLSTATE, première ligne, valeurs et adresses masquées), et le catch du
trusted device aligné, comme celui de `ProcessEmailAddressJob::processFoundEmails`, qui journalise le
message d'un `TestResult::updateOrCreate` (adresse d'envoi, sujet, en-têtes bruts). Précisions des revues
de 0180cb8 : le jeton du trusted device figure aussi dans les valeurs liées, sans être utilisable
(l'insertion a échoué) ; le second catch est de business-rules-scope-reviewer, vérifié.
- Verifier : `sed -n '/function verifyCode/,/^    }/p' app/Http/Controllers/TestController.php | grep -c 'getMessage()'` et `sed -n '/function processFoundEmails/,/^    }/p' app/Jobs/ProcessEmailAddressJob.php | grep -c 'getMessage()'` (1 chacun le 2026-12-14, plus de 0 = ouvert) ; manuel : `app/Exceptions/Handler.php` réduit toute `QueryException` (un test Feature nommé ici le prouve)

## T-081 [NORMAL][crm] Propriétaire HubSpot des nouveaux leads FR : prévenir les commerciaux

Depuis 9db698a, `tests.language` suit la langue de la page du test ; avant, tous les tests étaient
en « en » (303 sur 303 en production, mesuré le 2026-12-14 en lecture seule).
`HubSpotLeadService::ownerFor` attribue donc une nouvelle fiche née d'une page française au
propriétaire FR (`HUBSPOT_LEAD_OWNER_FR`), où toutes allaient au propriétaire EN ; une fiche
existante garde le sien (attribué seulement s'il est vide). Rapporté par
business-rules-scope-reviewer le 2026-12-14, vérifié dans le code. Règle en production depuis le
2026-12-14, 17:56 UTC (push de e230445), sans `HUBSPOT_LEAD_OWNER_FR` dans le `.env` de production
(relu le même jour) : le propriétaire FR par défaut de `config/services.php` s'applique ;
commerciaux non prévenus, règle non confirmée par l'utilisateur.
- Verifier : manuel : commerciaux prévenus (date, personne) et règle confirmée par l'utilisateur

## T-082 [NORMAL][boites] Antispam jamais rattaché à la création d'une boîte OAuth, ni d'une boîte d'un domaine listé

Deux chemins de création ne rattachent pas l'antispam de la boîte ; seuls `EmailAccountController::store`
(l. 184, branche MX) et `saveAntispamConfig` (l. 728, à la main) écrivent ce lien.
- **Boîtes OAuth (Gmail, Microsoft)** : `Admin\OAuthController` (l. 101 et 249, `firstOrCreate`)
  n'appelle jamais `MxDetectionService` ; le formulaire `store` ne poste que `provider=yahoo` ou
  `provider=imap` (`create.blade.php` l. 118 et 203). La boîte #24 (outlook.com, OAuth du 2026-12-03)
  n'a donc rien ; la #13 (hotmail.fr, OAuth) et la #9 (gmail.com) ont été rattachées à la main
  (configure-antispam), vraisemblablement.
- **Domaine listé d'une ligne** (`store`, branche « domaine connu » d'`analyzeEmail`) :
  `getProviderAntispamSystems` (l. 186, test l. 191) lit `$provider->type === 'antispam'`, colonne
  qu'`email_providers` n'a pas (seulement `provider_type`, dont la contrainte CHECK n'admet pas
  `antispam`) : `detected_systems = []`, alors que la branche MX rattache microsoft, yahoo, gmail ou un
  filtre B2B. Concerne par exemple yahoo.fr ; et, depuis la migration 2026_12_14_090000 (jouée sur le
  dev le 2026-12-14), hotmail.fr, live.fr, yahoo.co.uk…
Défaut antérieur à T-067. Sans rattachement, `HeaderAnalyzer` (l. 21-24) essaie tous les systèmes actifs
(`spam_filters_detected` peut être plus large) et le décompte par antispam du tableau de bord oublie ces
boîtes. Autres lecteurs de la colonne absente : `getBlockedReason` (l. 169, `switch` l. 171) rend
« Provider non valide » au lieu de la raison temporary / blacklisted / discontinued ;
`EmailProvider::scopeValid` (l. 223) et `scopeBlocked` (l. 232), sans appelant, lèveraient une erreur
PostgreSQL. Rapporté par mailbox-integration-reviewer et business-rules-scope-reviewer le 2026-12-14
(revues de 9e22197, 1a8c8c9 et 03c1d82), vérifié dans le code.
- Verifier : manuel (fait foi) : des tests Feature nommés ici, avec `EmailProviderSeeder` et `AntispamSystemSeeder` (noms réels : la ligne outlook va au système microsoft), rouges sur le code du 2026-12-14 — `store` d'une boîte yahoo.fr (`provider=yahoo`) rattache yahoo ; `MxDetectionService::analyzeEmail('x@hotmail.fr')['detected_systems']` contient microsoft ; le rappel OAuth Gmail rattache gmail et le rappel OAuth Microsoft rattache microsoft (si les rappels OAuth sortent dans leur propre item, il nomme les deux) ; en plus, `grep -cE 'provider->type([^_a-zA-Z]|$)' app/Services/MxDetectionService.php` et `grep -c "whereNotIn('type'\|orWhereIn('type'" app/Models/EmailProvider.php` (2 et 2 le 2026-12-14) lisent 0, sans suffire seuls (un renommage les met à 0 sans rien corriger)

## T-083 [NORMAL][architecture] Quatre lecteurs de `email_providers.domains`, quatre normalisations

`EmailHelper::detectProvider` (comparaison exacte), `EmailProvider::findByDomain` (`whereJsonContains`,
seule la valeur cherchée en minuscules), `EmailHelper::webmailDomains` (minuscules, espaces retirés) et
`EmailAccount::getRealProvider` (l. 243-257, `json_decode` brut puis `in_array` sensible à la casse) lisent la même colonne chacun à sa façon : un domaine saisi « Hotmail.FR » dans l'admin exempte
du quota par domaine sans faire reconnaître le fournisseur. Rapporté par architecture-steward le
2026-12-14 (revue de 9e22197), quatrième lecteur ajouté par business-rules-scope-reviewer (revue de
1a8c8c9), vérifié dans le code. À faire : un accesseur unique du modèle, qui normalise une fois.
- Verifier : manuel (fait foi) : un test Feature nommé ici enregistre « Hotmail.FR » dans une ligne et constate que les quatre lecteurs le reconnaissent ; en plus, `grep -rnE 'json_decode\(\$[a-zA-Z>-]*domains' app | wc -l` (3 le 2026-12-14) lit 0 ; `whereJsonContains('domains'` reste admis si les valeurs sont normalisées à l'écriture

## T-084 [NORMAL][metier] Quotas de test contrôlés puis comptés séparément : des créations parallèles les dépassent

`TestController::store` contrôle (`VerificationRateLimit::testQuotaRefusal`) avant `createTest` et
compte (`recordTest`) après, sans verrou ni réservation : N requêtes parallèles d'un domaine à 19 tests
passent toutes, et le domaine finit à 19 + N. Vrai aussi des quotas par adresse et par IP. Rapporté par
business-rules-scope-reviewer le 2026-12-14 (revue de 9e22197), vérifié dans le code ; écrit dans les
limites du README en attendant. À faire : réserver atomiquement (incrément conditionnel, rendu si la
création échoue) ou verrouiller par domaine autour du contrôle, de la création et du comptage.
- Verifier : manuel : un test Feature nommé ici prouve que deux créations entrelacées à la limite moins un n'en laissent passer qu'une

## T-085 [NORMAL][securite] La demande de code de « mes tests » accepte une IP littérale et une adresse trop longue

`TestController::requestAccess` (l. 478-480) valide l'adresse par `required|email`, qui accepte
`x@[203.0.113.5]`, `x@[127.0.0.1]`, `x@[IPv6:::1]` et `x@127.0.0.1` (sans crochets) ; POST /test les
refuse (`ValidEmailProvider` : `filter_var` l. 32, domaine littéral l. 40, 1a8c8c9). Un courriel de code (le code
seul) part alors vers une IP choisie par l'appelant, boucle locale comprise, par le relais SMTP
(livraison non vérifiée) ; aucun test ne peut plus être lié à une telle adresse, rien n'est exposé. Pas
de `max:255` non plus, alors que `email_verifications.email` est en `varchar(255)` : une adresse de 300
caractères dont la longueur est dans la partie locale passe la règle (un domaine de plus de 253
caractères est déjà refusé) et ferait vraisemblablement une erreur 500, dont l'exception SQL porte
l'adresse, le code et l'IP dans le journal (non essayé). Rapporté par laravel-security-reviewer le
2026-12-14 (revues de 1a8c8c9 et 03c1d82), vérifié dans le code. À faire : partager avec cette demande la règle
d'acceptation de POST /test (`filter_var` et refus des crochets, ou `email:rfc,filter` et refus des
crochets), plus `max:255` ; `businessDomain()` pourrait aussi rendre null pour un littéral (il rend `113.5]`).
- Verifier : manuel : un test Feature nommé ici, rouge prouvé sur le code actuel, poste à POST /my-tests `x@[203.0.113.5]`, `x@[IPv6:::1]`, `x@127.0.0.1` et `str_repeat('a', 288).'@example.com'` et constate pour chacune `assertSessionHasErrors('email')`, aucune ligne `email_verifications` et aucun courriel

## T-086 [NORMAL][boites] Boîte sur un domaine bloqué : `getRecommendation` lève une erreur

Pour un fournisseur bloqué (`is_valid = false` ou `provider_type` temporary, blacklisted, discontinued),
`MxDetectionService::analyzeEmail` (l. 25-30) ne rend ni `account_type` ni `confidence`, que
`getRecommendation` (l. 212-213) lit : « Undefined array key », donc une erreur 500 dans
`EmailAccountController::store` (l. 171) et `getMxRecommendation` (l. 376) pour une boîte d'un domaine
bloqué. Aucune ligne bloquée sur le dev le 2026-12-14 (0 sur 18), donc inatteignable aujourd'hui ; le
texte de `getBlockedReason` n'est montré que par `ValidEmailProvider` (l. 46). Rapporté par
mailbox-integration-reviewer le 2026-12-14 (revue de 13cb891), vérifié dans le code.
- Verifier : manuel : un test Feature nommé ici crée une ligne `provider_type = 'blacklisted'` et appelle `getRecommendation` sur l'un de ses domaines sans erreur

## T-087 [BLOQUANT][metier] Préconditions du déploiement de T-067 en production

**Déployé le 2026-12-14 à 17:56 UTC** par le push de e230445 : un push sur `main` déploie la
production (auto-déploiement Forge, ignoré jusque-là ; `.claude/workflows.md`, « Production »). Les
étapes 1, 2, 5, 6 et 7 n'étaient pas faites et restent à faire au plus tôt ; 9 est due.

Le code de T-067 est prêt sur le dev ; en production, il ne fait ce qu'on attend qu'avec ces étapes,
hors code, qui ne vivaient que dans le plan de T-067, supprimé à sa clôture
(business-rules-scope-reviewer, revues de 672ddc8 et a861948, 523c0cd, b46015f, 7bfe2b5) ; 1, 2, 3,
5, 6, 7 et 8 avant le déploiement ; 4 avant que le nouveau code soit servi (migrations sans effet
sur l'ancien code : additives, sauf `2026_12_04_190000` qui remplace l'index unique sur `email` et
l'index simple sur `LOWER(email)` par un index unique sur `LOWER(email)`, sans effet parce que
l'ancien code écrit déjà les adresses en minuscules ; sinon `recordTest` échoue sur `test_domain`,
11 caractères dans un varchar(10), et chaque alerte de domaine part en saisie manuelle) ; 10
aussitôt après l'activation ; 9 après :
1. l'équipe coupe dans HubSpot la collecte de `#test-form` et du formulaire « mes tests » par le
   script chargé par GTM : tant qu'elle crée une fiche à chaque envoi, `find(email)` trouve la fiche
   du testeur et le regroupement par domaine ne joue jamais ;
2. clés reCAPTCHA en production (T-069) ;
3. poser `RATE_LIMIT_PER_DOMAIN` dans le `.env` partagé AVANT de déployer si la valeur voulue
   diffère de 20. La production se déploie sans interruption (`current` → `releases/84882638` le
   2026-12-14 avant le déploiement de 17:56 UTC, `releases/85762681` après) et chaque release a son
   propre `bootstrap/cache` : le nouveau code ne lit jamais la config mise en cache par l'ancien
   (qui n'aurait ni `rate_limit_per_domain`, lu 0 sans second défaut, ni `free_email_domains`) ; il
   lit son propre cache, construit au déploiement depuis ce `.env` (`config.php` écrit 46 s après la
   création de la release le 2026-12-04), ou sa config en direct. Fait le 2026-12-14, après le
   déploiement, à la demande de l'utilisateur : `RATE_LIMIT_PER_DOMAIN=20` ajouté au `.env`
   partagé ; la valeur appliquée était déjà 20 (défaut, mis en cache au déploiement).
4. migrations `2026_12_04_190000`, `2026_12_14_085000`, `2026_12_14_090000` et `2026_12_14_100000`
   en production. Fait : les trois du 2026-12-14 au lot 25, par le déploiement du 2026-12-14 ;
   `2026_12_04_190000` au lot 24, par un déploiement antérieur (releases de production créées moins
   d'une minute après chacun des deux push du 2026-12-04, toutes deux avec cette migration) ;
   `migrate:status` de production relu le 2026-12-14.
5. libellés HubSpot, workflows sans réinscription ni personnalisation sur `mailsoar_test_*`
   (`docs/HUBSPOT.md`, « À faire côté HubSpot ») ;
6. une phrase dans la politique de confidentialité : les résultats du test d'une adresse
   professionnelle peuvent être ajoutés à la fiche d'une autre personne de la même organisation,
   consultée par l'équipe commerciale ;
7. nettoyage dans HubSpot des 71 fiches euploading.com (équipe ; les consentements : T-068) ;
8. la Public Suffix List présente en production (`storage/app/psl/public_suffix_list.dat`), sans
   quoi rien n'est regroupé. Fait : présente le 2026-12-14 après le déploiement.
9. après le déploiement (décision de l'utilisateur, T-067) : au prochain domaine qui revient avec
   une autre adresse, une seule fiche, `mailsoar_test_alert_count` qui monte, la note Slack
   « HubSpot: added to the existing contact for <domaine>, owned by <propriétaire> », et le workflow
   de création qui ne repart pas ; et le quota de domaine vu une fois en production : l'essai en
   conditions réelles du 2026-12-14 sur le dev a tourné sans la Public Suffix List (absente du dev,
   repli à deux libellés), jamais avec elle ;
10. redémarrer le démon `emails:watch` de production aussitôt après l'activation : lancé par
    Supervisor (`/etc/supervisor/conf.d/daemon-1099598.conf`, `command=php
    /home/forge/inbox.mailsoar.com/current/artisan emails:watch`), son répertoire de travail est la
    release active à son lancement (`readlink /proc/<pid>/cwd` → `releases/84882638` le 2026-12-14),
    et il garde l'ancien code, workers des alertes compris, jusqu'à son recyclage
    (`--max-runtime=3600`) : une heure d'alertes sans regroupement. `kill -TERM` du seul démon
    (`pgrep -fx 'php /home/forge/inbox.mailsoar.com/current/artisan emails:watch'`, motif = la ligne
    `command=` de la conf ; aucun ou plusieurs PID : la relire), attendre sa sortie (jusqu'à 5 min :
    il finit son relevé et son drainage), puis vérifier que `pgrep` rend un autre PID, dont le `cwd`
    est la nouvelle release. Fait le 2026-12-14 sans intervention : un seul démon, sur
    `releases/85762681` depuis 18:12 UTC (recyclage horaire).
- Verifier : manuel : chaque étape porte ici une note datée « fait » (ou la décision contraire de l'utilisateur) ; item fermé quand les dix en ont une

## T-088 [BLOQUANT][alertes] Alerte perdue quand le worker meurt en plein job ou que la base tombe pendant l'envoi

`SpamAlertService::handle` réserve l'alerte (`spam_alert_sent_at`) avant l'envoi et ne la rend que
dans son `catch` : un worker tué en plein job (limite du démon, mémoire, redémarrage) laisse la
réservation prise, et le nouvel essai du job répond `already_sent` sans rien envoyer. Même perte
quand la base tombe pendant l'envoi : la remise de la réservation, dans le `catch`, échoue aussi
(son exception remplace l'originale). Seule une reprise des réservations sans `spam_alert_slack_ts`
couvre ces cas, et elle doit distinguer une alerte jamais envoyée d'une alerte postée dont le ts
n'a pas été écrit (mise à jour à part, après `post()`), sous peine de doublon Slack et, sans id
HubSpot, de double compte (T-097). Ni une marque en base écrite avant l'envoi ni l'âge ne tranchent
un worker tué pendant `post()` (jusqu'à `SpamAlertService::SLACK_TIMEOUT_SECONDS`) : seule une
recherche dans le canal le fait ; sans elle, l'utilisateur choisit « au plus une fois » (perte) ou
« au moins une fois » (doublon). Le doublon existe déjà sur un chemin ordinaire : Slack qui accepte
mais répond après le délai fait rendre la réservation par le `catch`, et le nouvel essai reposte.
(mailbox-integration-reviewer et business-rules-scope-reviewer, revues de 672ddc8 à 92ab2c2.)

Sous-cas à couvrir, chacun par un test (une conception sans marque cherche dans le canal pour toute
ligne de 2 et 3) :
1a. réservation plus jeune que `SendSpamAlertJob::$timeout` plus
    `SpamAlertService::SLACK_TIMEOUT_SECONDS` (PHP ne traite l'alarme du job qu'au retour de l'appel
    HTTP ou SQL en cours, une attente SQL n'ayant pas de borne, à vérifier par un verrou de ligne
    tenu plus longtemps que `$timeout` ; `$timeout` est figé dans la charge du job à sa mise en
    file : un seuil lu sur la classe est trop court pour les jobs déjà en file si la valeur baisse),
    sans marque : pas touchée ;
1b. la même, marquée : pas touchée (un worker peut être dans `post()`) ;
2. réservation postérieure au déploiement de la reprise, plus vieille, sans marque ni ts :
   renvoyée ;
3a. réservation plus vieille, marquée, sans ts, alerte trouvée dans le canal : son ts écrit dans
    `spam_alert_slack_ts`, pas de nouvel envoi ;
3b. la même, suite de fil trouvée dans le fil du parent (`conversations.replies` sur le `thread_ts`
    réellement utilisé, gardé par la marque : `openThreadFor` recalculé peut ne plus le rendre) : ts
    du parent écrit dans `spam_alert_slack_ts` (c'est lui que `openThreadFor` rend aux alertes
    suivantes), pas de nouvel envoi ;
3c. la même, alerte absente : renvoyée ; ou, sans recherche dans le canal, 3a à 3c renvoyées et
    doublon accepté par l'utilisateur ;
4. réservation rendue par le `catch`, marquée, sans ts, avant le dernier essai (Slack lent) : le
   nouvel essai du job cherche avant d'envoyer, ou doublon accepté ;
5. réservation sans ts antérieure au déploiement de la reprise : jamais renvoyée à l'aveugle
   (recherche, ou liste soumise à l'utilisateur), avec un âge plafond ;
6. réservation avec `spam_alert_slack_ts` : jamais renvoyée ;
7. réservation rendue par le `catch` au dernier essai (Slack en panne ou lent environ 6 minutes avec
   le démon, 10 à 15 sur le seul planificateur ; `$tries` 3, `$backoff` 60/300) : aujourd'hui plus
   aucun job (`TestObserver` ne relance qu'à un changement de statut), alerte perdue, ou postée sans
   trace si Slack était lent (sans marque ; avec celle du cas 4, la ligne reste marquée sans
   réservation ni ts). Issue exigée : la reprise voit cette ligne (marque gardée, ou réservation non
   rendue au dernier essai) ; alerte trouvée : son ts (celui du parent pour une suite, cf. 3b) écrit
   et `spam_alert_sent_at` repris à sa date d'origine, pas à `now()` (sinon `openThreadFor` rendrait
   ce fil ancien aux alertes suivantes du domaine), pas de nouvel envoi ; alerte absente du canal et
   du fil : renvoyée ; ou, sans recherche, renvoyée à l'aveugle, doublon accepté par l'utilisateur ;
   ou perte acceptée par l'utilisateur ; le choix noté et daté ici ;
8. réservation prise par `alerts:spam` sans `--force` (`SendSpamAlertCommand`, hors job : pas de
   `$timeout`, seules les limites HTTP bornent l'envoi) : une interruption pendant `post()` laisse
   la ligne de 3 ; un échec de Slack rend la réservation et la commande échoue, sans job derrière :
   même issue exigée qu'en 7 ; le seuil de 1a ne vaut pas pour ses réservations : ses appels HTTP
   vont jusqu'à 70 s (73 avec l'attente du verrou HubSpot, sous le seuil), mais rien ne l'interrompt
   (pas d'alarme) et ses attentes SQL n'ont pas de borne : borne à justifier, ou réservation de la
   commande distinguée de celle du job ;
9. dernier essai tué ou en échec avant la réservation (`SpamAlertService::handle`, avant la mise à
   jour de `spam_alert_sent_at`) : ni réservation ni marque de cet essai (une marque d'un essai
   précédent, cas 4, peut rester, et l'alerte être déjà dans le canal), aucune reprise des
   réservations ne le voit : alerte perdue, ou postée sans trace. Issue exigée : la reprise voit les
   tests terminés sans réservation (une relance depuis `failed()` ne suffit pas seule : pour un
   worker tué de l'extérieur, elle ne tourne qu'après `retry_after` (180 s), quand le job est repris
   et marqué en échec ; pour un dernier essai tué par son propre `$timeout` (90 s), aussitôt, dans
   le gestionnaire d'alarme, avant la sortie du worker ; dans les deux cas en un seul appel jamais
   réessayé, perdu si le worker est tué ou la base indisponible pendant `failed()`, et avec une
   garde contre la boucle), par un balayage des tests `completed` / `timeout` sans
   `spam_alert_sent_at` borné sur `created_at` (la fenêtre de fin, au moins l'âge plafond de 5 et
   l'horizon des essais de 7 ; `tests` n'a pas de colonne de fin indexée ; le taux de la fenêtre
   calculé en une requête groupée, pas une par test), et pour un test rouvert par `forceRecheck`,
   qui rouvre un test de tout âge jusqu'à sa purge (la rétention plus jusqu'à un jour, la purge
   passant chaque nuit à 02:00 sans rattrapage d'une nuit manquée), une prise en charge à la
   réouverture (marque posée par `forceRecheck`, ou contrôle lancé par lui ; un test du sous-cas
   « test rouvert par l'admin, dernier essai tué avant la réservation ») : élargir la fenêtre de
   `test_retention_days` (il faudrait d'ailleurs `test_retention_days` + 1 jour, plus chaque nuit de
   purge manquée : la purge se fait sur `created_at`, que `forceRecheck` ne change pas) ferait lire
   au balayage, toutes les 5 minutes, tous les tests terminés de la rétention (90 jours en
   production, `TEST_RETENTION_DAYS` lu sur le serveur de production pendant l'enquête de T-067),
   puisque `spam_alert_sent_at` est vide sur presque tous et que `tests_created_at_index` ne borne
   que `created_at` ; une fenêtre large exige donc une marque d'évaluation qui sort les tests sous
   le seuil, ou un index partiel sur `spam_alert_sent_at IS NULL` et le statut, à dimensionner sur
   le nombre de tests par jour multiplié par la rétention ; puis l'issue de 7 pour la suite
   (recherche avant tout renvoi, ou doublon accepté).
- Verifier : manuel : chaque sous-cas numéroté de la liste ci-dessus (1a à 9) est couvert par son propre test Feature, nommé ici (sans marque, 1b et 3a à 3c sont sans objet et 2 se couvre par trois tests : alerte trouvée au premier niveau ; suite trouvée dans un fil que `openThreadFor` recalculé ne rend plus, fenêtre `thread_days` passée ou fil plus récent du domaine, avec le ts du parent écrit ; alerte absente) ; quel que soit le dessin, 9 se couvre par deux tests : test terminé sans réservation vu par le balayage ; test rouvert par `forceRecheck`, plus vieux que la fenêtre du balayage, dernier essai tué avant la réservation ; une issue de 7, 8 ou 9 qui n'est qu'une perte constatée ne ferme pas l'item sans l'accord daté de l'utilisateur ; un état découvert en revue s'ajoute à la liste avant la fermeture ; tout doublon accepté et la garantie retenue (« au plus » ou « au moins une fois ») sont décidés par l'utilisateur, notés ici et datés, puis écrits dans le docblock de `SpamAlertService::handle` et dans `docs/HUBSPOT.md`

## T-089 [NORMAL][config] Laravel 10 sous PHP 8.5 : dépréciation à chaque sortie d'une commande appelée par Artisan::call

`InteractsWithIO::parseVerbosity` (vendor, Laravel 10) lit `$this->verbosityMap[null]` : PHP 8.5 le
déprécie (« Using null as an array offset »). Vu le 2026-12-14 dans tinker pendant la vérification de
T-067 (`Artisan::call('gdpr:erase', …)` : une ligne par `line()`/`warn()`). Silencieux ailleurs : le
canal `deprecations` est `null` par défaut (`config/logging.php`). Une version de PHP qui en ferait
une erreur casserait la sortie de toute commande appelée ainsi (planificateur compris). Laravel 10 ne
prend pas PHP 8.5 en charge : montée de version du framework, ou version de PHP, à décider.
- Verifier : `php artisan tinker --execute="Artisan::call('inspire');" 2>&1 | grep -c "array offset"` (plus de 0 = ouvert ; 1 le 2026-12-14)

## T-090 [NORMAL][rgpd] Copies `.gz` des journaux quotidiens jamais supprimées sur le dev

Le logrotate de Forge (`/etc/logrotate.d/forge-3535238` : `storage/logs/*.log`, `weekly`, `rotate 2`,
`notifempty`, `create`) tourne une fois un `laravel-AAAA-MM-JJ.log` : recréé vide, il ne l'est plus,
Monolog le supprime ensuite (7 fichiers les plus récents), et sa copie `.gz` reste sans fin. Ces
journaux gardent, au-delà de la conservation annoncée, les messages d'exception (le dev est en
`LOG_LEVEL=error` : ni les IP de vérification ni les adresses d'admin, journalisées en info et
warning, n'y sont écrites), qui peuvent porter des adresses : 33 des 37 lignes `local.ERROR` de
`laravel-2026-12-04.log.1.gz` contiennent `@` ou `%40` (gdpr-compliance-reviewer et
claude-docs-auditor, revues de 523c0cd et de b46015f ; fichier présent le 2026-12-14). Pistes : tâche
planifiée qui supprime les `storage/logs/*.gz` de plus de 7 jours, ou sortir les fichiers quotidiens
du motif de Forge ; production non vérifiée (niveau compris). Au passage, corriger « 7 jours » dans
le docblock d'`Admin\LogsController` et « Rotation hebdomadaire » dans `config/logging.php`
(`days => 7` garde les 7 fichiers les plus récents, pas 7 jours).
- Verifier : `find storage/logs/ -name 'laravel-*.log.*.gz' -mtime +7 | wc -l` (plus de 0 = ouvert ; 1 le 2026-12-14)

## T-091 [NORMAL][rgpd] Effacer l'historique d'une propriété HubSpot sur la fiche d'un collègue

`gdpr:erase` dit de ne pas supprimer la fiche de domaine d'un autre testeur ; l'historique des
propriétés `mailsoar_test_spam_rate`, `_score`, `_sending_domain` et `_alerted_at` y garde les chiffres
des alertes de la personne effacée, et vider une valeur ne l'efface pas. Quand le domaine d'envoi
désigne la personne (`jean-dupont.fr`), aucune méthode connue : l'API HubSpot ne semble pas effacer
une valeur d'historique sans supprimer la fiche (non vérifié). Réponse à obtenir de l'équipe ou du
support HubSpot, puis l'écrire dans `docs/HUBSPOT.md` (gdpr-compliance-reviewer, revue de 523c0cd).
- Verifier : `grep -c "reste à établir avec l'équipe (T-091)" docs/HUBSPOT.md` (plus de 0 = ouvert)

## T-092 [NORMAL][securite] Domaine d'envoi pris du `d=` DKIM sans contrôle de nom d'hôte

Sans From lisible, `SendingDomainAnalyzer` garde le `d=` de la première signature DKIM tel quel
(`[^;\s]+`), puis `AnalyzeSendingDomainJob` l'enregistre en `sending_domain`. Un testeur anonyme peut
ainsi faire afficher n'importe quelle chaîne : échappée dans l'alerte Slack depuis la revue de 523c0cd, elle y
reste un lien cliquable si c'est une URL (`d=https://…`), et paraît ailleurs (page publique, admin,
HubSpot `mailsoar_test_sending_domain`). Piste : le même contrôle `[A-Za-z0-9.-]+` que
`SendingDomainAnalyzer::domainOf` (pas `EmailHelper::domainOf`, qui n'en a pas)
(laravel-security-reviewer, revue de 523c0cd).
- Verifier : `grep -rc "function test_a_dkim_d_tag_that_is_not_a_hostname_is_not_kept" tests/Feature | grep -vc ':0$'` (0 = ouvert : le test qui prouve qu'un `d=` hors nom d'hôte n'est pas gardé n'existe pas encore)


## T-093 [NORMAL][tests] La suite de tests écrit dans les journaux du site de dev

`phpunit.xml` ne fixe aucune variable `LOG_*` : les erreurs journalisées par les tests (`testing.ERROR`,
adresses de fixtures) vont dans le `storage/logs` du site servi, s'affichent sur la page « Logs » de
l'admin et restent dans ses copies `.gz` (T-090) : 765 lignes dans `laravel-2026-12-04.log.1.gz`,
158 des 171 entrées du fichier du 2026-12-14, et 249 lignes de `laravel.log` le même jour, écrites
par `LoggerService` sur le canal `single` nommé en dur (claude-docs-auditor, gdpr-compliance-reviewer
et business-rules-scope-reviewer, revues de b46015f et 7bfe2b5). `LOG_CHANNEL` ne suffit donc pas.
Piste : `<env name="LOG_LEVEL" value="emergency"/>` dans `phpunit.xml` (tous les canaux de
`config/logging.php` lisent ce niveau ; `MessageLogged` est émis quel que soit le niveau, à vérifier
sur les tests qui l'écoutent).
- Verifier : `grep -c 'name="LOG_LEVEL" value="emergency"' phpunit.xml` (0 = ouvert ; la valeur compte : `error`, celle du dev, laisserait passer les lignes de tests)

## T-094 [BLOQUANT][securite] Secrets, sessions et journaux du dev lisibles par tous les comptes du serveur

Sous `/home/forge` (755), tout compte local lit :
- le `.env` partagé du site (`/home/forge/inbox-dev.myaeda.com/.env`, 775) et sa copie
  `.env.bak-2026-12-04` (775), aux mêmes `APP_KEY` et `DB_PASSWORD` (superutilisateur PostgreSQL
  `forge`) ;
- la config en cache des trois anciennes releases (`releases/84776137`, `84825733`, `84826976` :
  `bootstrap/cache/config.php`, 664), aux mêmes `APP_KEY` et `DB_PASSWORD` (comparés le 2026-12-14,
  revue de sécurité de b569fbe) ;
- `storage/framework/sessions` (775 : les noms de fichiers sont les identifiants de session ; fichiers
  en 644 et 664) : jeton d'appareil de confiance en clair, adresse vérifiée, tests possédés ; avec
  l'`APP_KEY` lisible, un cookie de session valide se fabrique, sessions d'admin comprises, et les
  jetons OAuth et mots de passe chiffrés des boîtes du panel se déchiffrent ;
- `storage/logs` (775) : `laravel.log` et tout `*.log` du répertoire, recréés en 755 par le
  logrotate de Forge (`/etc/logrotate.d/forge-3535238`, `create 755`), sorties `appendOutputTo`
  comprises ; les fichiers quotidiens de Monolog et leurs `.gz` (664, messages d'exception, T-090) ;
- les journaux Supervisor des démons (`/home/forge/.forge`, 755, à `forge` ;
  `daemon-1274993.log`, root, 644, et ses rotations), qui reçoivent les messages d'exception des
  cycles (`WatchEmailsCommand`) ;
- `~/.claude` (775) : `jobs/`, `shell-snapshots/`, `skills/`, `reviews/`, `settings.local.json`
  (contenu non inspecté ; `projects/` est en 700).

Bloquant : la règle 0 classe « faille possible » en BLOQUANT. Seuls `root` et `postgres` ont un shell
en plus de `forge`, mais un compte de service sans shell lit aussi, et le rôle PostgreSQL de
l'application, superutilisateur, lit les fichiers lisibles par tous (`pg_read_file`)
(gdpr-compliance-reviewer, business-rules-scope-reviewer et laravel-security-reviewer, revues de
b46015f, 7bfe2b5, 1477927, b569fbe et a2e449c). Pas de `chmod 750 /home/forge` : le démon Forge
1060130 (`dmarc-mx` d'AEDA) tourne sous le compte `aeda-mx` depuis
`/home/forge/local.myaeda.com/current/dmarc-microservice/` et serait coupé ; lui ouvrir l'accès par
ACL ou par le groupe `forge` lui ouvrirait aussi le `.env` (775 : groupe en écriture). Pistes, au
choix de l'utilisateur :
- d'un coup pour le site : `chmod 750 /home/forge/inbox-dev.myaeda.com` (aucun processus d'un autre
  compte n'y passe : démon 1274993, nginx et php-fpm sous `forge`) ; ferme aussi
  `storage/framework/cache` (fichiers lisibles par tous) et les `.git/config` de T-096 ; restent
  `/home/forge/.forge` et `~/.claude` ;
- sinon, un par un : supprimer `.env.bak-2026-12-04` si l'utilisateur confirme qu'il ne sert plus,
  sinon `chmod 640` ; `chmod 640` du `.env` ; supprimer les trois anciennes releases (ou leur
  `bootstrap/cache/*.php`) ; `chmod 750` de `storage/logs`, `storage/framework/sessions` et
  `/home/forge/.forge` (fermer le répertoire suffit, quel que soit le mode des fichiers créés
  ensuite, rotations comprises ; `.forge` est à `forge`, sans root) ; `chmod 700 ~/.claude` ;
- en plus : `'permission' => 0640` sur les canaux `daily`, `single` et `email_processing`.

Le jeton GitHub des `.git/config` : T-096. Production non vérifiée.
- Verifier : `S=/home/forge/inbox-dev.myaeda.com; { [ "$(stat -c '%a %G' $S | awk '{print $1 % 10, $2}')" = '0 forge' ] || { find $S/.env $S/storage/logs $S/storage/framework/sessions $S/storage/framework/cache -maxdepth 0 -perm /o=rx 2>&1; find $S -maxdepth 1 -name '.env?*' -perm /o=r 2>&1; find $S/releases -maxdepth 4 -path '*/bootstrap/cache/config.php' -perm /o=r 2>&1; }; find /home/forge/.forge /home/forge/.claude -maxdepth 0 -perm /o=rx 2>&1; getent group forge | awk -F: '$4 != ""'; awk -F: -v g="$(getent group forge | cut -d: -f3)" 'BEGIN{if(g=="")print "NOGID"} $4==g && $1!="forge"' /etc/passwd; } | wc -l` (plus de 0 = ouvert ; 10 le 2026-12-14 ; un chemin absent compte comme ouvert, un membre du groupe `forge`, primaire ou non, aussi, et un groupe `forge` introuvable ; le répertoire du site ne compte comme fermé que s'il est du groupe `forge`, sans droit pour les autres ; les ACL nommées n'y sont pas vues : `getfacl -cp` de ces chemins et du répertoire du site ne doit montrer aucune entrée `user:` ou `group:` nommée)

## T-095 [NORMAL][tests] `Artisan::output()` vide dans le premier test d'un processus

`RefreshDatabase` lance `migrate:fresh` par `$this->artisan()` au premier test du processus : le
`PendingCommand` lie `OutputStyle` à un mock dont le `BufferedOutput` n'écrit rien, et la liaison
reste pour tout ce test. Un test qui lit `Artisan::output()` voit alors une chaîne vide quand il
tourne seul (`--filter`) : une assertion « ne contient pas » passe à tort, une preuve du rouge peut
échouer pour une autre raison que celle visée (constaté le 2026-12-14 sur les tests de `gdpr:erase`
de la revue de 1477927 ; ces tests lisent depuis la sortie par `$this->artisan()`). Piste : dans
`Tests\TestCase::setUp()`, retirer cette liaison après `parent::setUp()`
(`$this->app->offsetUnset(OutputStyle::class)`), en gardant `$this->artisan()` pour les tests qui
l'utilisent (laravel-best-practices, revue de b569fbe : sans effet sur `expectsOutput`).
- Verifier : `grep -c 'offsetUnset(OutputStyle::class)' tests/TestCase.php` (0 = ouvert)

## T-096 [BLOQUANT][securite] Identifiants GitHub dans l'URL du remote, lisibles par tous les comptes

`remote.origin.url` des cinq releases du dev (`releases/000000`, `84776137`, `84825733`, `84826976`
et `84827353`, celle servie) porte un identifiant `https://<user:password>@github.com/…` ; leurs
`.git/config` sont en 664 sous des répertoires traversables par tous (`/home/forge` 755) : tout
compte local lit un jeton du dépôt source (portée non vérifiée : lecture, peut-être écriture).
Constaté le 2026-12-14 sans afficher la valeur (laravel-security-reviewer, revue de b569fbe) ; le
même jour, un `git remote -v` lancé par une revue (gdpr-compliance-reviewer, revue de 624b70e) l'a
affiché dans sa sortie : raison de plus de le révoquer. Production non vérifiée. Pistes, par
l'utilisateur :
- révoquer le jeton sur GitHub et en émettre un nouveau (il a déjà été lisible) ;
- le sortir de l'URL : clé de déploiement SSH, ou assistant d'identifiants dont le fichier est en 600 ;
  attention, le `git push` de ce checkout passe aujourd'hui par cette URL ;
- `chmod 750 /home/forge/inbox-dev.myaeda.com` (T-094) ferme aussi la lecture des `.git/config`, sans
  remplacer la révocation (jamais `chmod 750 /home/forge` : il couperait `dmarc-mx` d'AEDA, T-094) ;
- un nouveau jeton ne va pas non plus dans `http.*.extraheader`, un `url.*.insteadOf`, un
  `credential.helper` (git passe toute valeur au shell : `!f() { … }`, `/bin/sh -c …`) ou un fichier
  d'identifiants lisible par d'autres.
- Verifier : `{ unset $(env | grep -o '^GIT_[A-Za-z0-9_]*') XDG_CONFIG_HOME; export HOME=/home/forge; for r in /home/forge/inbox-dev.myaeda.com/releases/*/; do git -C "$r" rev-parse --git-dir >/dev/null 2>&1 || echo ERR; git -C "$r" config --get-regexp '^(remote\..*\.(url|pushurl)|url\..*|http\..*extraheader|credential\..*helper)$'; [ $? -le 1 ] || echo ERR; done; git config --global --get-regexp '^(url\..*|http\..*extraheader|credential\..*helper)$'; [ $? -le 1 ] || echo ERR; find /home/forge/.git-credentials /home/forge/.config/git/credentials ! -perm 600 2>/dev/null; } | grep -cE 'https?://[^/@ ]*@|ERR|extraheader|--file|credentials|helper '` (plus de 0 = ouvert ; 5 le 2026-12-14 ; n'affiche que le compte ; les variables `GIT_*` héritées sont retirées, `HOME` fixé ; une erreur de `git` et une release que `git` refuse de lire (propriétaire du dossier ou de `.git` différent) comptent comme ouvertes, une release sans remote non ; tout `credential.helper` compte : à examiner)
- Verifier : manuel : révocation de l'ancien jeton sur GitHub confirmée ici par une note datée de l'utilisateur

## T-097 [BLOQUANT][crm] Synchro HubSpot sans id écrit sur le test : nouvel essai, seconde fiche, note muette

Quand la synchro HubSpot réussit mais que l'écriture de l'id sur le test échoue (erreur de base,
`SpamAlertService::syncHubSpot`), la fiche est annoncée et l'échec journalisé (a2e449c). Restent :
un nouvel essai du job (message Slack en échec) resynchronise, faute d'id, et compte l'alerte deux
fois dans `mailsoar_test_alert_count` (une fiche créée y est dite « existing contact ») ; le
collègue suivant du domaine ne trouve pas la fiche (`Test::hubspotContactIdForDomain`) et en crée
une seconde (nouveau lead, workflow) ; la note Slack ne dit pas que le lien manque ; `gdpr:erase`
ne liste pas une fiche de domaine ainsi rattachée (business-rules-scope-reviewer,
gdpr-compliance-reviewer, laravel-best-practices, revue de a2e449c). Double panne (base puis Slack, ou
base puis collègue). Même nouvel essai quand la synchro elle-même échoue (réponse HubSpot perdue après
une écriture appliquée) puis que l'envoi Slack échoue : aucun id, donc nouvelle synchro et double
compte, une fiche créée au premier essai annoncée « existing contact » (business-rules-scope-reviewer,
revue de e65a871). Pistes : porter l'id dans la mise à jour qui rend la réservation et dans celle de
`spam_alert_slack_ts` ; marquer la tentative de synchro sous le verrou avant l'appel HubSpot, pour
qu'un nouvel essai garde la note de saisie manuelle sans rappeler HubSpot ; suffixer la note (« not
linked to the test: see log »).
- Verifier : `grep -cE 'function test_a_retry_after_a_failed_(link_write|sync)_does_not_sync_again|function test_an_unlinked_contact_is_said_in_the_note' tests/Feature/SpamAlertHubSpotTest.php` (moins de 3 = ouvert)

## T-099 [NORMAL][rgpd] Retrouver une alerte Slack par l'identifiant du test ou l'adresse masquée : à vérifier

`gdpr:erase` donne à chercher dans le canal des alertes les identifiants `MS-…` des tests et
l'adresse masquée. L'identifiant n'est que dans un bloc de contexte et l'URL d'un bouton, l'adresse
masquée dans un champ de section (`SpamAlertService`), et le `text` du message n'a que le taux et le
domaine d'envoi ; l'adresse masquée contient `*`, joker de la recherche Slack. La recherche les
trouve-t-elle, réponses de fil comprises ? (gdpr-compliance-reviewer et business-rules-scope-reviewer,
revues de a2e449c et e65a871). Sinon : mettre les deux dans le `text`.
- Verifier : manuel : chercher dans le canal une alerte mère et une réponse de fil, chacune par son `MS-…` et par son `a***@domaine` ; les quatre trouvées = fermé (note datée ici), sinon corriger le `text`

## T-101 [NORMAL][securite] Domaine d'envoi tiré du d= DKIM sans validation de nom d'hôte

`SendingDomainAnalyzer` prend, faute de domaine lisible dans le From, le `d=` de la signature DKIM
(`/\bd=([^;\s]+)/`), et `AnalyzeSendingDomainJob` l'enregistre tel quel dans `tests.sending_domain` :
`<`, `>`, des caractères de contrôle (ESC, C1 comme U+009B) et de mise en forme (bidi, U+202E) y
passent. `gdpr:erase` échappe sa ligne et retire ces caractères (revues de 6122921, 5f193e2 et
91f7473), mais la valeur s'affiche ailleurs (admin, Slack, HubSpot). Rapporté par laravel-security-reviewer (revue de 5f193e2) ; non vérifié : qu'un message
réel garde un ESC dans `raw_headers`. Piste : valider le repli comme `SendingDomainAnalyzer::domainOf` (pas `EmailHelper::domainOf`, qui ne valide rien).
- Verifier : `grep -rc 'function test_a_dkim_domain_fallback_must_be_a_hostname' tests/ | grep -vc ':0$'` (0 = ouvert)

## T-102 [BLOQUANT][alertes] Fil Slack accroché à une alerte racine effacée à la main

`SpamAlertService::openThreadFor` rend le `spam_alert_slack_ts` de la dernière alerte du même
domaine d'envoi de moins de `thread_days` (7 jours par défaut), et une suite garde le ts de sa
racine (`$thread ?? $ts`). Une racine reste servie tant que des suites arrivent à moins de
`thread_days` l'une de l'autre, quel que soit l'âge de son test. Quand l'étape Slack de `gdpr:erase`
fait effacer à la main une alerte racine (test listé, ou alerte attribuée par l'historique de
`mailsoar_test_report_url` ou par le bouton HubSpot, tests purgés compris), les suites des collègues
portent toujours son ts : les alertes suivantes du domaine partent sous un message effacé, ou sont
refusées par Slack (exception, réservation rendue, trois essais en échec : alerte perdue, T-088 cas
7), tant qu'une suite de moins de `thread_days` le porte. Même effet après un déplacement des
alertes vers un autre canal : aucun canal n'est gardé à côté du ts. `gdpr:erase` ne connaît pas le
ts d'une racine dont le test est purgé : la correction vit côté alerte (par exemple, une racine
refusée ou introuvable fait ouvrir un nouveau fil). Repris de T-100, fermé le 2026-12-14 sur la
décision de garder les alertes non attribuables ; signalé par gdpr-compliance-reviewer (revue de
efbc238). Non vérifié : la réponse réelle de Slack à un `thread_ts` effacé.
- Verifier : `n=0; for t in erased_by_hand_whose_test_is_purged of_another_channel; do grep -rqE --include='*Test.php' "^[[:space:]]*(public[[:space:]]+)?function test_an_alert_does_not_thread_under_a_root_${t}\(" tests/ && n=$((n+1)); done; echo $n` (moins de 2 = ouvert ; la racine effacée est celle d'un test déjà purgé)

## T-103 [NORMAL][tests] La suite lit les quotas du .env du dev

`phpunit.xml` ne fixe ni `RATE_LIMIT_PER_DOMAIN` ni `RATE_LIMIT_PER_EMAIL` ni `RATE_LIMIT_PER_IP`
(et il n'y a pas de `.env.testing`) : la suite lit les quotas du `.env` du dev. Une valeur basse
posée pour une vérification en conditions réelles (2026-12-14, `RATE_LIMIT_PER_DOMAIN=1`) peut la
faire échouer sans rapport avec le code ; une valeur à 0 peut aussi la faire passer à tort : tout
refus de quota rend le même `error_code` (`RATE_LIMIT_EXCEEDED`), et
`PublicTestCreationTest::test_the_daily_limit_applies_to_aliases_of_the_same_address` ne vérifie pas
lequel (mesuré par laravel-security-reviewer avec `RATE_LIMIT_PER_IP=0` : il passe alors que le test
du quota partagé entre alias échoue). Contournement en attendant : préfixer le lancement par
`RATE_LIMIT_PER_DOMAIN=20` (et toute autre variable de quota modifiée dans le `.env`). Signalé par
laravel-security-reviewer (revues de efbc238 et 4a5a584). Piste : les trois fixées aux défauts du
code dans `phpunit.xml` par `<server …/>`, une entrée par nom (`<env force>` n'écrit que `putenv` et
`$_ENV`, et Laravel lit `$_SERVER` d'abord : une variable exportée dans le shell passerait encore ;
`force` n'a pas d'effet sur `<server>`, où la dernière entrée d'un même nom l'emporte ; les `DB_*`
n'y échappent que par le contrôle de `tests/TestCase.php`), ou ces trois valeurs contrôlées dans
`TestCase`, et `'quota' => 'email'` vérifié dans ce test (mesures de laravel-security-reviewer,
revue de 5c59040).
- Verifier : `php -r '$d=new DOMDocument;$d->load($argv[1]);$x=new DOMXPath($d);$n=0;foreach(["DOMAIN"=>20,"EMAIL"=>50,"IP"=>100] as $k=>$v){$e=$x->query("//php/server[@name=\"RATE_LIMIT_PER_$k\"]");$n+=$e->length===1&&$e->item(0)->getAttribute("value")===(string)$v;}echo $n;' phpunit.xml` (moins de 3 = ouvert ; si le choix est le contrôle dans `TestCase`, remplacer par le nom de son test) ; `awk '/function test_the_daily_limit_applies_to_aliases_of_the_same_address/,/^    }/' tests/Feature/PublicTestCreationTest.php | grep -c "'quota' => 'email'"` (0 = ouvert)

## T-104 [NORMAL][rgpd] `gdpr:erase` laisse l'adresse dans les jobs et les journaux

`gdpr:erase` efface les lignes de `tests` (résultats et pivot en cascade), `email_verifications`,
`trusted_devices`, `user_preferences`, `marketing_consents` et les quotas `email` / `test_email` de
`verification_rate_limits` ; l'adresse reste ailleurs : dans la charge des jobs en file ou en échec
(`WithdrawMarketingConsentJob` porte `public string $email`, jusqu'à 2,6 h de reprises en file ;
`failed_jobs` est purgé après 7 à 8 jours, `app/Console/Kernel.php`), dans les fichiers de session
(`SESSION_DRIVER=file` du dev, stockage de production à vérifier ; `verified_email`, `verified_ip`,
et `_previous.url` qui garde /my-tests/verify?email=… ou /unsubscribe?email=…, même sans
vérification ; jusqu'au ramassage, loterie de 2 sur 100), dans les journaux de Laravel (T-090) et
dans le journal d'erreurs de nginx (le journal d'accès du site est coupé, `access_log off` ; la
ligne d'une requête en erreur sur /my-tests/verify?email=… ou /unsubscribe?email=…, ou qui les a
pour Referer, la porte ; 14 rotations d'un fichier non vide, `notifempty`, donc sans borne en
jours ; constaté sur le dev, production à vérifier ; ces URL portent l'adresse encodée, @ en %40 et
+ en %2B, dans les sessions comme dans ce journal : une recherche de l'adresse brute les manque),
chez le fournisseur d'envoi des codes de vérification (à vérifier en production), et dans les
résultats (`from_email` / `from_name`, `raw_headers`, `subject`, `body_preview`) des tests d'autres
visiteurs (la recherche ne porte que sur `tests.visitor_email`). Le docblock de la commande les
nomme ; les messages reçus dans les boîtes du panel sont suivis à part (T-105). Signalé par
gdpr-compliance-reviewer (revues de 4a5a584, 5c59040, b54b47f et 91dff0c). Piste : faire d'abord le
retrait de consentement en attente (en synchrone, ou garder le job jusqu'à ce qu'il ait tourné : un
job supprimé laisserait le consentement actif dans HubSpot), puis supprimer les lignes de `jobs` /
`failed_jobs` dont la charge contient l'adresse, et dire dans la sortie ce qui part à sa propre
échéance.
- Verifier : `n=0; for t in withdraws_consent_before_removing_the_address_from_queued_and_failed_jobs lists_what_expires_on_its_own; do grep -rqE --include='*Test.php' "^[[:space:]]*(public[[:space:]]+)?function test_erasure_${t}\(" tests/ && n=$((n+1)); done; echo $n` (moins de 2 = ouvert)

## T-105 [NORMAL][rgpd] Les messages reçus restent sans échéance dans les boîtes du panel

Aucun code ne supprime, ne déplace ni ne met à la corbeille un message relevé dans les boîtes du
panel (Gmail, Outlook, IMAP) : `tests:clean` et `gdpr:erase` n'effacent que les copies en base
(`test_results`). Les messages des tests, en-têtes complets (From, Return-Path, `d=` DKIM, IP
d'envoi) et corps, y restent sans échéance de notre fait (le dossier spam de Gmail est vidé après 30
jours selon sa documentation ; pour les autres boîtes du panel, aucune purge n'est vérifiée : sur le
dev, Outlook grand public (outlook.com, hotmail.fr), Outlook sur domaine propre (probablement
Microsoft 365), IMAP (laposte.net ; gmx.com et orange.fr inactifs) et Yahoo (inactif) ; production
non relevée ; à vérifier par fournisseur et type de compte, par la règle documentée du fournisseur,
la stratégie de rétention du tenant ou la date du plus ancien message), au-delà de la rétention
annoncée des tests, et un effacement demandé ne les atteint pas. Signalé par
gdpr-compliance-reviewer (revue de 5c59040). Piste : supprimer le message à la purge du test (ou
après relevé), par l'API Gmail et IMAP, avec un plan qui passe par mailbox-integration-reviewer.
- Verifier : `n=0; for t in a_purged_test_removes_its_messages_from_the_panel_mailboxes erasure_removes_the_messages_from_the_panel_mailboxes; do grep -rqE --include='*Test.php' "^[[:space:]]*(public[[:space:]]+)?function test_${t}\(" tests/ && n=$((n+1)); done; echo $n` (moins de 2 = ouvert)

## T-106 [NORMAL][rgpd] `gdpr:erase` ignore les alias de l'adresse hors quotas

`gdpr:erase` efface les quotas sous l'adresse exacte et sous `EmailHelper::normalize()` (sans
+étiquette, sans les points Gmail), mais les tests, vérifications, appareils de confiance,
préférences et consentements seulement sous l'adresse exacte en minuscules, alors que les tests sont
enregistrés telle que saisie. Une personne qui a testé avec `jean.dupont+promo@gmail.com` et
`jeandupont@gmail.com` puis demande l'effacement de `jean.dupont@gmail.com` garde ses tests
(résultats compris), vérifications, appareils, préférences et consentements sous les deux autres
formes, ainsi que la fiche HubSpot créée sous chacune (`HubSpotLeadService` cherche et crée la fiche
sous l'adresse telle que saisie, une par adresse pour un webmail, sans limite de conservation) et
les identifiants MS-… de leurs tests pour l'étape Slack ; la commande n'en dit rien. Signalé par
gdpr-compliance-reviewer (revues de b54b47f et 91dff0c, gdpr-compliance-reviewer et
business-rules-scope-reviewer). Piste : lister (ou effacer, sur décision de l'utilisateur) les
valeurs de `visitor_email` / `email` dont `normalize()` égale l'adresse normalisée, avec leurs
fiches HubSpot et les identifiants MS-… de leurs tests ; une fois les tests d'un alias purgés, seuls
un consentement, un appareil de confiance (30 jours après la vérification), les préférences qu'il
garde, une vérification de `email_verifications` (purgée par la première passe de 02:00 où elle a
plus d'un jour, jusqu'à 48 h), une charge de `jobs` (2,6 h d'essais) ou de `failed_jobs` (7 à 8
jours) le retrouvent encore en base ; au-delà, la commande dit alors de chercher les alias à la main
dans HubSpot et dans le canal des alertes. Ce qui compte comme alias dépend des options de
normalisation, qu'un admin peut changer (`FilterRule::getNormalizationOptions`) : des quotas
enregistrés sous d'anciennes options ont une autre clé normalisée, que la commande manque
aujourd'hui ; lister aussi chaque normalisation possible de l'adresse (avec et sans +étiquette, avec
et sans les points Gmail, gmail.com et googlemail.com l'un pour l'autre, `normalize()` gardant le
domaine saisi, et la liste `gmail_domains` modifiable). Pour un domaine professionnel, un alias n'a
pas toujours sa propre fiche : il prend celle du domaine si elle existe ; si c'est l'alias qui l'a
créée, `gdpr:erase` de l'adresse principale, rattachée à elle par `hubspot_domain_contact_id`, la
présente comme « fiche d'un autre testeur du domaine », à ne pas supprimer, alors qu'elle porte
l'alias et les données de la personne ; dans l'autre ordre, les tests de l'alias sont détachés et
comptés comme « tests de collègues » ; et l'étape Slack de la commande dit que la note « added to
the existing contact for » marque un collègue, alors qu'elle marque aussi les alertes d'un alias de
l'adresse ; la commande ne doit marquer ni la fiche, ni les tests, ni ces alertes comme d'un autre
testeur. Le test `reaches_the_aliases_of_the_address` couvre chacune des tables citées (tests,
vérifications, appareils, préférences, consentements, charges de `jobs` et `failed_jobs`, ces
dernières après T-104 et sous sa règle : retrait du consentement avant de supprimer la charge).
- Verifier : `n=0; for t in reaches_the_aliases_of_the_address reaches_the_gmail_and_googlemail_forms_of_the_address does_not_count_alias_tests_as_colleague_tests lists_the_hubspot_contacts_of_the_aliases lists_the_test_ids_of_the_aliases_for_slack says_how_to_find_aliases_whose_tests_are_purged reaches_the_aliases_under_former_normalization_options does_not_label_an_alias_contact_as_another_tester does_not_present_alias_alerts_as_colleague_alerts_in_the_slack_step; do grep -rqE --include='*Test.php' "^[[:space:]]*(public[[:space:]]+)?function test_erasure_${t}\(" tests/ && n=$((n+1)); done; echo $n` (moins de 9 = ouvert)

## T-108 [NORMAL][outillage] Le pre-push ne vérifie pas la cible d'un statut `fixed:<sha>`

`.githooks/pre-push` (bloc du registre de revue) ne regarde que si chaque constat bloquant a un
statut ; il ne vérifie pas que le commit d'un `fixed:<sha>` existe encore et descend du commit revu,
ce que `scripts/review-registry.sh handle` vérifie à l'écriture. Après une réécriture d'historique
qui supprimerait un commit de correction, un HIGH resterait « corrigé » par un commit absent et le
push passerait. Rapporté par laravel-security-reviewer le 2026-12-14 (revue de 362ce88), après la
réécriture de T-107 ; vérifié : les 4 statuts de 6b79496 qui visaient un commit supprimé ont été
repointés à la main sur 4303e48.
- Verifier (affiche 0 = ouvert) :
  `grep -cE 'ltrimstr\("fixed:"\)|startswith\("fixed:"\)|\$\{[a-z_]+#fixed:\}' .githooks/pre-push`

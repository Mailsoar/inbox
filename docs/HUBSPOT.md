# HubSpot : synchronisation des leads

Ce que l'application écrit dans HubSpot, quand, et sur quelle fiche. Code :
`app/Services/SpamAlertService.php` (`syncHubSpot`) et `app/Services/HubSpotLeadService.php`.

## Quand

Uniquement quand un test terminé déclenche l'alerte spam (taux de spam au-dessus du seuil de
`mailsoar.spam_alert`), depuis `SendSpamAlertJob` (file `alerts`, 3 essais). Un test sans alerte
n'écrit rien dans HubSpot. La base légale est l'intérêt légitime ; le consentement marketing, lu dans
`marketing_consents`, n'est transmis que pour la fiche du testeur lui-même. La synchro a lieu une
seule fois par test : l'id de la fiche est gardé sur le test (`hubspot_contact_id` ou
`hubspot_domain_contact_id`), et un nouvel essai du job ne rappelle pas HubSpot, sauf si aucun id
n'a été écrit, par exemple : verrou occupé, erreur avant la synchro (liste des webmails, analyse du
test, magasin du verrou), synchro en échec, ou id non enregistré (ci-dessous).

Un échec HubSpot n'empêche jamais l'alerte Slack. Un échec dans la synchro sous verrou (HubSpot, ou
la base de données) fait partir l'alerte avec « HubSpot sync failed: add the lead manually », sans
nouvel essai du job dû à cet échec : HubSpot a pu appliquer une écriture dont la réponse s'est
perdue, et un essai de plus compterait alors deux fois l'alerte dans `mailsoar_test_alert_count`.
Mais si l'envoi Slack échoue ensuite (ou une lecture de la base qui le précède) avant le dernier
essai, le job est retenté et, faute d'id, resynchronise : même double compte (double panne, T-097).
Seuls un verrou occupé (ci-dessous) et une erreur avant la synchro (liste des webmails, analyse du
test, magasin du verrou) font retenter le job de lui-même, sans risque, rien n'étant encore écrit.
Le journal de l'échec (`[SpamAlert] Synchronisation HubSpot en échec`) ne garde que la classe de
l'exception et le statut HTTP, jamais son message : celui d'un échec de connexion finit par l'URL de
la recherche, donc par l'adresse du testeur.

Si seule l'écriture de l'id sur le test échoue, la fiche est quand même annoncée (une saisie
manuelle la doublerait) et l'échec journalisé (`[SpamAlert] Fiche HubSpot synchronisée, lien local
non écrit`, avec le test, l'id de la fiche et la colonne). Sans ce lien, un nouvel essai du job
(message Slack en échec) resynchronise et compte l'alerte une seconde fois, le collègue suivant du
domaine crée une seconde fiche, et `gdpr:erase` ne liste pas une fiche de domaine ainsi rattachée.
Réparation : écrire l'id journalisé dans la colonne du test. Cas de double panne (base puis Slack),
suivi en T-097.

## Quelle fiche (T-067)

Une fiche par **domaine professionnel**, une par adresse pour un **webmail**. Le domaine
professionnel est celui de l'adresse du testeur, ramené au domaine enregistrable
(`EmailHelper::businessDomain`) : `bob@mail.acme.com` et `Alice@ACME.com` donnent `acme.com`. Les
webmails et les tenants partagés (lignes b2c de `email_providers`, `mailsoar.free_email_domains`,
`FREE_EMAIL_DOMAINS`) n'ont pas de domaine professionnel. Ce n'est pas le domaine d'envoi du test.

Pour un testeur alerté, dans cet ordre :

1. **Il a sa fiche** (recherche par adresse dans HubSpot) : elle est mise à jour en entier, comme
   avant T-067. L'id va dans `tests.hubspot_contact_id`.
2. **Sinon, un collègue du domaine a une fiche connue** (`Test::hubspotContactIdForDomain` : un test
   encore en base, du même domaine professionnel, qui porte un id de fiche) : seuls les chiffres du
   test y sont écrits (voir plus bas). L'id va dans `tests.hubspot_domain_contact_id`. Aucune fiche
   n'est créée, donc aucun workflow HubSpot déclenché par la création d'un contact ne repart. Si
   cette fiche n'existe plus dans HubSpot (404), on passe au point 3. Plusieurs fiches connues pour
   un domaine (deux collègues qui avaient chacun la leur) : celle du test le plus récent (plus grand
   id) l'emporte.
3. **Sinon**, une fiche est créée pour le testeur (`tests.hubspot_contact_id`).

Toute la synchro (points 1 à 3) se fait sous un verrou (`Cache::lock`, 90 s, la durée du job ;
attente 3 s) : par domaine pour un domaine professionnel avec Public Suffix List (deux collègues
alertés en même temps ne créent pas deux fiches), par adresse sinon (webmail, ou pas de liste).
Verrou occupé : le job est retenté (après 60 s, puis 300 s) ; au dernier essai, ou lancée à la main
par `alerts:spam`, l'alerte part avec la note de saisie manuelle. Le job vérifie que son test existe
encore à la réservation, sous le verrou avant d'écrire dans HubSpot, puis juste avant le message
Slack : effacé entre-temps par `gdpr:erase`, il s'arrête sans rien écrire de plus dans HubSpot ni
poster dans Slack (issue `erased`) ; une synchro faite avant l'effacement est listée par la commande.
Un effacement validé après ce dernier contrôle (sa transaction encore ouverte, ou le message en cours
d'envoi) laisse partir le message, jusqu'à `SpamAlertService::SLACK_TIMEOUT_SECONDS` (10 s) après la
fin de la commande : l'étape « Alertes Slack éventuelles », affichée à la fin de `gdpr:erase`
(effacement validé ou simulation), donne à chercher dans le canal les identifiants `MS-…` des tests
de l'adresse et l'adresse masquée que montrent les alertes (`a***@domaine`, casse ignorée). Cette
adresse masquée retrouve aussi les alertes de tests déjà purgés, et celles d'autres testeurs de même
initiale. Ne sont à effacer que :
- les alertes dont le test est listé par la commande, ou relevé dans l'historique de
  `mailsoar_test_report_url` d'une fiche à effacer, que la commande dit de lire avant d'effacer la
  fiche : cette propriété n'est écrite que sur la fiche du testeur lui-même, et liste donc ses alertes
  synchronisées sur sa propre fiche, tests purgés compris (pas celles rattachées à la fiche d'un
  collègue, ni, en général, celles dont la synchro a échoué, ni les alertes forcées ou envoyées sans
  HubSpot configuré) ;
- les alertes dont le bouton « HubSpot contact » mène à une fiche à effacer, sauf celles qui portent
  la note « added to the existing contact for … » (`SpamAlertService::DOMAIN_CONTACT_NOTE`, libellé
  figé tant que Slack garde des alertes qui le portent ; à un nouvel essai, elle suit la colonne
  `hubspot_domain_contact_id` et nomme le domaine de rattachement, ou, si l'adresse n'est plus sur
  un domaine professionnel, le domaine enregistrable de l'adresse ; « its domain » si la Public
  Suffix List manque à ce moment) : un collègue du domaine rattaché à cette fiche a le même bouton,
  la même adresse masquée s'il a la même initiale, et souvent le même domaine d'envoi.

Les autres ne se départagent pas sûrement : le domaine d'envoi (la commande liste ceux des tests
encore présents, sans caractères de contrôle ni de mise en forme) n'est qu'un indice, qui ne sépare
que des organisations différentes ; l'historique de `mailsoar_test_sending_domain` mêle ceux des
collègues rattachés. Elles restent dans Slack (décision de l'utilisateur du 2026-12-14) : elles
gardent tout le message d'alerte : l'adresse masquée, le domaine d'envoi, la date du message Slack,
le départ du test en relatif (« started … ago ») et son identifiant `MS-…` (ses liens vers l'admin
et le rapport ne mènent plus à rien après la purge), son statut, le taux et le placement, le détail
par fournisseur, les résultats SPF/DKIM/DMARC, le score, la langue, le consentement (Yes/No) au
moment de l'alerte, la note HubSpot (propriétaire, domaine de la fiche d'un collègue, échec de la
synchro, ou reprise d'un job déjà synchronisé) et, quand la synchro a réussi, le bouton « HubSpot
contact », qui pour une alerte rattachée mène à la fiche, gardée, du collègue, dont l'historique
garde les chiffres de ce test ; les effacer dans le doute retirerait celles d'autres testeurs de
même initiale et de même domaine d'adresse, dont certaines n'ont aucune copie dans HubSpot. La
commande dit aussi de chercher de nouveau une minute plus tard. Sa ligne Slack est échappée : un
domaine d'envoi venu du `d=` d'une signature DKIM peut contenir `<`.

**Limite : une adresse non vérifiée peut devenir la fiche du domaine.** `POST /test` ne vérifie pas
que le visiteur possède l'adresse saisie. La fiche, créée ou déjà existante dans HubSpot, d'une adresse
non vérifiée (inventée, mal tapée comme `jonh@acme.com`, ou celle d'un tiers) devient la fiche du
domaine dès que son test est le plus récent à en référencer une : elle reçoit les alertes des
collègues sans fiche jusqu'à ce qu'un test plus récent du domaine en référence une autre, et l'adresse
peut la reprendre à chacune de ses alertes. Ne retenir comme fiche du domaine que celle d'une adresse
vérifiée (ne pas seulement limiter les créations, qui laisserait passer la fiche existante d'un tiers)
est une décision métier ouverte (T-076).

**Sans Public Suffix List** (`storage/app/psl/public_suffix_list.dat`, absente en dev au
2026-12-14, T-077), aucun regroupement : chaque adresse garde sa fiche. Le repli à libellés
réunirait des organisations sans rapport (tous les `*.gouv.fr`).

**Limite : la rétention des tests.** La fiche du domaine n'est retrouvée qu'à travers les tests
encore en base (`mailsoar.test_retention_days`, `TEST_RETENTION_DAYS` : 7 par défaut, comme dans
`.env.example` et le `.env` du dev ; 90 dans la config en cache de la production, relevée en lecture
seule le 2026-12-10, à revérifier avant de s'y fier). Un domaine qui revient après la purge de tous
ses tests obtient une nouvelle fiche.

## Propriétés écrites

| Propriété | Fiche du testeur | Fiche du domaine (collègue) |
|---|---|---|
| `mailsoar_test_spam_rate`, `mailsoar_test_score`, `mailsoar_test_sending_domain` | dernier test en alerte | dernier test en alerte |
| `mailsoar_test_alerted_at` | date de la dernière alerte | date de la dernière alerte |
| `mailsoar_test_alert_count` | +1 | +1 |
| `mailsoar_test_report_url`, `mailsoar_test_admin_url`, `mailsoar_test_language` | oui | jamais |
| `source`, `lead_source__drilldown_contact_level`, `hubspot_owner_id`, `hs_lead_status`, `hs_language` | si vides | jamais |
| `lifecyclestage` (`lead`, sans jamais reculer), `mailsoar_test_user` | oui | jamais |
| `mailsoar_marketing_consent`, `mailsoar_marketing_consent_at`, `mailsoar_marketing_consent_source`, `mailsoar_marketing_consent_text`, base légale | depuis `marketing_consents` | jamais |
| `email` | à la création | jamais |

Sur la fiche du domaine, `mailsoar_test_alert_count` et `mailsoar_test_alerted_at` comptent donc les
alertes **de toutes les adresses rattachées à la fiche**, pas celles de la seule personne de la fiche.
Les chiffres (taux, score, domaine d'envoi) sont ceux de la dernière alerte rattachée, d'où qu'elle
vienne, alors que les liens (rapport, admin) et la langue restent ceux du dernier test en alerte de la personne
de la fiche : chiffres et liens peuvent décrire deux tests différents.
L'adresse du collègue n'est écrite nulle part dans HubSpot, ni dans Slack, ni dans les journaux
(seuls l'identifiant du test, le domaine et l'id de fiche y paraissent). La note Slack dit
« HubSpot: added to the existing contact for acme.com, owned by Pierre » (le propriétaire, s'il est
l'un de ceux qu'on attribue ; sans lui à la reprise d'un job déjà rattaché). Sur la fiche propre de
l'adresse, elle dit « HubSpot: new lead assigned to <propriétaire> » (fiche créée ; « to its owner »
si aucun propriétaire n'est configuré, hors production), « HubSpot: existing contact, owned by
<propriétaire> » (fiche existante d'un propriétaire qu'on attribue) ou « HubSpot: existing contact
updated » (fiche existante d'un autre propriétaire, ou sans propriétaire) ; à la reprise d'un job
d'alerte dont la synchro HubSpot avait déjà abouti, « HubSpot: contact already synced on a previous
attempt ».

Le propriétaire d'une fiche créée suit la langue du test (`services.hubspot.lead_owners` : `fr` ou
`en`) ; depuis 9db698a cette langue est celle de la page du formulaire.

## Effacement (`gdpr:erase`)

La commande liste la fiche propre de l'adresse comme « Fiche HubSpot à effacer à la main ». Une fiche
de domaine (`hubspot_domain_contact_id`) est celle d'un autre testeur : elle est listée à part, avec
la consigne de ne pas la supprimer. De l'adresse effacée, elle porte les incréments de
`mailsoar_test_alert_count` et, dans l'historique des propriétés `mailsoar_test_spam_rate`,
`mailsoar_test_score`, `mailsoar_test_sending_domain` et `mailsoar_test_alerted_at`, les chiffres de
ses alertes (la valeur courante si la sienne est la plus récente). Vider une propriété n'efface pas
son historique dans HubSpot : si le domaine d'envoi désigne la personne (`jean-dupont.fr`), la méthode
pour effacer cet historique reste à établir avec l'équipe (T-091) ; ne jamais supprimer la fiche du
collègue pour autant.

Quand l'adresse effacée possède elle-même une fiche, les tests des collègues qui y sont rattachés en
sont détachés (`hubspot_domain_contact_id` vidé, dans la transaction de l'effacement ; compté, sans
rien toucher, en `--dry-run`) : le regroupement n'écrit plus sur la fiche d'une personne effacée. La
commande (hors `--dry-run`) tient pour cela le verrou HubSpot des alertes, celui du domaine ou, sans
domaine regroupé, celui de l'adresse (`SpamAlertService::hubspotLockScope`) : une alerte en cours de
synchronisation a pu lire la fiche et la rattacherait juste après, et une alerte de l'adresse elle-même
recréerait sa fiche ; si le verrou est pris plus de 3 s, la commande s'arrête sans rien effacer, à
relancer deux minutes plus tard (le verrou dure au plus 90 s). Une erreur de base de données n'est
rapportée que par son code SQLSTATE (le message porterait l'adresse) : avant la validation, rien
n'est effacé (transaction annulée) ; après, seul le détachement des collègues d'une fiche trouvée
par HubSpot a pu échouer, la fiche de domaine est listée quand même, et la commande dit de relancer
(sans risque). Après un comptage ou un détachement en échec, le nombre de tests de collègues est
affiché « inconnu ». Une fiche de domaine dont le lien n'a pas pu être écrit sur le test (journal
`lien local non écrit`, colonne `hubspot_domain_contact_id`) n'est pas listée : avant d'effacer les
alertes des `MS-…` affichés, lire leur bouton « HubSpot contact » (note « added to the existing contact
for … »), ou à défaut chercher ces `MS-…` dans les journaux (sept jours), et traiter la fiche nommée
comme une fiche de domaine listée (ne pas la supprimer ; T-091 pour son historique). Une fiche que
seul HubSpot connaît (tests déjà purgés) ne se trouve que si HubSpot répond : sinon, relancer la
commande plus tard, sans risque. Ensuite, la prochaine alerte d'un collègue sans fiche crée une
nouvelle fiche (nouveau lead, workflow de création), à moins qu'un autre test du domaine en référence
une ; et le job d'alerte d'un collègue détaché qui attendait sa reprise (Slack en échec) resynchronise
le test : il rattache l'alerte à une autre fiche, ou en crée une (nouveau lead), la fiche effacée
l'ayant déjà comptée.

## À faire côté HubSpot

- **Libellés** : `mailsoar_test_alert_count` et `mailsoar_test_alerted_at` doivent dire « alertes
  rattachées à cette fiche » (toutes adresses du domaine), pas « alertes de ce contact » ;
  `mailsoar_test_spam_rate`, `mailsoar_test_score` et `mailsoar_test_sending_domain`, « dernier test
  en alerte rattaché à cette fiche » ; `mailsoar_test_report_url` et `mailsoar_test_admin_url`,
  « dernier test en alerte de la personne de la fiche ».
- **Workflows et e-mails** : aucune réinscription sur les propriétés `mailsoar_test_*`, aucune
  personnalisation d'e-mail avec elles. Sur une fiche de domaine, elles décrivent le test d'un
  collègue : les citer à la personne de la fiche lui révélerait ce test.
- **Politique de confidentialité** : une phrase dit que les résultats du test d'une adresse
  professionnelle peuvent être ajoutés à la fiche d'une autre personne de la même organisation,
  consultée par l'équipe commerciale.
- **Collecte des formulaires** : le script HubSpot chargé par GTM collecte le formulaire de test
  (`#test-form`) et crée un contact à chaque envoi, hors de ce code. Tant que cette collecte reste
  active, le regroupement par domaine ne vaut que pour les fiches créées par l'application. L'équipe
  devait la couper dans HubSpot avant le déploiement de T-067, qui a eu lieu le 2026-12-14 sans
  elle : à faire (T-087, étape 1).

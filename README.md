# Inbox by MailSoar

Application de test de placement d'emails permettant de vérifier où arrivent vos emails : Inbox, Spam ou Promotions.

## Fonctionnalités

### Publiques
- 🎯 **Test de placement** : Vérifiez où arrivent vos emails (inbox, spam, promotions)
- 📊 **Analyse complète** : SPF, DKIM, DMARC, détection anti-spam
- 🌍 **Multilingue** : Interface en Français et Anglais
- 📧 **Multi-providers** : Gmail, Outlook, Yahoo et autres
- 🔒 **Sécurité** : Vérification par email, rate limiting
- 📅 **Call to Action Calendly** : Intégration pour réserver des consultations d'experts
- 💬 **Support expert** : Bouton flottant pour parler à un expert en délivrabilité

### Administration
- 📈 **Dashboard complet** : Statistiques et monitoring en temps réel
- 👥 **Gestion des comptes email** : OAuth2 et IMAP
- 📊 **Métriques historiques** : Conservation et analyse des données
- 🔔 **Alertes automatiques** : Notifications en cas de problème
- 🗄️ **Archivage automatique** : Gestion intelligente de l'espace

## Technologies

- **Backend** : Laravel 10, PHP 8.1+ (8.5 sur les serveurs)
- **Base de données** : PostgreSQL
- **Frontend** : Blade + Tailwind (pages publiques), Bootstrap 5 et Chart.js (admin)
- **Email** : IMAP, OAuth2 (Gmail, Outlook)
- **Authentification** : Google OAuth pour admin
- **Cache & Session** : fichiers (`file`)
- **Queue** : Database driver pour jobs asynchrones

## Installation

### Prérequis

- PHP 8.2+ (8.5 sur les serveurs)
- PostgreSQL (client `psql` installé : la première migration charge le schéma avec)
- Composer
- Node.js & NPM (optionnel, pour recompiler les assets)

### Installation locale

1. **Cloner le repository**
```bash
git clone [repository-url]
cd mailsoar-app
```

2. **Installer les dépendances**
```bash
composer install
```

3. **Configuration**
```bash
cp .env.example .env
php artisan key:generate
```

4. **Configurer la base de données dans `.env`**
```env
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=inbox
DB_USERNAME=inbox
DB_PASSWORD=your_password
```

5. **Migrations et seeders**
```bash
php artisan migrate
php artisan db:seed
```

Sur une base vide, `migrate` charge d'abord le schéma `database/schema/pgsql-schema.sql`, puis
joue les migrations plus récentes que lui.

`db:seed` installe les données de référence relevées en production le 2026-12-04
(`database/seeders/data/` : 18 fournisseurs, 12 systèmes anti-spam, 33 règles de filtrage). Il ne
crée que les lignes absentes et peut être relancé sans écraser un réglage modifié dans l'admin ;
une ligne supprimée ou renommée dans l'admin est en revanche recréée.

6. **Permissions**
```bash
chmod -R 775 storage bootstrap/cache
```

7. **Lancer le serveur**
```bash
php artisan serve
```

8. **Tests**

Les tests tournent sur une base séparée, `inbox_testing` (imposée par `phpunit.xml`), qu'il faut
créer une fois avec le même utilisateur que la base principale. Ils refusent de tourner si la
configuration est en cache (`bootstrap/cache/config.php`) : lancer `php artisan config:clear`.
```bash
createdb inbox_testing
php artisan test
```

## Configuration

### Variables d'environnement clés

```env
# Application
APP_NAME="Inbox by MailSoar"
APP_URL=https://inbox.mailsoar.com

# Limites et rétention
RATE_LIMIT_PER_EMAIL=50        # Tests par jour par email (défaut du code ; production : 10)
RATE_LIMIT_PER_IP=100          # Tests par jour par IP (défaut du code ; production : 20)
RATE_LIMIT_PER_DOMAIN=20       # Tests par jour par domaine professionnel (webmails exemptés)
# FREE_EMAIL_DOMAINS=a.net,b.org # Webmails à exempter en plus de config/mailsoar.php
TEST_RETENTION_DAYS=7          # Jours avant suppression des tests
EMAIL_CHECK_TIMEOUT_MINUTES=30 # Timeout pour la réception des emails

# Connexion admin (Google OAuth) : compte Google Workspace (claim hd) d'un domaine admis, adresse vérifiée
GOOGLE_CLIENT_ID=
GOOGLE_CLIENT_SECRET=
GOOGLE_ALLOWED_DOMAINS=example.com       # domaines admis, séparés par des virgules
GOOGLE_ALLOWED_EMAILS=admin@example.com  # super-admins système : rôle super_admin, réactivés à chaque connexion

# reCAPTCHA v3 (formulaires publics) : les DEUX clés ou aucune (une seule = toute demande refusée).
# Configuré, un jeton valide est exigé pour créer un test et demander un code « mes tests » ;
# Google injoignable = refus.
RECAPTCHA_SITE_KEY=
RECAPTCHA_SECRET_KEY=

# OAuth Microsoft (Comptes email)
MICROSOFT_CLIENT_ID=
MICROSOFT_CLIENT_SECRET=

# Lien « Parler à un expert » sous les résultats
# MAILSOAR_EXPERT_URL=https://calendly.com/votre-agenda   # absente = agenda de production
```

La liste complète des clés lues (HubSpot, Slack, Microsoft, révélation des résultats, iframe
`/standalone`…) est dans `.env.example`. Hors production, renseigner `GMAIL_REDIRECT_URI`,
`SLACK_ALERTS_CHANNEL_ID`, `HUBSPOT_PORTAL_ID` et `HUBSPOT_LEAD_OWNER_FR`/`_EN` : leurs défauts en dur
visent la production. Une clé présente mais vide remplace le défaut par une chaîne vide.

Synchro HubSpot (quand, sur quelle fiche, quelles propriétés) : `docs/HUBSPOT.md`. Le regroupement
d'une fiche par domaine professionnel suppose la Public Suffix List dans
`storage/app/psl/public_suffix_list.dat` ; sans elle, chaque adresse garde sa fiche.

Un admin désactivé dans le panel ne peut plus se reconnecter et perd sa session en cours ; seul un
super-admin de `GOOGLE_ALLOWED_EMAILS` est réactivé à la connexion.

## Commandes Artisan

### Traitement des emails
```bash
# Relever les boîtes des tests en cours (une passe ; le démon emails:watch le fait en continu)
php artisan emails:process-optimized

# Rafraîchir les tokens OAuth
php artisan oauth:refresh-tokens

# Vérifier les connexions
php artisan email:check-connections
```

### Démon
```bash
# Relevé des boîtes et files de jobs (email-addresses, domain-analysis, alerts) ; à faire tourner
# en continu (Forge : processus de fond). Les alertes Slack et les retraits de consentement HubSpot
# passent par la file alerts ; le planificateur la vide aussi toutes les 10 minutes en secours.
php artisan emails:watch
```

### Maintenance
```bash
# Supprimer les tests expirés et purger les données personnelles expirées
php artisan tests:clean [--dry-run] [--force]

# Effacer les tests, vérifications, appareils de confiance, préférences, consentements et quotas
# d'une adresse (droit à l'effacement ; l'adresse reste dans les jobs en file ou en échec, les
# sessions, les journaux, les résultats d'autres visiteurs qui la contiennent et les boîtes du
# panel : détail dans le docblock de `GdprEraseCommand`, T-104, T-105) ; donne le lien HubSpot à
# effacer, et liste à part, à ne pas supprimer, la fiche d'un collègue du domaine
# (docs/HUBSPOT.md) ; prend le verrou HubSpot des alertes de l'adresse ou de son domaine (échoue
# sans rien effacer si une alerte l'occupe : relancer) ; termine par l'étape Slack : identifiants
# MS-… des tests et adresse masquée à chercher dans le canal des alertes, une alerte en cours
# pouvant arriver jusqu'à 10 s après ; les alertes qu'elle ne permet pas d'attribuer restent dans
# Slack (décision du 2026-12-14)
php artisan gdpr:erase personne@example.com [--dry-run]

# Archiver les métriques
php artisan metrics:archive [--date=YYYY-MM-DD]

# Nettoyer les métriques
php artisan metrics:clean [--days=30]

# Supprimer les entrées expirées du cache fichier (corps de messages IMAP jamais relus)
php artisan cache:prune-files
```

## Planification (Cron)

Ajouter au crontab :
```bash
* * * * * cd /path-to-app && php artisan schedule:run >> /dev/null 2>&1
```

Le scheduler gère automatiquement :
- **Toutes les 5 min** : relevé des emails et files `email-addresses`, `domain-analysis` et `alerts`
  (secours du démon `emails:watch`)
- **Toutes les 20 min** : vérification des connexions (production seulement)
- **Toutes les 30 min** : rafraîchissement des jetons OAuth (production seulement)
- **Toutes les heures** : réparation des comptes Microsoft (production seulement)
- **9h30 (heure de Paris)** : retest des boîtes désactivées par la vérification
  (`email:retest-disabled`, production seulement)
- **2h00** : suppression des tests expirés et purge des données personnelles expirées, dont les
  consentements marketing sans activité depuis 3 ans
- **3h00** : nettoyage des métriques
- **3h30** : purge des jobs en échec de plus de 7 jours (`queue:prune-failed --hours=168`)
- **4h00** : purge des entrées expirées du cache fichier (`cache:prune-files`)
- **23h55** : archivage des métriques du jour

Les quatre tâches « production seulement » se connectent aux boîtes du panel ; le dev
(`APP_ENV=local`) relie les mêmes boîtes et ne les lance pas (`->environments(['production'])`),
pour ne pas doubler les connexions comptées par les fournisseurs. Voir `docs/CRON_SETUP.md`.

## Intégrations externes

### Calendly
L'application intègre Calendly pour permettre aux utilisateurs de réserver des consultations avec des experts en délivrabilité :

- **CTA principal** : Carte visible dans les résultats de test
- **Bouton flottant** : "Talk to an expert" accessible sur toutes les pages
- **Préremplissage** :
  - Email du testeur, seulement pour le propriétaire du test (la session qui l'a créé, ou « mes
    tests » vérifié pour cette adresse) : la page publique /MS-XXXXXX ne l'expose pas à un lecteur
  - Lien direct vers les résultats du test

Configuration : URL dans `config/mailsoar.php` (`expert_booking_url`), script dans
`resources/views/test/track.blade.php`.

## Structure du projet

```
app/
├── Console/Commands/      # Commandes artisan personnalisées
├── Http/Controllers/      # Contrôleurs (public et admin)
├── Models/               # Modèles Eloquent
├── Services/             # Services métier
│   ├── TestService.php
│   ├── OptimizedEmailCheckService.php
│   └── EmailServices/    # Relevé par fournisseur (Gmail, Outlook, Yahoo, IMAP générique)
└── Mail/                 # Classes Mail

database/
├── migrations/           # Migrations de base de données
└── seeders/             # Seeders (providers, antispam, etc.)

resources/
├── views/               # Templates Blade
│   ├── test/           # Pages publiques
│   ├── admin/          # Pages admin
│   └── layouts/        # Layouts
└── lang/               # Traductions
    ├── fr/             # Français
    └── en/             # Anglais

routes/
├── web.php             # Routes publiques
└── admin.php           # Routes admin (protégées)
```

## Sécurité

- Protection CSRF sur tous les formulaires ; reCAPTCHA obligatoire quand il est configuré.
- Quotas quotidiens de tests par adresse normalisée (alias `+` et points Gmail compris), par IP et
  par domaine professionnel (domaine enregistrable de l'adresse : a@acme.com et b@mail.acme.com
  comptent ensemble), contrôlés avant toute résolution DNS ; codes « mes tests » limités par adresse
  et IP, et par adresse toutes IP confondues.
- Quota par domaine : les webmails (lignes b2c d'`email_providers`, `mailsoar.free_email_domains`,
  `FREE_EMAIL_DOMAINS`) et les tenants partagés (`onmicrosoft.com`) en sont exemptés. Limites
  acceptées : une adresse inventée sur un webmail ou sur un domaine sans MX n'est freinée que par les
  quotas par adresse et par IP et par reCAPTCHA (T-069, T-076) ; un sous-domaine de la section privée
  de la Public Suffix List (x.github.io) compte comme un domaine ; n'importe qui peut épuiser le quota
  d'un domaine jusqu'à minuit (risque accepté). La page « mes tests » affiche le quota restant le plus
  serré (restant / limite) et son périmètre (adresse, connexion ou domaine) ; quand c'est celui du
  domaine ou de l'IP, il reflète les tests du jour de toutes les adresses qui le partagent, visiteur
  compris, sans identité affichée, mais quand le domaine ou la connexion n'a qu'un autre utilisateur,
  il trahit l'activité de cette personne (choix du plan T-067). Le domaine devient le plus serré quand
  ses tests restants passent sous ceux de l'adresse et de l'IP (à égalité : l'adresse, puis l'IP) :
  avec 10/20/20 (adresse, IP, domaine), quand les autres adresses du domaine en ont lancé plus de 10 et
  que le domaine compte plus de tests du jour que la connexion du visiteur (un bureau derrière une
  seule IP voit la ligne de la connexion) ; avec une limite de domaine sous celle de l'adresse
  (défauts du code, 50/100/20), dès le premier test. Le refus de création dit aussi, sans vérifier
  l'adresse saisie, si le quota d'un domaine est épuisé ce jour-là. Sans Public Suffix List
  (`storage/app/psl`), le domaine est approché par ses derniers libellés : `gouv.fr` regroupe alors
  tous les ministères (T-077). Le quota est contrôlé avant la création et compté après, sans
  réservation : des créations parallèles peuvent le dépasser (T-084).
- Admin : connexion Google OAuth seule, compte Google Workspace d'un domaine autorisé
  (`GOOGLE_ALLOWED_DOMAINS`) à l'adresse vérifiée ; un compte désactivé reste refusé ; une
  première connexion donne le rôle `viewer`. Permissions par rôle, rôle super-admin réservé aux
  super-admins.
- Sessions en fichiers (`SESSION_DRIVER=file`), cookie `Secure` en production
  (`SESSION_SECURE_COOKIE=true`) ; sessions « mes tests » bornées dans le temps et régénérées.
- Supprimer un test supprime ses résultats (clé étrangère en cascade) ; seules les boîtes du panel
  sont en soft delete.
- Jetons OAuth des boîtes chiffrés en base, renouvelés avant expiration.

## État du projet

### ✅ Fonctionnalités complétées
- Système de test complet (création, traitement, résultats)
- OAuth2 Gmail et Outlook
- Interface multilingue FR/EN
- Dashboard admin avec statistiques
- Système d'archivage et historisation
- Rate limiting et sécurité
- Détection anti-spam
- Analyse SPF/DKIM/DMARC
- Intégration Calendly pour consultations experts
- Boutons flottants d'aide et navigation

### 🚀 Améliorations futures
- API REST pour intégrations
- Webhooks pour notifications
- Export des données (CSV/PDF)
- Tests A/B comparatifs
- Analyse prédictive avec ML

## Support

Pour toute question ou problème, contacter l'équipe MailSoar.

## License

Propriétaire - MailSoar © 2025. Tous droits réservés.

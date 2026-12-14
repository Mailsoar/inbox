# Configuration des Crons pour MailSoar

## Configuration Actuelle (Fonctionnelle)

Les serveurs sont gérés par Laravel Forge : le planificateur est une tâche planifiée Forge du site
(onglet « Scheduler »), lancée chaque minute :

```bash
php8.5 /home/forge/<site>/current/artisan schedule:run
```

## Points Importants

1. **Binaire PHP** : celui de la version du site (`php8.5`), en mode CLI
2. **Chemin** : `current/`, le lien que Forge fait pointer sur la release déployée

3. **Logs** : chaque tâche écrit dans son propre fichier de `storage/logs/` (`appendOutputTo` dans
   `app/Console/Kernel.php`). Rotation hors dépôt, par le logrotate que Forge installe pour le site
   (`/etc/logrotate.d/forge-*` : `storage/logs/*.log` chaque semaine ou au-delà de 100 Mo, deux
   générations compressées). Un fichier quotidien (`laravel-AAAA-MM-JJ.log`) n'est tourné qu'une fois :
   recréé vide, il ne l'est plus (`notifempty`), et sa copie `.gz` n'est jamais supprimée (T-090). Un
   nouveau serveur sans site Forge doit en prévoir une équivalente.
4. **Démon** : `php8.5 artisan emails:watch`, processus de fond Forge (Supervisor), répertoire
   `current/`. Sur le dev, pas de déploiement Forge (la production, elle, se déploie à chaque push
   sur `main` : `.claude/workflows.md`, « Production ») : après un changement de code, le redémarrer
   à la main, de préférence par un `kill -TERM` du seul processus, que Supervisor relance (il finit
   son relevé) ; l'API ou l'interface Forge arrêtent tout le groupe, workers compris, et coupent un
   job de plus de 60 s (voir `.claude/workflows.md`). Il relève les boîtes et draine les files
   `email-addresses`, `domain-analysis` et `alerts` (`WatchEmailsCommand::QUEUES`)

## Tâches Planifiées

Le scheduler Laravel (`app/Console/Kernel.php`) exécute :

Le relevé courant est fait par le démon `emails:watch` (processus de fond Forge) ; ces tâches sont
son filet de sécurité s'il est arrêté.

- **Toutes les 5 minutes** :
  - Traitement des emails (orchestrateur) : `emails:process-optimized`
  - Traitement des files du démon, alertes d'abord (`alerts`, `email-addresses`,
    `domain-analysis` : alertes Slack et retraits de consentement HubSpot, relevés, analyses de
    domaine ; `WatchEmailsCommand::FALLBACK_QUEUES`) : `emails:process-addresses --timeout=50`

- **Production seulement** (`->environments(['production'])`) : ces tâches se connectent aux
  boîtes du panel, que le dev relie aussi ; les lancer sur les deux doublerait les connexions.
  - toutes les 30 minutes : rafraîchissement des jetons OAuth (`oauth:refresh-tokens`) ;
  - toutes les 20 minutes : vérification des connexions (`email:check-connections`) ;
  - toutes les heures : réparation des comptes Microsoft (`microsoft:repair-accounts`) ;
  - chaque jour à 09:30 (Paris) : retest des boîtes désactivées par la vérification
    (`email:retest-disabled`), avec un message Slack à chaque réactivation ou abandon :
    - réactivées si elles répondent ;
    - abandonnées après 7 retests ratés d'affilée ;
    - abandonnées au lieu d'une 3e réactivation quand les 2 précédentes ont été suivies d'une
      nouvelle coupure en moins de 7 jours ;
    - une limitation du fournisseur met la boîte en pause sans compter comme un retest raté ;
      abandon après 30 limitations d'affilée. Une réponse qui parle d'identifiants
      refusés (« AUTHENTICATIONFAILED Too many login failures ») n'est pas une limitation : la
      vérification la compte comme un échec (une boîte à mot de passe est désactivée au 3e d'affilée,
      une boîte OAuth reste active et marquée en échec), le retest aussi ; les relevés mettent la
      boîte en pause, comme pour tout refus d'identifiants, sans empêcher la vérification de
      compter le refus d'une boîte à mot de passe.

    Une boîte désactivée à la main n'est jamais retestée : une réactivation par l'admin efface le
    motif de la désactivation automatique et remet les compteurs du retest à zéro ; une
    réactivation par le retest garde le compte des réactivations.

  Le dev tourne en `APP_ENV=local`, la production en `APP_ENV=production`. Sur le dev, un jeton OAuth
  n'est renouvelé que lorsqu'un test interroge la boîte, et l'état de connexion de l'admin n'est
  plus mis à jour ; un dev resté inutilisé environ 90 jours perd les jetons Microsoft (reconnecter
  la boîte).

- **Quotidien** :
  - 02h00 : Suppression des tests expirés et purge des données personnelles expirées, dont les
    consentements marketing sans activité depuis 3 ans (retirés compris ; un consentement encore
    actif est aussi retiré dans HubSpot)
  - 03h00 : Nettoyage des métriques
  - 03h30 : Purge des jobs en échec de plus de 7 jours (`queue:prune-failed --hours=168`) : ils
    gardent les données des jobs, dont l'adresse des retraits de consentement ; un retrait
    qui échoue 5 fois prévient le canal Slack technique pour être relancé avant la purge
  - 04h00 : Purge des entrées expirées du cache fichier (`cache:prune-files`)
  - 23h55 : Archivage des métriques

## Vérification

Pour vérifier que le cron fonctionne :

```bash
# Voir les logs du cron
tail -f storage/logs/email-processing-optimized.log storage/logs/email-queue-processing.log

# Voir les logs applicatifs (démon emails:watch, jobs ; canal daily)
tail -f storage/logs/laravel-$(date +%F).log

# Vérifier les tâches planifiées
php artisan schedule:list
```

## Dépannage

Si le cron ne fonctionne pas :

1. Vérifier que PHP est en mode CLI :
   ```bash
   php8.5 -r "echo PHP_SAPI . PHP_EOL;"
   # Doit afficher : cli
   ```

2. Tester manuellement :
   ```bash
   cd /home/forge/<site>/current
   php8.5 artisan schedule:list
   php8.5 artisan schedule:run
   ```

3. Vérifier les permissions :
   ```bash
   chmod -R 775 storage
   chmod -R 775 bootstrap/cache
   ```
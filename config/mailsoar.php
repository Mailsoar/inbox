<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Rate Limiting
    |--------------------------------------------------------------------------
    */
    'rate_limit_per_email' => env('RATE_LIMIT_PER_EMAIL', 50), // tests par jour et par adresse
    'rate_limit_per_ip' => env('RATE_LIMIT_PER_IP', 100), // tests par jour et par IP

    // Tests par jour et par domaine professionnel du testeur (T-067) : le domaine enregistrable de
    // l'adresse (Public Suffix List), donc a@acme.com et b@mail.acme.com comptent ensemble. Avec 20,
    // le 21e test du jour est refusé, quelle que soit l'adresse ; remise à zéro à minuit, comme les
    // deux autres quotas. Les webmails et les tenants partagés (ci-dessous) en sont exemptés : sur
    // eux, seuls les quotas par adresse et par IP jouent. Sens d'échec : un webmail oublié dans ces
    // listes fait partager 20 tests par jour à tous ses utilisateurs, et une seule fiche HubSpot (le
    // même domaine sert au regroupement des leads, docs/HUBSPOT.md) ; un domaine professionnel pris pour
    // un webmail perd seulement ce quota et ce regroupement.
    'rate_limit_per_domain' => env('RATE_LIMIT_PER_DOMAIN', 20),

    // Webmails sans ligne b2c dans email_providers (les domaines d'un fournisseur connu vont dans sa
    // ligne, éditable dans l'admin), et domaines dont chaque sous-domaine est un client différent
    // (onmicrosoft.com : tenants Microsoft 365, absent de la Public Suffix List). Exemptés du quota par
    // domaine (EmailHelper::businessDomain). Exception : aliceadsl.fr et numericable.fr, doublons voulus
    // de leurs lignes free et sfr (en fin de liste).
    'free_email_domains' => [
        'aol.com', 'aol.fr', 'aol.co.uk', 'aim.com', 'mail.com', 'email.com', 'usa.com', 'hushmail.com', 'fastmail.com',
        'fastmail.fm', 'hey.com', 'tutanota.com', 'tutanota.de', 'tuta.io', 'tuta.com', 'mailfence.com',
        'posteo.de', 'posteo.net', 'mailbox.org', 'disroot.org', 'yandex.ru', 'yandex.com', 'ya.ru',
        'mail.ru', 'inbox.ru', 'list.ru', 'bk.ru', 'qq.com', '163.com', '126.com', 'sina.com', 'naver.com',
        'daum.net', 'hanmail.net', 'rediffmail.com', 'att.net', 'comcast.net', 'verizon.net',
        'sbcglobal.net', 'bellsouth.net', 'cox.net', 'btinternet.com', 'sky.com', 'virginmedia.com',
        'ntlworld.com', 't-online.de', 'freenet.de', 'libero.it', 'virgilio.it', 'tiscali.it', 'alice.it',
        'seznam.cz', 'bbox.fr', 'arcor.de', 'ziggo.nl', 'kpnmail.nl', 'yahoo.co.jp',
        'telefonica.net', 'rambler.ru', 'ukr.net', 'wp.pl', 'o2.pl', 'interia.pl', 'onet.pl', 'telenet.be', 'skynet.be', 'bluewin.ch',
        'bigpond.com', 'shaw.ca', 'rogers.com', 'sympatico.ca', 'uol.com.br', 'bol.com.br', 'terra.com.br',
        'onmicrosoft.com',
        // Aussi dans les lignes free et sfr (migration 2026_12_14_090000) : doublon voulu, l'exemption
        // ne dépend ni du passage de la migration ni de l'existence de ces lignes
        'aliceadsl.fr', 'numericable.fr',
    ],
    // Ajouts sans déploiement : liste séparée par des virgules (FREE_EMAIL_DOMAINS=exemple.net,autre.org)
    'free_email_domains_extra' => env('FREE_EMAIL_DOMAINS', ''),

    /*
    |--------------------------------------------------------------------------
    | Test Configuration
    |--------------------------------------------------------------------------
    */
    // Borne aussi le regroupement HubSpot par domaine (T-067) : la fiche d'un domaine n'est retrouvée
    // qu'à travers ses tests encore en base ; passé ce délai, un nouveau testeur du domaine en crée une.
    'test_retention_days' => env('TEST_RETENTION_DAYS', 7),
    'email_check_timeout_minutes' => env('EMAIL_CHECK_TIMEOUT_MINUTES', 30),
    'default_test_size' => env('DEFAULT_TEST_SIZE', 25),
    // Page de suivi : on affiche les résultats dès que cette part des boîtes
    // a répondu, ou ce délai après le lancement du test (même sans email reçu).
    'results_reveal_ratio' => env('RESULTS_REVEAL_RATIO', 0.8),
    'results_reveal_delay_seconds' => env('RESULTS_REVEAL_DELAY_SECONDS', 120),

    // Destinataires des alertes de connexion des boîtes de test (séparés par des virgules)
    // ?: et non un défaut : une clé présente mais vide doit aussi retomber sur ADMIN_EMAIL
    'alert_emails' => env('ADMIN_ALERT_EMAILS') ?: env('ADMIN_EMAIL', ''),

    /*
    |--------------------------------------------------------------------------
    | Alerte Slack sur fort taux de spam
    |--------------------------------------------------------------------------
    | À la fin d'un test, si la part des emails reçus classés en spam atteint
    | le seuil, un message part dans le canal de suivi commercial.
    */
    'spam_alert' => [
        'enabled' => env('SPAM_ALERT_ENABLED', true),
        // En pourcentage des emails reçus ; l'alerte part à partir de ce seuil.
        'threshold' => env('SPAM_ALERT_THRESHOLD', 25),
        // Un nouveau test du même domaine dans ce délai répond dans le fil existant.
        'thread_days' => env('SPAM_ALERT_THREAD_DAYS', 7),
        // Domaines jamais signalés (tests internes), séparés par des virgules.
        'excluded_domains' => env('SPAM_ALERT_EXCLUDED_DOMAINS', 'mailsoar.com'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Email Providers
    |--------------------------------------------------------------------------
    */
    'providers' => [
        'gmail' => [
            'name' => 'Gmail',
            'auth_type' => 'oauth',
            'imap_host' => 'imap.gmail.com',
            'imap_port' => 993,
        ],
        'outlook' => [
            'name' => 'Outlook/Microsoft',
            'auth_type' => 'oauth',
            'imap_host' => 'outlook.office365.com',
            'imap_port' => 993,
        ],
        'yahoo' => [
            'name' => 'Yahoo',
            'auth_type' => 'password',
            'imap_host' => 'imap.mail.yahoo.com',
            'imap_port' => 993,
        ],
        'imap' => [
            'name' => 'IMAP (Autre)',
            'auth_type' => 'password',
            'imap_host' => null, // User must provide
            'imap_port' => 993,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Anti-spam Filters
    |--------------------------------------------------------------------------
    */
    'antispam_filters' => [
        'proofpoint' => 'Proofpoint',
        'vadesecure' => 'Vade Secure',
        'spamassassin' => 'SpamAssassin',
        'barracuda' => 'Barracuda',
        'mimecast' => 'Mimecast',
        'symantec' => 'Symantec',
        'trend_micro' => 'Trend Micro',
        'cisco' => 'Cisco IronPort',
        'sophos' => 'Sophos',
        'cloudmark' => 'Cloudmark',
        'rspamd' => 'Rspamd',
        'microsoft_defender' => 'Microsoft Defender',
    ],

    /*
    |--------------------------------------------------------------------------
    | Blacklists
    |--------------------------------------------------------------------------
    */
    'blacklists' => [
        'spamhaus' => [
            'name' => 'Spamhaus ZEN',
            'dns' => 'zen.spamhaus.org',
        ],
        'barracuda' => [
            'name' => 'Barracuda',
            'dns' => 'b.barracudacentral.org',
        ],
        'spamcop' => [
            'name' => 'SpamCop',
            'dns' => 'bl.spamcop.net',
        ],
        'sorbs' => [
            'name' => 'SORBS',
            'dns' => 'dnsbl.sorbs.net',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Folder Mappings
    |--------------------------------------------------------------------------
    */
    'default_folder_mappings' => [
        'gmail' => [
            'INBOX' => 'inbox',
            '[Gmail]/Spam' => 'spam',
            '[Gmail]/Promotions' => 'promotions',
            '[Gmail]/Updates' => 'updates',
            '[Gmail]/Forums' => 'forums',
        ],
        'outlook' => [
            'INBOX' => 'inbox',
            'Junk' => 'spam',
            'Clutter' => 'promotions',
        ],
        'yahoo' => [
            'INBOX' => 'inbox',
            'Bulk Mail' => 'spam',
        ],
        'default' => [
            'INBOX' => 'inbox',
            'Spam' => 'spam',
            'Junk' => 'spam',
        ],
    ],

    /*
     * Agenda « Parler à un expert délivrabilité » ouvert en popup sous les
     * résultats. Surchargeable par MAILSOAR_EXPERT_URL dans le .env.
     */
    'expert_booking_url' => env(
        'MAILSOAR_EXPERT_URL',
        'https://calendly.com/pierre-mailsoar/talk-expert-test-deliverability'
    ),

    /*
    |--------------------------------------------------------------------------
    | Version standalone (/standalone), intégrée en iframe sur mailsoar.com
    |--------------------------------------------------------------------------
    | Origines autorisées à afficher le test en iframe (CSP frame-ancestors),
    | séparées par des espaces.
    */
    'standalone' => [
        'frame_ancestors' => env(
            'STANDALONE_FRAME_ANCESTORS',
            'https://mailsoar.com https://www.mailsoar.com'
        ),
    ],
];

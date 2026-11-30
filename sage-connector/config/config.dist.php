<?php

/**
 * Configuration du connecteur Sage 100cloud -> Shopify (sens unique : prix + stock).
 *
 * 1. Copiez ce fichier en config/config.php
 * 2. Renseignez les valeurs ci-dessous
 * 3. Testez : php bin\sync.php check   puis   php bin\sync.php run --dry-run
 *
 * ⚠ config/config.php contient des secrets : il est exclu de Git (.gitignore). Ne le partagez pas.
 */

return [

    /* ------------------------------------------------------------------ */
    /* SAGE 100cloud (lecture seule)                                       */
    /* ------------------------------------------------------------------ */
    'sage' => [
        // Recommandé : pilote Microsoft pdo_sqlsrv (Microsoft Drivers for PHP for SQL Server)
        //   Nom de l'instance : visible dans Sage > Fichier > À propos, ou dans le DSN ODBC SONO_STORE
        // Serveur Sono Music : SONOMUSIC-SRV\SAGE100 — base = nom du fichier société (SONO_STORE.gcm)
        'dsn' => 'sqlsrv:Server=SONOMUSIC-SRV\\SAGE100;Database=SONO_STORE;TrustServerCertificate=1',
        // Alternative : réutiliser le DSN ODBC déjà utilisé par XYConnect (PHP et DSN de même architecture 32/64 bits)
        // 'dsn' => 'odbc:SONO_STORE',
        // ou via le DSN Sage : 'odbc:DP_SAGE100_SQL_Server' (même architecture 32/64 bits que PHP)

        // Vide = authentification Windows (le compte qui exécute la tâche planifiée doit avoir accès à la base)
        'user' => '',
        'password' => '',

        // Encodage des textes renvoyés : 'auto' (recommandé), 'UTF-8' ou 'Windows-1252'
        'encoding' => 'auto',

        // Types d'articles exclus (AR_Type). XYConnect excluait 1.
        'excluded_types' => [1],

        // Articles à gamme (taille/couleur…) : true = chaque énuméré (AE_Ref) correspond à une variante Shopify
        'include_variants' => false,

        // Catégorie comptable pour la TVA : null = celle du site marchand (P_COMMUNICATION)
        'compta_category' => null,
    ],

    /* ------------------------------------------------------------------ */
    /* SHOPIFY                                                             */
    /* ------------------------------------------------------------------ */
    'shopify' => [
        // Domaine TECHNIQUE de la boutique (pas le nom de domaine public)
        'shop' => 'votre-boutique.myshopify.com',

        // Application créée dans le Dev Dashboard Shopify (Paramètres > Applications > Développer des applications)
        // Portées requises : read_products, write_products, read_inventory, write_inventory, read_locations
        'client_id' => '',
        'client_secret' => '',

        // OU : jeton fixe shpat_… d'une ancienne « application personnalisée » créée avant 2026
        'access_token' => '',

        'api_version' => '2026-10',

        // Nom de l'emplacement de stock Shopify (Paramètres > Emplacements). Vide = l'unique emplacement actif.
        'location' => '',

        // Sécurité : les prix ne sont pas envoyés si la devise de la boutique est différente
        'expected_currency' => 'TND',

        // Sous Windows : chemin vers cacert.pem (https://curl.se/ca/cacert.pem) si erreur cURL 60
        'ca_bundle' => '',

        'timeout' => 60,
        'page_size' => 100,
    ],

    /* ------------------------------------------------------------------ */
    /* PRIX                                                                */
    /* ------------------------------------------------------------------ */
    'prices' => [
        'enabled' => true,

        // Catégorie tarifaire Sage (F_ARTCLIENT.AC_Categorie) pour le prix Web. null = prix de la fiche article.
        'price_category' => null,

        // Remise appliquée sur le site web : prix Shopify = prix fiche Sage × (1 - remise)
        // Sono Music : fiche Sage TTC (TVA 19 %) et -10 % sur le web  =>  238,000 TTC devient 214,200
        'web_discount_percent' => 10,

        // true = le prix fiche (sans remise) est affiché barré dans Shopify (« Prix avant réduction »)
        // false = le champ prix barré de Shopify n'est jamais touché
        'compare_at_price' => true,

        // 'auto' = lu dans Shopify (Paramètres > Taxes). Forcer true (TTC) / false (HT) si besoin.
        // Recommandé : boutique en prix TTC (comme la fiche Sage) => aucune conversion de TVA.
        'shop_taxes_included' => 'auto',

        // Taux utilisé si un article n'a aucun taux de TVA dans Sage (null = l'article est ignoré)
        'default_tax_rate' => 19,

        // Le dinar a 3 décimales
        'decimals' => 3,

        // Arrondi commercial après conversion HT->TTC : 0 = aucun, 0.1 = 100 millimes, 1 = dinar
        'round_to' => 0,

        // Garde-fou : un changement de prix de plus de X % n'est pas appliqué (0 = désactivé, --force pour passer outre)
        'max_change_percent' => 50,

        // Produits Shopify portant ce tag : prix géré à la main (promotions…), jamais modifié
        'exclude_tag' => 'prix-manuel',

        // Envoyer aussi le prix d'achat Sage comme « coût par article » (visible seulement en admin)
        'sync_cost' => false,

        // Cocher / décocher « Facturer la taxe » selon le taux Sage (0 % => non taxable)
        'sync_taxable' => false,
    ],

    /* ------------------------------------------------------------------ */
    /* STOCK                                                               */
    /* ------------------------------------------------------------------ */
    'stock' => [
        'enabled' => true,

        // Dépôts Sage cumulés (DE_No). 1 = Dépôt Principal. NE PAS inclure REBUT / BACKLINE.
        // La commande « check » affiche la liste des dépôts avec leur numéro.
        'depots' => [1],

        // real = stock réel | available = réel - réservé - en préparation (recommandé) | forecast = + commandé fournisseur
        'mode' => 'available',

        // on_hand (recommandé) : Shopify déduit lui-même ses commandes non expédiées => disponible = Sage - commandes web
        // available : écrase directement le disponible Shopify
        'quantity_name' => 'on_hand',

        // Active le suivi de stock Shopify sur les variantes reliées à Sage qui ne l'ont pas
        'force_tracking' => true,

        // Articles Sage en contremarque : quantité fixe envoyée (ex. 999). null = stock Sage réel.
        'backorder_quantity' => null,

        // Garde-fou : si plus de X % des produits (et au moins N) passeraient à 0, le stock n'est pas envoyé
        'mass_zero_guard_percent' => 30,
        'mass_zero_guard_min' => 20,
    ],

    /* ------------------------------------------------------------------ */
    /* SYNCHRONISATION                                                     */
    /* ------------------------------------------------------------------ */
    'sync' => [
        // Produits Shopify portant ce tag : totalement ignorés (ni prix ni stock)
        'exclude_tag' => 'sage-ignore',

        // true = seuls les articles cochés « Publié sur le site marchand » dans Sage sont synchronisés
        'only_published' => false,
    ],

    /* ------------------------------------------------------------------ */
    /* JOURNAUX                                                            */
    /* ------------------------------------------------------------------ */
    'log' => [
        'retention_days' => 30,
        'reports_retention_days' => 30,
    ],
];

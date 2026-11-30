# Connecteur Sage 100cloud → Shopify

Synchronisation **à sens unique** des **prix** et du **stock** depuis Sage 100cloud (SQL Server)
vers une boutique Shopify. Il remplace XYConnect pour ce besoin.

- Toutes les 3 h via le Planificateur de tâches Windows, ou à la demande (double-clic).
- **Ne crée, ne supprime et ne renomme aucun produit.** Les collections, le menu, les descriptions,
  les images et le SEO restent 100 % gérés à la main dans Shopify.
- Les familles et catalogues Sage ne sont jamais envoyés.
- Côté Sage, le connecteur ne fait **que des lectures** (aucune écriture dans la base).

## Principe

```
Sage 100cloud (SQL Server, même serveur)        Shopify
  F_ARTICLE  : prix, TVA          ──┐
  F_ARTSTOCK : stock par dépôt    ──┼──► connecteur PHP ──HTTPS──► prix des variantes
                                    │    (lecture seule)           stock de l'emplacement
                                    └─ correspondance : SKU Shopify = référence Sage (AR_Ref)
```

À chaque passage, le connecteur lit tout, compare, et **n'envoie que les différences**.
Un deuxième passage sans changement dans Sage n'écrit rien.

| Donnée | Règle |
|---|---|
| Correspondance | SKU de la variante Shopify = `AR_Ref`, sans tenir compte de la casse ni des espaces |
| Prix | Prix de la fiche article Sage **TTC (TVA 19 %)** moins la **remise web de 10 %** (`prices.web_discount_percent`). Exemple : fiche 238,000 TTC → 214,200 sur le site, avec 238,000 affiché barré (`prices.compare_at_price`). Conversion HT ↔ TTC automatique si la boutique Shopify est réglée en HT. 3 décimales (TND). |
| Stock | Somme des dépôts choisis (Dépôt Principal par défaut, **sans REBUT ni BACKLINE**). Mode « disponible » = réel − réservé − en préparation. |
| Produits Shopify sans article Sage | Ignorés (listés dans un rapport) |
| Articles Sage absents de Shopify | Ignorés (listés dans un rapport, pratique pendant la migration) |

## Sécurités intégrées

- **Mode simulation** (`--dry-run`) : calcule tout et produit les rapports, sans rien modifier.
- **Garde-fou prix** : une variation de plus de 50 % n'est pas appliquée (`--force` pour passer outre).
- **Garde-fou stock** : si plus de 30 % des produits passeraient à 0 (mauvais dépôt, base vide…),
  le stock n'est pas envoyé.
- **Vente pendant la synchro** : Shopify refuse l'écriture si le stock a bougé entre la lecture et l'écriture
  (compare-and-swap). La vente n'est pas écrasée et la ligne est reprise au passage suivant.
- **Verrou** : deux synchronisations ne peuvent pas tourner en même temps.
- **Devise** : les prix ne sont pas envoyés si la boutique n'est pas en TND.
- **Tags Shopify** : `prix-manuel` = prix jamais modifié (promotions) ; `sage-ignore` = produit ignoré.

## ⚠ Point important : les ventes web doivent être saisies dans Sage

Le connecteur ne remonte **pas** les commandes Shopify dans Sage (choix du sens unique).

- **Avant l'expédition**, Shopify déduit lui-même la commande. Le stock en ligne vaut alors
  stock Sage − commandes en attente, ce qui évite la survente.
- **Après l'expédition**, si la vente n'est pas saisie dans Sage (BL ou facture), le passage suivant
  remet en ligne le stock Sage, qui contient encore l'article vendu.

Saisissez donc chaque vente web dans Sage, comme une vente en magasin.

---

## Installation (Windows Server 2019)

### 0. Diagnostic du serveur (version de PHP, SQL Server, ODBC)

Double-cliquez sur `windows\0-diagnostic.bat` (de préférence *Exécuter en tant qu'administrateur*).
Le script ne modifie rien. Il affiche, et enregistre dans `windows\diagnostic.txt` :

- toutes les installations de PHP trouvées (y compris celle utilisée par IIS), avec la version,
  32/64 bits et la présence des extensions `curl`, `mbstring`, `pdo_sqlsrv`, `pdo_odbc` ;
- les instances SQL Server, les pilotes et les sources ODBC (dont `DP_SAGE100_SQL_Server`) ;
- un test de connexion à `SONOMUSIC-SRV\SAGE100`, base `SONO_STORE`, avec le nombre d'articles et de dépôts.

À la main, dans une invite de commandes : `php -v` (si PHP est dans le PATH), ou `where php`
pour trouver son emplacement. Si rien ne s'affiche, PHP n'est pas installé : passez à l'étape 1.

### 1. PHP

- PHP **8.1 ou plus**, version **NTS x64**, depuis https://windows.php.net/download/ (exemple : `C:\php`).
- Microsoft Drivers for PHP for SQL Server, version correspondant à votre PHP :
  copiez `php_pdo_sqlsrv_8x_nts_x64.dll` dans `C:\php\ext`.
- Si ce n'est pas déjà fait, installez le pilote **Microsoft ODBC Driver 18 for SQL Server**.
- Dans `C:\php\php.ini` (copie de `php.ini-production`) :

```ini
extension_dir = "ext"
extension=curl
extension=mbstring
extension=openssl
extension=pdo_sqlsrv_83_nts_x64   ; adapter au nom exact du fichier
```

- Téléchargez https://curl.se/ca/cacert.pem dans `C:\php\cacert.pem` (sans lui, erreur cURL 60).

Alternative sans pdo_sqlsrv : `extension=pdo_odbc` avec `'dsn' => 'odbc:SONO_STORE'`.
Le DSN doit alors exister dans l'administrateur ODBC **64 bits**, car un PHP 64 bits ne voit pas les DSN 32 bits.

### 2. Application Shopify

Dans l'admin Shopify : **Paramètres → Applications → Développer des applications → Créer dans le Dev Dashboard**.

1. Créez l'application, puis une **version** avec ces portées :
   `read_products`, `write_products`, `read_inventory`, `write_inventory`, `read_locations`.
2. Publiez la version, puis **installez** l'application sur la boutique.
3. Dans le Dev Dashboard, ouvrez **Paramètres** et copiez le **Client ID** et le **Client secret**.

Le connecteur échange ces identifiants contre un jeton valable 24 h et le renouvelle automatiquement.
L'application et la boutique doivent appartenir à la **même organisation Shopify**.

Pour tester, créez une boutique de développement gratuite depuis le Dev Dashboard (onglet *Dev stores*).

### 3. Configuration

```bat
cd C:\connecteurs\sage-connector
copy config\config.dist.php config\config.php
notepad config\config.php
```

Valeurs essentielles :

| Clé | Exemple |
|---|---|
| `sage.dsn` | `sqlsrv:Server=SONOMUSIC-SRV\SAGE100;Database=SONO_STORE;TrustServerCertificate=1` |
| `sage.user` / `sage.password` | vide = authentification Windows |
| `shopify.shop` | `sonomusic.myshopify.com` (domaine **technique**, pas `store.sonomusic.tn`) |
| `shopify.client_id` / `client_secret` | identifiants du Dev Dashboard |
| `shopify.location` | nom de l'emplacement de stock Shopify |
| `shopify.ca_bundle` | `C:\php\cacert.pem` |
| `stock.depots` | `[1]` = Dépôt Principal |
| `stock.mode` | `available` (recommandé), `real` ou `forecast` |
| `prices.web_discount_percent` | `10` (remise web) |
| `prices.compare_at_price` | `true` = prix fiche affiché barré |

`config/config.php` contient vos secrets. Il est exclu de Git : ne le partagez pas.

Dans `windows\parametres.bat`, indiquez le chemin de `php.exe` si ce n'est pas `C:\php\php.exe`.

### 4. Tests, dans cet ordre

| Étape | Double-clic | Commande |
|---|---|---|
| Diagnostic du serveur | `windows\0-diagnostic.bat` | — |
| Vérifier les connexions, lister les dépôts, taxes et emplacements | `windows\1-verifier.bat` | `php bin\sync.php check` |
| Simulation complète, puis lecture des CSV dans Excel | `windows\2-simulation.bat` | `php bin\sync.php run --dry-run` |
| Tester sur une ou deux références | — | `php bin\sync.php run --sku=10531,12001` |
| Synchronisation réelle | `windows\3-synchroniser-maintenant.bat` | `php bin\sync.php run` |

### 5. Synchronisation automatique toutes les 3 h

Dans PowerShell **en administrateur** :

```powershell
cd C:\connecteurs\sage-connector\windows
powershell -ExecutionPolicy Bypass -File .\installer-tache.ps1 -IntervalHeures 3 -Debut "00:15"
```

Le mot de passe du compte Windows est demandé, pour que la tâche tourne même sans session ouverte.
Ce compte doit pouvoir lire la base Sage si vous utilisez l'authentification Windows.

Pour lancer une synchronisation à la main en dehors des 3 h : `windows\3-synchroniser-maintenant.bat`
(ou `3b-stock-seulement.bat`). Si la tâche automatique est en cours, le lancement manuel attend son tour
et vous prévient.

**Avant d'activer la tâche, désactivez la tâche planifiée XYConnect**, sinon les deux outils écriront en même temps.

---

## Commandes

```
php bin\sync.php check                    vérification complète (aucune modification)
php bin\sync.php run                      prix + stock
php bin\sync.php run --dry-run            simulation
php bin\sync.php run --stock-only         stock uniquement
php bin\sync.php run --prices-only        prix uniquement
php bin\sync.php run --sku=REF1,REF2      quelques références
php bin\sync.php run --force              ignorer les garde-fous
php bin\sync.php status                   résultat de la dernière synchronisation
```

Codes retour : `0` OK, `1` erreurs, `2` configuration invalide, `3` synchronisation déjà en cours.

## Journaux et rapports

- `var\log\sync-AAAAMMJJ.log` : journal détaillé, conservé 30 jours.
- `var\reports\AAAAMMJJ-HHMMSS[-simulation]\` : un dossier par passage, avec des CSV ouvrables dans Excel :
  - `modifications.csv` : chaque prix ou stock modifié (avant, après, statut) ;
  - `shopify_sans_article_sage.csv` : produits Shopify dont le SKU est vide ou absent de Sage ;
  - `sage_publie_absent_de_shopify.csv` : articles publiés dans Sage mais pas encore dans Shopify ;
  - `sku_en_double.csv` : SKU présents sur plusieurs variantes (ignorés tant que le doublon n'est pas corrigé).

## Problèmes fréquents

| Message | Solution |
|---|---|
| `Pilote PDO 'sqlsrv' non disponible` | Extension `pdo_sqlsrv` absente de `php.ini`, ou version du pilote différente de celle de PHP |
| `Erreur réseau cURL 60` | Renseignez `shopify.ca_bundle` avec `cacert.pem` |
| `Obtention du jeton Shopify impossible` | Client ID/secret, application non installée, ou boutique dans une autre organisation |
| `Accès interdit (403)` | Portée manquante : publiez une nouvelle version de l'application puis approuvez-la dans la boutique |
| `Plusieurs emplacements Shopify actifs` | Renseignez `shopify.location` |
| `taux de TVA introuvable` | L'article n'a pas de TVA dans Sage : corrigez la fiche, ou renseignez `prices.default_tax_rate` |
| `X stocks passeraient à 0` | Vérifiez `stock.depots` (commande `check`), puis relancez avec `--force` si c'est normal |

## Développement

```bash
php tests/run.php     # 32 tests : fausse base Sage (SQLite) + faux serveur Shopify, aucun accès réel
```

```
bin/sync.php                 point d'entrée ligne de commande
src/Sage/                    lecture SQL Server (articles, TVA, stock par dépôt)
src/Shopify/                 jeton, client GraphQL (limites de débit, reprises), opérations prix/stock
src/Sync/                    comparaison, garde-fous, rapports
src/Cli/Application.php      commandes check / run / status
windows/                     scripts .bat et installation de la tâche planifiée
```

<?php

declare(strict_types=1);

namespace SageConnector\Cli;

use PDO;
use SageConnector\Sage\SageConnection;
use SageConnector\Sage\SageReader;
use SageConnector\Shopify\AccessTokenProvider;
use SageConnector\Shopify\GraphqlClient;
use SageConnector\Shopify\Http\CurlTransport;
use SageConnector\Shopify\Http\HttpTransport;
use SageConnector\Shopify\ShopifyGateway;
use SageConnector\Support\Config;
use SageConnector\Support\Lock;
use SageConnector\Support\Logger;
use SageConnector\Support\StateStore;
use SageConnector\Sync\SyncEngine;
use SageConnector\Sync\SyncOptions;
use Throwable;

/**
 * Point d'entrée en ligne de commande.
 *
 *   php bin/sync.php check                 Vérifie Sage, Shopify, dépôts, emplacements, TVA
 *   php bin/sync.php run --dry-run         Simulation complète (aucune écriture) + rapports CSV
 *   php bin/sync.php run                   Synchronisation réelle (prix + stock)
 *   php bin/sync.php run --stock-only      Stock uniquement
 *   php bin/sync.php run --prices-only     Prix uniquement
 *   php bin/sync.php run --sku=10531,12001 Quelques références seulement (tests)
 *   php bin/sync.php status                Résultat de la dernière synchronisation
 *
 * Codes retour : 0 = OK, 1 = erreurs, 2 = mauvaise utilisation / config, 3 = déjà en cours.
 */
final class Application
{
    private Logger $logger;
    private ?PDO $pdo = null;
    private bool $quiet = false;

    /**
     * @param string             $baseDir     racine du connecteur (contient config/, var/)
     * @param HttpTransport|null $http        injecté par les tests
     * @param PDO|null           $pdo         injecté par les tests
     */
    public function __construct(
        private string $baseDir,
        private ?HttpTransport $http = null,
        ?PDO $pdo = null,
        private ?Config $config = null,
        private ?\Closure $sleeper = null,
    ) {
        $this->pdo = $pdo;
    }

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        [$command, $opts] = $this->parseArgs(array_slice($argv, 1));
        $this->quiet = isset($opts['quiet']);

        $this->logger = new Logger(
            $this->baseDir . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'log',
            isset($opts['verbose']) ? Logger::DEBUG : Logger::INFO,
            Logger::DEBUG,
            30,
            !isset($opts['quiet'])
        );

        if ($command === '' || $command === 'help' || isset($opts['help'])) {
            $this->help();
            return $command === '' ? 2 : 0;
        }

        try {
            $this->config ??= Config::fromFile(
                (string) ($opts['config'] ?? $this->baseDir . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.php')
            );
        } catch (Throwable $e) {
            $this->logger->error($e->getMessage());
            return 2;
        }

        try {
            return match ($command) {
                'check' => $this->check(),
                'run', 'sync' => $this->sync($opts),
                'status' => $this->status(),
                default => $this->unknown($command),
            };
        } catch (Throwable $e) {
            $this->logger->error($e->getMessage());
            $this->logger->debug($e::class . ' — ' . $e->getFile() . ':' . $e->getLine() . "\n" . $e->getTraceAsString());
            return 1;
        }
    }

    /* ------------------------------------------------------------------ */

    /** @param array<string, string|bool> $opts */
    private function sync(array $opts): int
    {
        $lock = new Lock($this->baseDir . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'sync.lock');
        if (!$lock->acquire()) {
            $this->logger->warning('Une synchronisation est déjà en cours : lancement ignoré.');
            return 3;
        }

        $options = new SyncOptions(
            dryRun: isset($opts['dry-run']),
            prices: !isset($opts['stock-only']),
            stock: !isset($opts['prices-only']),
            skus: isset($opts['sku']) ? array_values(array_filter(array_map('trim', explode(',', (string) $opts['sku'])), 'strlen')) : [],
            force: isset($opts['force']),
        );

        $this->logger->info(sprintf(
            '=== Synchronisation Sage -> Shopify%s%s%s ===',
            $options->dryRun ? ' (SIMULATION)' : '',
            !$options->prices ? ' — stock uniquement' : (!$options->stock ? ' — prix uniquement' : ''),
            $options->skus ? ' — références : ' . implode(', ', $options->skus) : ''
        ));

        $engine = new SyncEngine(
            $this->sageReader(),
            $this->gateway(),
            $this->config,
            $this->logger,
            $this->baseDir . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'reports'
        );
        $report = $engine->run($options);

        $this->logger->info('Bilan : ' . $report->summary());
        if (!$options->dryRun && $options->skus === []) {
            $this->state()->set('last_run', $report->toArray());
        } elseif ($options->dryRun) {
            $this->state()->set('last_dry_run', $report->toArray());
        }
        $lock->release();

        return $report->hasErrors() || $this->logger->errorCount() > 0 ? 1 : 0;
    }

    private function check(): int
    {
        $ok = true;
        $this->logger->info('=== Vérification de la configuration ===');
        $this->logger->info(sprintf('PHP %s (%d bits) — pilotes PDO : %s', PHP_VERSION, PHP_INT_SIZE * 8, implode(', ', PDO::getAvailableDrivers())));

        // --- Sage ---
        try {
            $reader = $this->sageReader();
            $counts = $reader->articleCounts();
            $this->logger->info(sprintf(
                'Sage OK : %d articles (%d publiés sur le site marchand, %d en sommeil) — catégorie comptable TVA n°%d',
                $counts['total'], $counts['published'], $counts['asleep'], $reader->comptaCategory()
            ));
            $configured = array_map('intval', $this->config->array('stock.depots', [1]));
            foreach ($reader->depots() as $no => $name) {
                $this->logger->info(sprintf('  Dépôt %d : %s%s', $no, $name, in_array($no, $configured, true) ? '   <= utilisé pour le stock' : ''));
            }
            foreach ($reader->taxRates() as $label => $rate) {
                $this->logger->info(sprintf('  Taxe %s : %s %%', $label, rtrim(rtrim(number_format($rate, 3, '.', ''), '0'), '.')));
            }
        } catch (Throwable $e) {
            $ok = false;
            $this->logger->error('Sage : ' . $e->getMessage());
        }

        // --- Shopify ---
        try {
            $gateway = $this->gateway();
            $shop = $gateway->shop();
            $this->logger->info(sprintf(
                'Shopify OK : %s (%s) — devise %s — prix saisis %s',
                $shop['name'], $shop['myshopifyDomain'], $shop['currencyCode'], $shop['taxesIncluded'] ? 'TTC' : 'HT'
            ));
            $expected = (string) $this->config->get('shopify.expected_currency', '');
            if ($expected !== '' && strcasecmp($expected, $shop['currencyCode']) !== 0) {
                $ok = false;
                $this->logger->error("Devise Shopify {$shop['currencyCode']} ≠ $expected attendue : les prix ne seront pas synchronisés.");
            }
            foreach ($gateway->locations() as $location) {
                $this->logger->info(sprintf('  Emplacement : %s%s', $location['name'], $location['isActive'] ? '' : ' (inactif)'));
            }
            $location = $gateway->resolveLocation((string) $this->config->get('shopify.location', ''));
            $this->logger->info("  => emplacement utilisé pour le stock : {$location['name']}");
        } catch (Throwable $e) {
            $ok = false;
            $this->logger->error('Shopify : ' . $e->getMessage());
        }

        $this->logger->info($ok ? 'Tout est OK. Étape suivante : php bin/sync.php run --dry-run' : 'Corrigez les erreurs ci-dessus.');
        return $ok ? 0 : 1;
    }

    private function status(): int
    {
        $state = $this->state()->all();
        if ($state === []) {
            $this->logger->info('Aucune synchronisation enregistrée.');
            return 0;
        }
        foreach (['last_run' => 'Dernière synchronisation', 'last_dry_run' => 'Dernière simulation'] as $key => $label) {
            if (!isset($state[$key])) {
                continue;
            }
            $run = $state[$key];
            $counters = [];
            foreach ($run['compteurs'] ?? [] as $name => $value) {
                $counters[] = "$name=$value";
            }
            $this->logger->info(sprintf(
                '%s : %s (%.1f s)%s — %s',
                $label,
                $run['date'] ?? '?',
                $run['duree_s'] ?? 0,
                !empty($run['interrompu']) ? ' INTERROMPUE : ' . ($run['raison'] ?? '') : '',
                implode(', ', $counters)
            ));
        }
        return 0;
    }

    /* ------------------------------------------------------------------ */

    private function sageReader(): SageReader
    {
        $this->pdo ??= SageConnection::create(
            (string) $this->config->require('sage.dsn'),
            (string) $this->config->get('sage.user', ''),
            (string) $this->config->get('sage.password', '')
        );
        $priceCategory = $this->config->get('prices.price_category');
        $comptaCategory = $this->config->get('sage.compta_category');

        return new SageReader(
            pdo: $this->pdo,
            depots: array_map('intval', $this->config->array('stock.depots', [1])),
            excludedTypes: array_map('intval', $this->config->array('sage.excluded_types', [1])),
            priceCategory: $priceCategory === null || $priceCategory === '' ? null : (int) $priceCategory,
            comptaCategory: $comptaCategory === null || $comptaCategory === '' ? null : (int) $comptaCategory,
            includeVariants: $this->config->bool('sage.include_variants', false),
            encoding: (string) $this->config->get('sage.encoding', 'auto'),
        );
    }

    private function gateway(): ShopifyGateway
    {
        $http = $this->http ??= new CurlTransport(
            $this->config->int('shopify.timeout', 60),
            ((string) $this->config->get('shopify.ca_bundle', '')) ?: null
        );
        $shop = AccessTokenProvider::normalizeShopDomain((string) $this->config->require('shopify.shop'));
        $tokens = new AccessTokenProvider(
            $http,
            $shop,
            ((string) $this->config->get('shopify.client_id', '')) ?: null,
            ((string) $this->config->get('shopify.client_secret', '')) ?: null,
            ((string) $this->config->get('shopify.access_token', '')) ?: null,
            $this->baseDir . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'shopify_token.json'
        );
        $client = new GraphqlClient(
            $http,
            $tokens,
            $shop,
            (string) $this->config->get('shopify.api_version', '2026-10'),
            $this->logger,
            $this->sleeper
        );
        return new ShopifyGateway($client, $this->config->int('shopify.page_size', 100));
    }

    private function state(): StateStore
    {
        return new StateStore($this->baseDir . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'state.json');
    }

    /**
     * @param list<string> $args
     * @return array{0:string, 1:array<string, string|bool>}
     */
    private function parseArgs(array $args): array
    {
        $command = '';
        $opts = [];
        foreach ($args as $arg) {
            if (str_starts_with($arg, '--')) {
                $parts = explode('=', substr($arg, 2), 2);
                $opts[$parts[0]] = $parts[1] ?? true;
            } elseif ($arg === '-v') {
                $opts['verbose'] = true;
            } elseif ($command === '') {
                $command = strtolower($arg);
            }
        }
        return [$command, $opts];
    }

    private function unknown(string $command): int
    {
        $this->logger->error("Commande inconnue : $command");
        $this->help();
        return 2;
    }

    private function help(): void
    {
        if ($this->quiet) {
            return;
        }
        fwrite(STDOUT, <<<TXT
            Connecteur Sage 100cloud -> Shopify (prix + stock, sens unique)

            Utilisation : php bin/sync.php <commande> [options]

            Commandes :
              check                 Vérifie la connexion Sage et Shopify, liste dépôts, taxes et emplacements
              run                   Lance la synchronisation (prix + stock)
              status                Affiche le résultat de la dernière synchronisation

            Options de « run » :
              --dry-run             Simulation : calcule et produit les rapports CSV sans rien modifier
              --stock-only          Stock uniquement
              --prices-only         Prix uniquement
              --sku=REF1,REF2       Limiter à quelques références
              --force               Ignorer les garde-fous (grosse variation de prix, mise à zéro massive)
              --verbose / -v        Journal détaillé
              --quiet               Pas d'affichage console (journal fichier uniquement)
              --config=CHEMIN       Autre fichier de configuration

            TXT);
    }
}

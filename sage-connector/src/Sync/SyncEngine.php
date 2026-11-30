<?php

declare(strict_types=1);

namespace SageConnector\Sync;

use SageConnector\Sage\SageArticle;
use SageConnector\Sage\SageReader;
use SageConnector\Sage\SageStock;
use SageConnector\Shopify\ShopifyException;
use SageConnector\Shopify\ShopifyGateway;
use SageConnector\Shopify\ShopifyVariant;
use SageConnector\Support\Config;
use SageConnector\Support\CsvWriter;
use SageConnector\Support\Logger;
use SageConnector\Support\Text;

/**
 * Synchronisation à sens unique Sage -> Shopify : PRIX et STOCK des produits existants.
 *
 * Principe : on lit tout (Sage + Shopify), on compare, et on n'écrit QUE les différences.
 * La correspondance se fait par SKU Shopify = référence article Sage (AR_Ref).
 *
 * Le connecteur ne crée, ne supprime, ne renomme aucun produit et ne touche jamais aux
 * collections, au menu, aux descriptions, aux images ni au SEO.
 */
final class SyncEngine
{
    public function __construct(
        private SageReader $sage,
        private ShopifyGateway $shopify,
        private Config $config,
        private Logger $logger,
        private ?string $reportDir = null,
    ) {
    }

    public function run(SyncOptions $options): SyncReport
    {
        $report = new SyncReport($options->dryRun);
        $this->variantSku = [];
        $doPrices = $options->prices && $this->config->bool('prices.enabled', true);
        $doStock = $options->stock && $this->config->bool('stock.enabled', true);

        // ---- 1. Boutique Shopify -------------------------------------------------
        $shop = $this->shopify->shop();
        $location = $this->shopify->resolveLocation((string) $this->config->get('shopify.location', ''));
        $this->logger->info(sprintf(
            'Shopify : %s (%s) — devise %s — prix %s — emplacement de stock « %s »',
            $shop['name'],
            $shop['myshopifyDomain'],
            $shop['currencyCode'],
            $shop['taxesIncluded'] ? 'TTC' : 'HT',
            $location['name']
        ));
        $expectedCurrency = (string) $this->config->get('shopify.expected_currency', '');
        if ($doPrices && $expectedCurrency !== '' && strcasecmp($expectedCurrency, $shop['currencyCode']) !== 0) {
            $this->logger->warning("Devise de la boutique {$shop['currencyCode']} ≠ $expectedCurrency attendue : PRIX NON SYNCHRONISÉS.");
            $doPrices = false;
        }

        $taxesIncludedSetting = $this->config->get('prices.shop_taxes_included', 'auto');
        $prices = new PriceCalculator(
            shopTaxesIncluded: $taxesIncludedSetting === 'auto' ? $shop['taxesIncluded'] : (bool) $taxesIncludedSetting,
            defaultTaxRate: $this->config->get('prices.default_tax_rate') === null ? null : (float) $this->config->get('prices.default_tax_rate'),
            decimals: $this->config->int('prices.decimals', 3),
            roundTo: (float) $this->config->get('prices.round_to', 0),
            discountPercent: (float) $this->config->get('prices.web_discount_percent', 0),
        );
        if ($doPrices && $prices->discountPercent() > 0) {
            $this->logger->info(sprintf('Remise web appliquée : -%s %% sur le prix de la fiche Sage', rtrim(rtrim(number_format($prices->discountPercent(), 2, '.', ''), '0'), '.')));
        }

        // ---- 2. Lecture Sage ------------------------------------------------------
        $articles = $this->sage->articles($options->skus);
        $stocks = $doStock ? $this->sage->stocks($options->skus) : [];
        $report->inc('articles_sage', count($articles));
        $this->logger->info(sprintf('Sage : %d articles lus, %d lignes de stock', count($articles), count($stocks)));

        // ---- 3. Lecture Shopify ---------------------------------------------------
        $variants = $this->shopify->variants($location['id'], function (int $n): void {
            if ($n % 1000 === 0) {
                $this->logger->debug("Shopify : $n variantes lues…");
            }
        });
        $report->inc('variantes_shopify', count($variants));
        $this->logger->info(sprintf('Shopify : %d variantes lues', count($variants)));

        // ---- 4. Correspondance par SKU ---------------------------------------------
        $bySku = [];
        foreach ($variants as $variant) {
            if ($variant->sku === '') {
                $report->inc('sans_sku');
                $report->unmatchedShopify[] = ['', $variant->productTitle, $variant->productStatus, 'SKU vide'];
                continue;
            }
            $bySku[Text::refKey($variant->sku)][] = $variant;
        }
        if ($options->skus !== []) {
            $bySku = array_intersect_key($bySku, array_flip(array_map([Text::class, 'refKey'], $options->skus)));
        }

        $excludeTag = (string) $this->config->get('sync.exclude_tag', '');
        $onlyPublished = $this->config->bool('sync.only_published', false);

        /** @var list<array{0:ShopifyVariant,1:SageArticle,2:?SageStock}> $pairs */
        $pairs = [];
        foreach ($bySku as $key => $list) {
            if (count($list) > 1) {
                $report->inc('doublons_sku');
                foreach ($list as $v) {
                    $report->duplicates[] = [$v->sku, $v->productTitle, $v->id];
                }
                $this->logger->warning(sprintf('SKU « %s » présent sur %d variantes Shopify : ignoré (corrigez le doublon)', $list[0]->sku, count($list)));
                continue;
            }
            $variant = $list[0];
            $this->variantSku[$variant->id] = $variant->sku;
            $article = $articles[$key] ?? null;
            if ($article === null) {
                $report->inc('sans_correspondance');
                $report->unmatchedShopify[] = [$variant->sku, $variant->productTitle, $variant->productStatus, 'Référence absente de Sage'];
                continue;
            }
            if ($variant->hasTag($excludeTag)) {
                $report->inc('exclues_tag');
                continue;
            }
            if ($onlyPublished && !$article->published) {
                $report->inc('non_publies_sage');
                continue;
            }
            $pairs[] = [$variant, $article, $stocks[$key] ?? null];
        }
        $report->inc('correspondances', count($pairs));

        // Articles Sage publiés mais absents de Shopify (utile pendant la migration)
        if ($options->skus === []) {
            foreach ($articles as $key => $article) {
                if ($article->isSellable() && !isset($bySku[$key])) {
                    $report->missingInShopify[] = [
                        $article->reference,
                        $article->designation,
                        Text::decimal($article->salePrice, 3),
                        isset($stocks[$key]) ? (string) $stocks[$key]->quantity((string) $this->config->get('stock.mode', 'available')) : '0',
                    ];
                }
            }
        }

        // ---- 5. Calcul des changements ---------------------------------------------
        $variantUpdates = []; // productId => [variantId => input]
        $quantityUpdates = [];
        if ($doPrices) {
            $this->planPrices($pairs, $prices, $options, $report, $variantUpdates);
        }
        if ($doStock) {
            $quantityUpdates = $this->planStock($pairs, $options, $report, $variantUpdates);
        }

        // ---- 6. Écriture ------------------------------------------------------------
        if (!$options->dryRun && !$report->aborted) {
            $this->applyVariantUpdates($variantUpdates, $report);
            $this->applyQuantities($quantityUpdates, $location['id'], $report);
        } elseif ($options->dryRun) {
            $this->logger->info('SIMULATION : aucune modification envoyée à Shopify.');
        }

        $report->finishedAt = microtime(true);
        $this->writeReports($report);
        return $report;
    }

    /* ======================================================================== */
    /* Prix                                                                     */
    /* ======================================================================== */

    /**
     * @param list<array{0:ShopifyVariant,1:SageArticle,2:?SageStock}> $pairs
     * @param array<string, array<string, array<string, mixed>>> $variantUpdates
     */
    private function planPrices(array $pairs, PriceCalculator $prices, SyncOptions $options, SyncReport $report, array &$variantUpdates): void
    {
        $manualTag = (string) $this->config->get('prices.exclude_tag', '');
        $maxChange = (float) $this->config->get('prices.max_change_percent', 50);
        $syncCost = $this->config->bool('prices.sync_cost', false);
        $syncTaxable = $this->config->bool('prices.sync_taxable', false);
        $syncCompareAt = $this->config->bool('prices.compare_at_price', false);
        $decimals = $prices->decimals();

        foreach ($pairs as [$variant, $article]) {
            if ($variant->hasTag($manualTag)) {
                $report->inc('prix_ignores');
                continue;
            }
            [$target, $reason] = $prices->target($article);
            if ($target === null) {
                $report->inc('prix_ignores');
                $report->addChange($variant->sku, $variant->productTitle, 'prix', Text::decimal($variant->price, $decimals), '', 'ignoré', (string) $reason);
                continue;
            }

            $input = [];
            if ($prices->equals($variant->price, $target)) {
                $report->inc('prix_identiques');
            } else {
                $changePercent = $variant->price > 0 ? abs($target - $variant->price) / $variant->price * 100 : 0.0;
                if ($maxChange > 0 && $variant->price > 0 && $changePercent > $maxChange && !$options->force) {
                    $report->inc('prix_bloques');
                    $report->blockedSkus[$variant->sku] = true;
                    $report->addChange(
                        $variant->sku, $variant->productTitle, 'prix',
                        Text::decimal($variant->price, $decimals), Text::decimal($target, $decimals),
                        'bloqué', sprintf('variation de %.0f %% > %.0f %% (relancer avec --force si c\'est voulu)', $changePercent, $maxChange)
                    );
                } else {
                    $input['price'] = Text::decimal($target, $decimals);
                    $report->inc('prix_modifies');
                    $report->addChange(
                        $variant->sku, $variant->productTitle, 'prix',
                        Text::decimal($variant->price, $decimals), $input['price'], $options->dryRun ? 'simulé' : 'à envoyer'
                    );
                }
            }

            // Prix barré (« Prix avant réduction ») = prix fiche sans remise, uniquement si une remise web existe
            if ($syncCompareAt && !isset($report->blockedSkus[$variant->sku])) {
                $regular = $prices->discountPercent() > 0 ? $prices->regular($article)[0] : null;
                if ($regular !== null && $prices->equals($regular, $target)) {
                    $regular = null; // remise arrondie à zéro : pas de prix barré
                }
                $current = $variant->compareAtPrice;
                $differs = $regular === null
                    ? ($current !== null && $current > 0)
                    : ($current === null || !$prices->equals($current, $regular));
                if ($differs) {
                    $input['compareAtPrice'] = $regular === null ? null : Text::decimal($regular, $decimals);
                    $report->addChange(
                        $variant->sku, $variant->productTitle, 'prix barré',
                        $current === null ? '' : Text::decimal($current, $decimals),
                        $regular === null ? '(aucun)' : (string) $input['compareAtPrice'],
                        $options->dryRun ? 'simulé' : 'à envoyer'
                    );
                }
            }

            if ($syncTaxable && $article->taxRate !== null) {
                $taxable = $article->taxRate > 0;
                if ($taxable !== $variant->taxable) {
                    $input['taxable'] = $taxable;
                    $report->addChange($variant->sku, $variant->productTitle, 'taxable', $variant->taxable ? 'oui' : 'non', $taxable ? 'oui' : 'non', $options->dryRun ? 'simulé' : 'à envoyer');
                }
            }
            if ($syncCost && $article->purchasePrice > 0
                && ($variant->cost === null || !$prices->equals($variant->cost, round($article->purchasePrice, $decimals)))) {
                $input['inventoryItem']['cost'] = Text::decimal($article->purchasePrice, $decimals);
                $report->addChange($variant->sku, $variant->productTitle, 'coût', $variant->cost === null ? '' : Text::decimal($variant->cost, $decimals), $input['inventoryItem']['cost'], $options->dryRun ? 'simulé' : 'à envoyer');
            }

            if ($input !== []) {
                $variantUpdates[$variant->productId][$variant->id] = array_replace_recursive(
                    $variantUpdates[$variant->productId][$variant->id] ?? ['id' => $variant->id],
                    $input
                );
            }
        }
    }

    /* ======================================================================== */
    /* Stock                                                                    */
    /* ======================================================================== */

    /**
     * @param list<array{0:ShopifyVariant,1:SageArticle,2:?SageStock}> $pairs
     * @param array<string, array<string, array<string, mixed>>> $variantUpdates
     * @return list<array{inventoryItemId:string, quantity:int, changeFromQuantity:?int, sku:string, title:string, before:?int}>
     */
    private function planStock(array $pairs, SyncOptions $options, SyncReport $report, array &$variantUpdates): array
    {
        $mode = (string) $this->config->get('stock.mode', 'available');
        $name = $this->quantityName();
        $forceTracking = $this->config->bool('stock.force_tracking', true);
        $backorderQty = $this->config->get('stock.backorder_quantity');

        $updates = [];
        $tracked = 0;
        $zeroing = 0;

        foreach ($pairs as [$variant, $article, $stock]) {
            if (!$article->stockManaged) {
                $report->inc('stocks_ignores');
                continue; // article Sage sans suivi de stock (service, port…)
            }
            if (!$variant->tracked) {
                if (!$forceTracking) {
                    $report->inc('stocks_ignores');
                    $report->addChange($variant->sku, $variant->productTitle, 'stock', '', '', 'ignoré', 'suivi du stock désactivé dans Shopify');
                    continue;
                }
                $variantUpdates[$variant->productId][$variant->id]['id'] = $variant->id;
                $variantUpdates[$variant->productId][$variant->id]['inventoryItem']['tracked'] = true;
                $report->inc('suivi_active');
                $report->addChange($variant->sku, $variant->productTitle, 'suivi stock', 'non', 'oui', $options->dryRun ? 'simulé' : 'à envoyer');
            }

            if ($article->backToBack && $backorderQty !== null) {
                $target = (int) $backorderQty;
            } else {
                $target = $stock === null ? 0 : max(0, (int) floor($stock->quantity($mode) + 1e-9));
            }

            $current = $name === 'available' ? $variant->available : $variant->onHand;
            if ($current === $target || ($current === null && $target === 0 && $variant->tracked)) {
                $report->inc('stocks_identiques');
                continue;
            }
            $tracked++;
            if ($target === 0 && ($current ?? 0) > 0) {
                $zeroing++;
            }
            $updates[] = [
                'inventoryItemId' => $variant->inventoryItemId,
                'quantity' => $target,
                'changeFromQuantity' => $current,
                'sku' => $variant->sku,
                'title' => $variant->productTitle,
                'before' => $current,
            ];
        }

        // Garde-fou : une mise à zéro massive trahit souvent une erreur de paramétrage (mauvais dépôt, base vide…)
        $guardPercent = (float) $this->config->get('stock.mass_zero_guard_percent', 30);
        $guardMin = $this->config->int('stock.mass_zero_guard_min', 20);
        $matched = max(1, count($pairs));
        if ($guardPercent > 0 && $zeroing >= $guardMin && $zeroing / $matched * 100 > $guardPercent && !$options->force) {
            $message = sprintf(
                '%d stocks passeraient à 0 (%.0f %% des produits) : synchronisation du STOCK annulée par sécurité. '
                . 'Vérifiez stock.depots / stock.mode, puis relancez avec --force si c\'est normal.',
                $zeroing,
                $zeroing / $matched * 100
            );
            $this->logger->error($message);
            $report->inc('erreurs_stock');
            foreach ($updates as $u) {
                $report->addChange($u['sku'], $u['title'], 'stock', $this->intString($u['before']), (string) $u['quantity'], 'bloqué', 'garde-fou mise à zéro massive');
            }
            return [];
        }

        foreach ($updates as $u) {
            $report->addChange($u['sku'], $u['title'], 'stock', $this->intString($u['before']), (string) $u['quantity'], $options->dryRun ? 'simulé' : 'à envoyer');
        }
        $report->inc('stocks_modifies', count($updates));
        return $updates;
    }

    /* ======================================================================== */
    /* Écritures Shopify                                                        */
    /* ======================================================================== */

    /** @param array<string, array<string, array<string, mixed>>> $variantUpdates */
    private function applyVariantUpdates(array $variantUpdates, SyncReport $report): void
    {
        $done = 0;
        foreach ($variantUpdates as $productId => $inputs) {
            try {
                $errors = $this->shopify->updateVariants($productId, array_values($inputs));
            } catch (ShopifyException $e) {
                $errors = [$e->getMessage()];
            }
            if ($errors !== []) {
                $report->inc('erreurs_prix');
                $message = implode(' | ', $errors);
                $this->logger->error("Mise à jour des variantes du produit $productId refusée : $message");
                $this->markChanges($report, array_keys($inputs), 'erreur', $message);
            } else {
                $this->markChanges($report, array_keys($inputs), 'envoyé');
            }
            if (++$done % 100 === 0) {
                $this->logger->info("Prix : $done / " . count($variantUpdates) . ' produits mis à jour…');
            }
        }
    }

    /** @param list<array{inventoryItemId:string, quantity:int, changeFromQuantity:?int, sku:string, title:string, before:?int}> $updates */
    private function applyQuantities(array $updates, string $locationId, SyncReport $report): void
    {
        if ($updates === []) {
            return;
        }
        $name = $this->quantityName();
        $uri = 'gid://sage-connector/Sync/' . date('Ymd-His');

        foreach (array_chunk($updates, ShopifyGateway::MAX_QUANTITIES_PER_CALL) as $chunk) {
            $errors = $this->trySetQuantities($locationId, $name, $chunk, $uri);
            if ($errors === []) {
                $this->markStock($report, $chunk, 'envoyé');
                continue;
            }
            // Un seul élément en conflit fait échouer le lot : on renvoie ligne par ligne
            $this->logger->debug('Lot de stock refusé (' . $this->formatErrors($errors) . ') : envoi ligne par ligne');
            foreach ($chunk as $item) {
                $itemErrors = $this->trySetQuantities($locationId, $name, [$item], $uri);
                if ($itemErrors === []) {
                    $this->markStock($report, [$item], 'envoyé');
                } elseif ($this->isStale($itemErrors)) {
                    // Une vente a modifié le stock entre la lecture et l'écriture : reprise à la prochaine synchro
                    $report->inc('stocks_concurrents');
                    $report->inc('stocks_modifies', -1);
                    $this->markStock($report, [$item], 'reporté', 'stock modifié pendant la synchro (vente) : repris au prochain passage');
                } else {
                    $report->inc('erreurs_stock');
                    $report->inc('stocks_modifies', -1);
                    $message = $this->formatErrors($itemErrors);
                    $this->logger->error("Stock {$item['sku']} refusé : $message");
                    $this->markStock($report, [$item], 'erreur', $message);
                }
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array{code:string, message:string}>
     */
    private function trySetQuantities(string $locationId, string $name, array $items, string $uri): array
    {
        $payload = array_map(static fn (array $i): array => [
            'inventoryItemId' => $i['inventoryItemId'],
            'quantity' => $i['quantity'],
            'changeFromQuantity' => $i['changeFromQuantity'],
        ], $items);
        try {
            return $this->shopify->setQuantities($locationId, $name, $payload, $uri);
        } catch (ShopifyException $e) {
            return [['code' => 'EXCEPTION', 'message' => $e->getMessage()]];
        }
    }

    /** @param list<array{code:string, message:string}> $errors */
    private function isStale(array $errors): bool
    {
        foreach ($errors as $e) {
            if (str_contains(strtoupper($e['code']), 'STALE') || str_contains(strtoupper($e['code']), 'COMPARE_QUANTITY')) {
                return true;
            }
        }
        return false;
    }

    /** @param list<array{code:string, message:string}> $errors */
    private function formatErrors(array $errors): string
    {
        return implode(' | ', array_map(static fn (array $e): string => trim($e['code'] . ' ' . $e['message']), $errors));
    }

    /* ======================================================================== */
    /* Rapports                                                                 */
    /* ======================================================================== */

    /** @param list<string> $variantIds */
    private function markChanges(SyncReport $report, array $variantIds, string $status, string $message = ''): void
    {
        // Les lignes « à envoyer » du rapport sont repérées par leur SKU via l'index variante -> SKU
        $skus = array_flip(array_map(fn (string $id): string => $this->variantSku[$id] ?? '', $variantIds));
        foreach ($report->changes as &$row) {
            if ($row[2] !== 'stock' && $row[5] === 'à envoyer' && isset($skus[$row[0]])) {
                $row[5] = $status;
                $row[6] = $message;
            }
        }
        unset($row);
    }

    /** @param list<array<string, mixed>> $items */
    private function markStock(SyncReport $report, array $items, string $status, string $message = ''): void
    {
        $skus = array_flip(array_map(static fn (array $i): string => (string) $i['sku'], $items));
        foreach ($report->changes as &$row) {
            if ($row[2] === 'stock' && $row[5] === 'à envoyer' && isset($skus[$row[0]])) {
                $row[5] = $status;
                $row[6] = $message;
            }
        }
        unset($row);
    }

    /** @var array<string, string> id variante => SKU (pour le marquage du rapport) */
    private array $variantSku = [];

    private function writeReports(SyncReport $report): void
    {
        if ($this->reportDir === null) {
            return;
        }
        $dir = $this->reportDir . DIRECTORY_SEPARATOR . date('Ymd-His', (int) $report->startedAt) . ($report->dryRun ? '-simulation' : '');
        $header = ['SKU', 'Produit', 'Champ', 'Avant', 'Après', 'Statut', 'Message'];
        CsvWriter::write($dir . DIRECTORY_SEPARATOR . 'modifications.csv', $header, $report->changes);
        CsvWriter::write($dir . DIRECTORY_SEPARATOR . 'shopify_sans_article_sage.csv', ['SKU', 'Produit', 'Statut produit', 'Motif'], $report->unmatchedShopify);
        CsvWriter::write($dir . DIRECTORY_SEPARATOR . 'sage_publie_absent_de_shopify.csv', ['Référence', 'Désignation', 'Prix fiche', 'Stock'], $report->missingInShopify);
        if ($report->duplicates !== []) {
            CsvWriter::write($dir . DIRECTORY_SEPARATOR . 'sku_en_double.csv', ['SKU', 'Produit', 'ID variante'], $report->duplicates);
        }
        $this->logger->info("Rapports CSV : $dir");
        $this->purgeReports();
    }

    private function purgeReports(): void
    {
        $days = $this->config->int('log.reports_retention_days', 30);
        if ($days <= 0 || $this->reportDir === null) {
            return;
        }
        $limit = time() - $days * 86400;
        foreach (glob($this->reportDir . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (@filemtime($dir) < $limit) {
                foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                    @unlink($file);
                }
                @rmdir($dir);
            }
        }
    }

    private function quantityName(): string
    {
        $name = (string) $this->config->get('stock.quantity_name', 'on_hand');
        if (!in_array($name, ['on_hand', 'available'], true)) {
            throw new \InvalidArgumentException("stock.quantity_name invalide : $name (on_hand|available)");
        }
        return $name;
    }

    private function intString(?int $value): string
    {
        return $value === null ? '(non stocké)' : (string) $value;
    }
}

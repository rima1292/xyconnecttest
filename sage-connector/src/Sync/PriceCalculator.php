<?php

declare(strict_types=1);

namespace SageConnector\Sync;

use SageConnector\Sage\SageArticle;

/**
 * Calcule le prix à afficher dans Shopify à partir du prix de la fiche article Sage.
 *
 * Shopify stocke un seul prix par variante, TTC ou HT selon le réglage de la boutique
 * (Paramètres > Taxes : « Toutes les prix incluent les taxes »). Le connecteur lit ce réglage
 * et convertit si besoin avec le taux de TVA Sage de l'article (ou de sa famille).
 */
final class PriceCalculator
{
    public function __construct(
        private bool $shopTaxesIncluded,
        private ?float $defaultTaxRate = null,
        private int $decimals = 3,
        /** Arrondi commercial : 0 = aucun, 0.1 = au 100 millimes, 1 = au dinar… */
        private float $roundTo = 0.0,
    ) {
    }

    /** @return array{0: ?float, 1: ?string} [prix, raison si non calculable] */
    public function target(SageArticle $article): array
    {
        if ($article->salePrice <= 0) {
            return [null, 'prix de vente Sage nul'];
        }
        $price = $article->salePrice;

        if ($this->shopTaxesIncluded !== $article->salePriceIncludesTax) {
            $rate = $article->taxRate ?? $this->defaultTaxRate;
            if ($rate === null) {
                return [null, 'taux de TVA introuvable dans Sage (renseignez prices.default_tax_rate)'];
            }
            $price = $this->shopTaxesIncluded
                ? $price * (1 + $rate / 100)   // Sage HT -> Shopify TTC
                : $price / (1 + $rate / 100);  // Sage TTC -> Shopify HT
        }

        if ($this->roundTo > 0) {
            $price = round($price / $this->roundTo) * $this->roundTo;
        }
        return [round($price, $this->decimals), null];
    }

    public function equals(float $a, float $b): bool
    {
        return abs($a - $b) < 0.5 * (10 ** -$this->decimals);
    }

    public function decimals(): int
    {
        return $this->decimals;
    }
}

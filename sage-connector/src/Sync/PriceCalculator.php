<?php

declare(strict_types=1);

namespace SageConnector\Sync;

use SageConnector\Sage\SageArticle;

/**
 * Calcule le prix Shopify à partir du prix de la fiche article Sage.
 *
 *   prix web = prix fiche Sage (converti TTC/HT si besoin) × (1 − remise web %)
 *
 * Shopify stocke un seul prix par variante, TTC ou HT selon le réglage de la boutique
 * (Paramètres > Taxes et droits : « Tous les prix incluent les taxes »). Si la fiche Sage est TTC
 * et la boutique aussi, aucune conversion n'est faite.
 */
final class PriceCalculator
{
    public function __construct(
        private bool $shopTaxesIncluded,
        private ?float $defaultTaxRate = null,
        private int $decimals = 3,
        /** Arrondi commercial du prix web : 0 = aucun, 0.1 = au 100 millimes, 1 = au dinar… */
        private float $roundTo = 0.0,
        /** Remise appliquée sur le site (ex. 10 = −10 %) */
        private float $discountPercent = 0.0,
    ) {
        if ($this->discountPercent < 0 || $this->discountPercent >= 100) {
            throw new \InvalidArgumentException('prices.web_discount_percent doit être compris entre 0 et 99.');
        }
    }

    /**
     * Prix web (remise incluse).
     * @return array{0: ?float, 1: ?string} [prix, raison si non calculable]
     */
    public function target(SageArticle $article, bool $applyDiscount = true): array
    {
        [$base, $reason] = $this->base($article);
        if ($base === null) {
            return [null, $reason];
        }
        $price = $applyDiscount ? $base * (1 - $this->discountPercent / 100) : $base;
        if ($this->roundTo > 0) {
            $price = round($price / $this->roundTo) * $this->roundTo;
        }
        return [round($price, $this->decimals), null];
    }

    /**
     * Prix « normal » sans remise web (affiché barré dans Shopify si prices.compare_at_price = true).
     * @return array{0: ?float, 1: ?string}
     */
    public function regular(SageArticle $article): array
    {
        [$base, $reason] = $this->base($article);
        return $base === null ? [null, $reason] : [round($base, $this->decimals), null];
    }

    public function discountPercent(): float
    {
        return $this->discountPercent;
    }

    public function equals(float $a, float $b): bool
    {
        return abs($a - $b) < 0.5 * (10 ** -$this->decimals);
    }

    public function decimals(): int
    {
        return $this->decimals;
    }

    /** Prix fiche converti dans le mode de la boutique (TTC/HT), non arrondi. */
    private function base(SageArticle $article): array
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
                ? $price * (1 + $rate / 100)   // Sage HT  -> Shopify TTC
                : $price / (1 + $rate / 100);  // Sage TTC -> Shopify HT
        }
        return [$price, null];
    }
}

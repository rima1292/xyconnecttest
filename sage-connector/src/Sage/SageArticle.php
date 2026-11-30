<?php

declare(strict_types=1);

namespace SageConnector\Sage;

/**
 * Article Sage normalisé. Aucune famille / catalogue n'est transporté : volontaire,
 * l'organisation du site (collections, menu) reste 100 % manuelle dans Shopify.
 */
final class SageArticle
{
    public function __construct(
        public readonly string $reference,
        public readonly string $designation,
        /** Prix de vente de la fiche article (AR_PrixVen), HT ou TTC selon $salePriceIncludesTax */
        public readonly float $salePrice,
        /** AR_PrixTTC = 1 */
        public readonly bool $salePriceIncludesTax,
        /** Prix d'achat (AR_PrixAch) */
        public readonly float $purchasePrice,
        /** Taux de TVA en % (19.0, 7.0, 0.0…) ; null si aucun taux n'est paramétré dans Sage */
        public readonly ?float $taxRate,
        /** AR_Publie = 1 (« Publié sur le site marchand ») */
        public readonly bool $published,
        /** AR_Sommeil = 1 */
        public readonly bool $asleep,
        /** AR_SuiviStock <> 0 */
        public readonly bool $stockManaged,
        /** AR_Contremarque = 1 */
        public readonly bool $backToBack,
    ) {
    }

    /** Article censé être vendu sur le site selon Sage. */
    public function isSellable(): bool
    {
        return $this->published && !$this->asleep;
    }
}

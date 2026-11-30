<?php

declare(strict_types=1);

namespace SageConnector\Shopify;

/**
 * Variante Shopify (un produit simple = 1 variante). La correspondance avec Sage se fait par le SKU.
 */
final class ShopifyVariant
{
    /** @param list<string> $tags tags du produit */
    public function __construct(
        public readonly string $id,
        public readonly string $sku,
        public readonly string $productId,
        public readonly string $productTitle,
        public readonly string $productStatus,
        public readonly array $tags,
        public readonly float $price,
        public readonly ?float $compareAtPrice,
        public readonly bool $taxable,
        public readonly string $inventoryItemId,
        public readonly bool $tracked,
        public readonly ?float $cost,
        /** null = article pas encore stocké à l'emplacement configuré */
        public readonly ?int $onHand,
        public readonly ?int $available,
        public readonly ?int $committed,
    ) {
    }

    public function hasTag(string $tag): bool
    {
        if ($tag === '') {
            return false;
        }
        foreach ($this->tags as $t) {
            if (strcasecmp(trim($t), $tag) === 0) {
                return true;
            }
        }
        return false;
    }

    public function label(): string
    {
        return $this->sku . ' (' . $this->productTitle . ')';
    }
}

<?php

declare(strict_types=1);

namespace SageConnector\Shopify;

use SageConnector\Support\Text;

/**
 * Toutes les opérations Shopify utilisées par le connecteur (GraphQL Admin API ≥ 2026-04).
 *
 * Le connecteur ne crée, ne supprime et ne renomme AUCUN produit, et ne touche jamais
 * aux collections, menus, descriptions, images ou SEO. Il modifie uniquement :
 *   - le prix des variantes (+ optionnellement « taxable » et le coût d'achat),
 *   - le suivi de stock (tracked) si demandé,
 *   - la quantité en stock à UN emplacement.
 */
final class ShopifyGateway
{
    /** Shopify accepte au plus 250 quantités par appel à inventorySetQuantities. */
    public const MAX_QUANTITIES_PER_CALL = 250;

    public function __construct(
        private GraphqlClient $client,
        private int $pageSize = 100,
    ) {
        $this->pageSize = max(10, min(250, $this->pageSize));
    }

    public function client(): GraphqlClient
    {
        return $this->client;
    }

    /** @return array{name:string, currencyCode:string, taxesIncluded:bool, myshopifyDomain:string} */
    public function shop(): array
    {
        $data = $this->client->query('query ShopInfo { shop { name currencyCode taxesIncluded myshopifyDomain } }');
        $shop = $data['shop'] ?? [];
        return [
            'name' => (string) ($shop['name'] ?? ''),
            'currencyCode' => (string) ($shop['currencyCode'] ?? ''),
            'taxesIncluded' => (bool) ($shop['taxesIncluded'] ?? false),
            'myshopifyDomain' => (string) ($shop['myshopifyDomain'] ?? ''),
        ];
    }

    /** @return list<array{id:string, name:string, isActive:bool}> */
    public function locations(): array
    {
        $data = $this->client->query('query Locations { locations(first: 50) { nodes { id name isActive } } }');
        $out = [];
        foreach ($data['locations']['nodes'] ?? [] as $node) {
            $out[] = ['id' => (string) $node['id'], 'name' => (string) $node['name'], 'isActive' => (bool) ($node['isActive'] ?? true)];
        }
        return $out;
    }

    /**
     * Trouve l'emplacement de stock par nom (insensible à la casse) ou par identifiant gid://shopify/Location/…
     * Vide = l'unique emplacement actif (erreur s'il y en a plusieurs).
     * @return array{id:string, name:string}
     */
    public function resolveLocation(string $nameOrId): array
    {
        $locations = array_values(array_filter($this->locations(), static fn (array $l): bool => $l['isActive']));
        $nameOrId = trim($nameOrId);
        if ($nameOrId === '') {
            if (count($locations) === 1) {
                return ['id' => $locations[0]['id'], 'name' => $locations[0]['name']];
            }
            throw new ShopifyException(
                'Plusieurs emplacements Shopify actifs : précisez shopify.location dans la config parmi : '
                . implode(', ', array_column($locations, 'name'))
            );
        }
        foreach ($locations as $location) {
            if ($location['id'] === $nameOrId || strcasecmp($location['name'], $nameOrId) === 0) {
                return ['id' => $location['id'], 'name' => $location['name']];
            }
        }
        throw new ShopifyException(
            "Emplacement Shopify « $nameOrId » introuvable. Emplacements actifs : "
            . (implode(', ', array_column($locations, 'name')) ?: 'aucun')
        );
    }

    /**
     * Toutes les variantes de la boutique avec leur stock à l'emplacement donné (pagination automatique).
     * @return list<ShopifyVariant>
     */
    public function variants(string $locationId, ?callable $progress = null): array
    {
        $query = <<<'GQL'
            query Variants($first: Int!, $after: String, $locationId: ID!) {
              productVariants(first: $first, after: $after) {
                nodes {
                  id
                  sku
                  price
                  compareAtPrice
                  taxable
                  product { id title status tags }
                  inventoryItem {
                    id
                    tracked
                    unitCost { amount }
                    inventoryLevel(locationId: $locationId) {
                      quantities(names: ["on_hand", "available", "committed"]) { name quantity }
                    }
                  }
                }
                pageInfo { hasNextPage endCursor }
              }
            }
            GQL;

        $variants = [];
        $after = null;
        do {
            $data = $this->client->query($query, ['first' => $this->pageSize, 'after' => $after, 'locationId' => $locationId]);
            $connection = $data['productVariants'] ?? [];
            foreach ($connection['nodes'] ?? [] as $node) {
                $variants[] = $this->mapVariant($node);
            }
            $hasNext = (bool) ($connection['pageInfo']['hasNextPage'] ?? false);
            $after = $connection['pageInfo']['endCursor'] ?? null;
            if ($progress !== null) {
                $progress(count($variants));
            }
        } while ($hasNext && $after !== null);

        return $variants;
    }

    /** @param array<string, mixed> $node */
    private function mapVariant(array $node): ShopifyVariant
    {
        $item = $node['inventoryItem'] ?? [];
        $quantities = null;
        if (isset($item['inventoryLevel']['quantities'])) {
            $quantities = [];
            foreach ($item['inventoryLevel']['quantities'] as $q) {
                $quantities[(string) $q['name']] = (int) $q['quantity'];
            }
        }
        return new ShopifyVariant(
            id: (string) $node['id'],
            sku: trim((string) ($node['sku'] ?? '')),
            productId: (string) ($node['product']['id'] ?? ''),
            productTitle: (string) ($node['product']['title'] ?? ''),
            productStatus: (string) ($node['product']['status'] ?? ''),
            tags: array_values(array_map('strval', $node['product']['tags'] ?? [])),
            price: (float) ($node['price'] ?? 0),
            compareAtPrice: isset($node['compareAtPrice']) && $node['compareAtPrice'] !== '' ? (float) $node['compareAtPrice'] : null,
            taxable: (bool) ($node['taxable'] ?? true),
            inventoryItemId: (string) ($item['id'] ?? ''),
            tracked: (bool) ($item['tracked'] ?? false),
            cost: isset($item['unitCost']['amount']) ? (float) $item['unitCost']['amount'] : null,
            onHand: $quantities === null ? null : ($quantities['on_hand'] ?? 0),
            available: $quantities === null ? null : ($quantities['available'] ?? 0),
            committed: $quantities === null ? null : ($quantities['committed'] ?? 0),
        );
    }

    /**
     * Met à jour plusieurs variantes d'un même produit (prix, taxable, inventoryItem.tracked/cost).
     * @param list<array<string, mixed>> $variantInputs
     * @return list<string> erreurs (vide = succès)
     */
    public function updateVariants(string $productId, array $variantInputs): array
    {
        $mutation = <<<'GQL'
            mutation UpdateVariants($productId: ID!, $variants: [ProductVariantsBulkInput!]!) {
              productVariantsBulkUpdate(productId: $productId, variants: $variants, allowPartialUpdates: true) {
                productVariants { id }
                userErrors { field message code }
              }
            }
            GQL;
        $data = $this->client->query($mutation, ['productId' => $productId, 'variants' => $variantInputs]);
        return $this->userErrors($data['productVariantsBulkUpdate']['userErrors'] ?? []);
    }

    /**
     * Fixe des quantités absolues (Sage est la référence du stock).
     * Compare-and-swap : changeFromQuantity = quantité lue juste avant ; si une vente a eu lieu entre-temps,
     * Shopify refuse (CHANGE_FROM_QUANTITY_STALE) et la ligne sera retraitée à la prochaine synchro.
     *
     * @param list<array{inventoryItemId:string, quantity:int, changeFromQuantity:?int}> $items
     * @param string $name on_hand | available
     * @return list<array{code:string, message:string}> erreurs (vide = succès)
     */
    public function setQuantities(string $locationId, string $name, array $items, string $referenceUri): array
    {
        if (count($items) > self::MAX_QUANTITIES_PER_CALL) {
            throw new \InvalidArgumentException('Trop de quantités dans un seul appel (max ' . self::MAX_QUANTITIES_PER_CALL . ')');
        }
        $mutation = <<<'GQL'
            mutation SetQuantities($input: InventorySetQuantitiesInput!, $key: String!) {
              inventorySetQuantities(input: $input) @idempotent(key: $key) {
                inventoryAdjustmentGroup { id }
                userErrors { field message code }
              }
            }
            GQL;
        $quantities = array_map(static fn (array $i): array => [
            'inventoryItemId' => $i['inventoryItemId'],
            'locationId' => $locationId,
            'quantity' => $i['quantity'],
            'changeFromQuantity' => $i['changeFromQuantity'],
        ], $items);

        $data = $this->client->query($mutation, [
            'key' => Text::uuid(),
            'input' => [
                'name' => $name,
                'reason' => 'correction',
                'referenceDocumentUri' => $referenceUri,
                'quantities' => $quantities,
            ],
        ]);
        $errors = [];
        foreach ($data['inventorySetQuantities']['userErrors'] ?? [] as $e) {
            $errors[] = ['code' => (string) ($e['code'] ?? ''), 'message' => (string) ($e['message'] ?? '')];
        }
        return $errors;
    }

    /**
     * @param array<mixed> $userErrors
     * @return list<string>
     */
    private function userErrors(array $userErrors): array
    {
        return array_values(array_map(static function ($e): string {
            $field = isset($e['field']) && is_array($e['field']) ? implode('.', $e['field']) . ' : ' : '';
            return $field . (string) ($e['message'] ?? json_encode($e));
        }, $userErrors));
    }
}

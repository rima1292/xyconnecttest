<?php

declare(strict_types=1);

namespace SageConnector\Tests\Fixtures;

use SageConnector\Shopify\Http\HttpResponse;
use SageConnector\Shopify\Http\HttpTransport;

/**
 * Faux serveur Shopify (Admin GraphQL) en mémoire : jeton, boutique, emplacements, variantes paginées,
 * productVariantsBulkUpdate et inventorySetQuantities (avec compare-and-swap).
 */
final class FakeShopify implements HttpTransport
{
    public bool $taxesIncluded = true;
    public string $currency = 'TND';
    public int $tokenRequests = 0;
    /** @var list<array{query:string, variables:array<string,mixed>}> */
    public array $calls = [];
    /** @var list<string> idempotency keys reçues */
    public array $idempotencyKeys = [];
    /** Nombre de réponses THROTTLED à renvoyer avant de répondre normalement */
    public int $throttleNext = 0;
    /** Nombre de 401 à renvoyer (jeton expiré) */
    public int $unauthorizedNext = 0;
    /** inventoryItemId => quantité à substituer juste avant l'écriture (simule une vente concurrente) */
    public array $concurrentSale = [];

    /** @var array<string, array<string, mixed>> id => variante */
    public array $variants = [];
    /** @var array<string, array<string, int>> inventoryItemId => [on_hand, available, committed] */
    public array $levels = [];

    private int $seq = 0;

    /**
     * @param list<string> $tags
     */
    public function addVariant(string $sku, float $price, ?int $onHand, bool $tracked = true, int $committed = 0, array $tags = [], string $title = '', bool $taxable = true): string
    {
        $n = ++$this->seq;
        $id = 'gid://shopify/ProductVariant/' . $n;
        $item = 'gid://shopify/InventoryItem/' . $n;
        $this->variants[$id] = [
            'id' => $id,
            'sku' => $sku,
            'price' => number_format($price, 3, '.', ''),
            'compareAtPrice' => null,
            'taxable' => $taxable,
            'product' => ['id' => 'gid://shopify/Product/' . $n, 'title' => $title ?: "Produit $sku", 'status' => 'ACTIVE', 'tags' => $tags],
            'inventoryItem' => ['id' => $item, 'tracked' => $tracked, 'unitCost' => null],
        ];
        if ($onHand !== null) {
            $this->levels[$item] = ['on_hand' => $onHand, 'committed' => $committed, 'available' => $onHand - $committed];
        }
        return $id;
    }

    public function variantBySku(string $sku): array
    {
        foreach ($this->variants as $v) {
            if ($v['sku'] === $sku) {
                $item = $v['inventoryItem']['id'];
                return $v + ['level' => $this->levels[$item] ?? null];
            }
        }
        throw new \RuntimeException("SKU $sku absent");
    }

    public function send(string $method, string $url, array $headers, ?string $body): HttpResponse
    {
        if (str_ends_with($url, '/admin/oauth/access_token')) {
            parse_str((string) $body, $form);
            $this->tokenRequests++;
            if (($form['client_secret'] ?? '') !== 'secret') {
                return $this->json(400, ['error' => 'invalid_client', 'error_description' => 'Client secret invalide']);
            }
            return $this->json(200, ['access_token' => 'shpat_test' . $this->tokenRequests, 'scope' => 'read_products,write_products', 'expires_in' => 86399]);
        }

        if ($this->unauthorizedNext > 0) {
            $this->unauthorizedNext--;
            return $this->json(401, ['errors' => '[API] Invalid API key or access token']);
        }
        if (!str_starts_with($headers['X-Shopify-Access-Token'] ?? '', 'shpat_')) {
            return $this->json(401, ['errors' => 'no token']);
        }

        $payload = json_decode((string) $body, true);
        $query = (string) $payload['query'];
        $vars = (array) ($payload['variables'] ?? []);
        $this->calls[] = ['query' => $query, 'variables' => $vars];

        if ($this->throttleNext > 0) {
            $this->throttleNext--;
            return $this->json(200, [
                'errors' => [['message' => 'Throttled', 'extensions' => ['code' => 'THROTTLED']]],
                'extensions' => ['cost' => ['requestedQueryCost' => 100, 'throttleStatus' => ['maximumAvailable' => 2000, 'currentlyAvailable' => 10, 'restoreRate' => 100]]],
            ]);
        }

        $data = match (true) {
            str_contains($query, 'ShopInfo') => ['shop' => ['name' => 'Sono Music Test', 'currencyCode' => $this->currency, 'taxesIncluded' => $this->taxesIncluded, 'myshopifyDomain' => 'sono-test.myshopify.com']],
            str_contains($query, 'Locations') => ['locations' => ['nodes' => [
                ['id' => 'gid://shopify/Location/1', 'name' => 'Dépôt Principal', 'isActive' => true],
                ['id' => 'gid://shopify/Location/2', 'name' => 'Ancien entrepôt', 'isActive' => false],
            ]]],
            str_contains($query, 'productVariants(') => $this->listVariants($vars),
            str_contains($query, 'productVariantsBulkUpdate') => $this->bulkUpdate($vars),
            str_contains($query, 'inventorySetQuantities') => $this->setQuantities($vars),
            default => throw new \RuntimeException('Requête non simulée : ' . substr($query, 0, 80)),
        };

        return $this->json(200, [
            'data' => $data,
            'extensions' => ['cost' => ['requestedQueryCost' => 10, 'throttleStatus' => ['maximumAvailable' => 2000, 'currentlyAvailable' => 1990, 'restoreRate' => 100]]],
        ]);
    }

    /** @param array<string, mixed> $vars */
    private function listVariants(array $vars): array
    {
        $all = array_values($this->variants);
        $offset = $vars['after'] === null ? 0 : (int) $vars['after'];
        $page = array_slice($all, $offset, (int) $vars['first']);
        $nodes = [];
        foreach ($page as $v) {
            $item = $v['inventoryItem']['id'];
            $level = null;
            if (isset($this->levels[$item]) && $vars['locationId'] === 'gid://shopify/Location/1') {
                $level = ['quantities' => [
                    ['name' => 'on_hand', 'quantity' => $this->levels[$item]['on_hand']],
                    ['name' => 'available', 'quantity' => $this->levels[$item]['available']],
                    ['name' => 'committed', 'quantity' => $this->levels[$item]['committed']],
                ]];
            }
            $v['inventoryItem']['inventoryLevel'] = $level;
            $nodes[] = $v;
        }
        $next = $offset + count($page);
        return ['productVariants' => [
            'nodes' => $nodes,
            'pageInfo' => ['hasNextPage' => $next < count($all), 'endCursor' => (string) $next],
        ]];
    }

    /** @param array<string, mixed> $vars */
    private function bulkUpdate(array $vars): array
    {
        $errors = [];
        foreach ($vars['variants'] as $input) {
            $id = $input['id'];
            if (!isset($this->variants[$id])) {
                $errors[] = ['field' => ['variants'], 'message' => 'Variant not found', 'code' => 'NOT_FOUND'];
                continue;
            }
            if ($this->variants[$id]['product']['id'] !== $vars['productId']) {
                $errors[] = ['field' => ['variants'], 'message' => 'Variant not in product', 'code' => 'INVALID'];
                continue;
            }
            if (isset($input['price'])) {
                $this->variants[$id]['price'] = $input['price'];
            }
            if (array_key_exists('compareAtPrice', $input)) {
                $this->variants[$id]['compareAtPrice'] = $input['compareAtPrice'];
            }
            if (isset($input['taxable'])) {
                $this->variants[$id]['taxable'] = $input['taxable'];
            }
            if (isset($input['inventoryItem']['tracked'])) {
                $this->variants[$id]['inventoryItem']['tracked'] = $input['inventoryItem']['tracked'];
            }
            if (isset($input['inventoryItem']['cost'])) {
                $this->variants[$id]['inventoryItem']['unitCost'] = ['amount' => $input['inventoryItem']['cost']];
            }
        }
        return ['productVariantsBulkUpdate' => ['productVariants' => [], 'userErrors' => $errors]];
    }

    /** @param array<string, mixed> $vars */
    private function setQuantities(array $vars): array
    {
        $this->idempotencyKeys[] = (string) ($vars['key'] ?? '');
        $input = $vars['input'];
        $name = $input['name'];
        foreach ($this->concurrentSale as $item => $qty) {
            if (isset($this->levels[$item])) {
                $this->levels[$item]['on_hand'] = $qty;
                $this->levels[$item]['available'] = $qty - $this->levels[$item]['committed'];
            }
        }
        $this->concurrentSale = [];

        // Tout ou rien : on valide d'abord le compare-and-swap de chaque ligne
        foreach ($input['quantities'] as $q) {
            if (!array_key_exists('changeFromQuantity', $q)) {
                return ['inventorySetQuantities' => ['inventoryAdjustmentGroup' => null, 'userErrors' => [['field' => ['input'], 'message' => 'changeFromQuantity required', 'code' => 'INVALID']]]];
            }
            $current = $this->levels[$q['inventoryItemId']][$name] ?? null;
            if ($q['changeFromQuantity'] !== null && $current !== $q['changeFromQuantity']) {
                return ['inventorySetQuantities' => ['inventoryAdjustmentGroup' => null, 'userErrors' => [[
                    'field' => ['input', 'quantities'], 'message' => 'The changeFromQuantity is stale', 'code' => 'CHANGE_FROM_QUANTITY_STALE',
                ]]]];
            }
        }
        foreach ($input['quantities'] as $q) {
            $item = $q['inventoryItemId'];
            $level = $this->levels[$item] ?? ['on_hand' => 0, 'committed' => 0, 'available' => 0];
            if ($name === 'on_hand') {
                $level['on_hand'] = $q['quantity'];
                $level['available'] = $q['quantity'] - $level['committed'];
            } else {
                $level['available'] = $q['quantity'];
                $level['on_hand'] = $q['quantity'] + $level['committed'];
            }
            $this->levels[$item] = $level;
        }
        return ['inventorySetQuantities' => ['inventoryAdjustmentGroup' => ['id' => 'gid://shopify/InventoryAdjustmentGroup/1'], 'userErrors' => []]];
    }

    /** @param array<string, mixed> $data */
    private function json(int $status, array $data): HttpResponse
    {
        return new HttpResponse($status, ['content-type' => 'application/json'], (string) json_encode($data));
    }
}

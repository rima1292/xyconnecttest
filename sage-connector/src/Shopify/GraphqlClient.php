<?php

declare(strict_types=1);

namespace SageConnector\Shopify;

use Closure;
use RuntimeException;
use SageConnector\Shopify\Http\HttpTransport;
use SageConnector\Support\Logger;

/**
 * Client GraphQL Admin API Shopify.
 *  - Renouvelle le jeton sur 401
 *  - Respecte la limitation de débit (coût des requêtes, erreurs THROTTLED, HTTP 429)
 *  - Réessaie automatiquement sur erreur réseau / 5xx (attente exponentielle)
 */
final class GraphqlClient
{
    private const MAX_ATTEMPTS = 6;

    private Closure $sleeper;
    private int $requestCount = 0;

    public function __construct(
        private HttpTransport $http,
        private AccessTokenProvider $tokens,
        private string $shopDomain,
        private string $apiVersion,
        private ?Logger $logger = null,
        ?Closure $sleeper = null,
    ) {
        $this->sleeper = $sleeper ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
    }

    /**
     * @param array<string, mixed> $variables
     * @return array<string, mixed> le contenu de « data »
     */
    public function query(string $query, array $variables = []): array
    {
        $payload = json_encode(
            ['query' => $query, 'variables' => (object) $variables],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
        $url = sprintf('https://%s/admin/api/%s/graphql.json', $this->shopDomain, $this->apiVersion);
        $tokenRefreshed = false;
        $lastError = '';

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            try {
                $this->requestCount++;
                $response = $this->http->send('POST', $url, [
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                    'X-Shopify-Access-Token' => $this->tokens->token(),
                ], $payload);
            } catch (RuntimeException $e) {
                if ($e instanceof ShopifyException) {
                    throw $e; // erreur d'authentification : inutile de réessayer
                }
                $lastError = $e->getMessage();
                $this->backoff($attempt, $lastError);
                continue;
            }

            if ($response->status === 401) {
                if ($this->tokens->canRefresh() && !$tokenRefreshed) {
                    $tokenRefreshed = true;
                    $this->tokens->invalidate();
                    continue;
                }
                throw new ShopifyException('Accès refusé par Shopify (401) : jeton invalide ou application désinstallée.');
            }
            if ($response->status === 403) {
                throw new ShopifyException(
                    'Accès interdit (403) : portée manquante. L\'application doit avoir read_products, write_products, '
                    . 'read_inventory, write_inventory, read_locations. ' . substr($response->body, 0, 300)
                );
            }
            if ($response->status === 404) {
                throw new ShopifyException("Point d'accès introuvable (404) : vérifiez shopify.shop et shopify.api_version ({$this->apiVersion}).");
            }
            if ($response->status === 429 || $response->status >= 500) {
                $lastError = "HTTP {$response->status}";
                $retryAfter = (float) ($response->header('Retry-After') ?? 0);
                $retryAfter > 0 ? ($this->sleeper)($retryAfter) : $this->backoff($attempt, $lastError);
                continue;
            }

            $data = $response->json();
            if ($data === null) {
                throw new ShopifyException("Réponse Shopify illisible (HTTP {$response->status}) : " . substr($response->body, 0, 300));
            }

            $throttle = $data['extensions']['cost']['throttleStatus'] ?? null;
            $requested = (float) ($data['extensions']['cost']['requestedQueryCost'] ?? 0);

            if (!empty($data['errors'])) {
                if ($this->isThrottled($data['errors'])) {
                    $lastError = 'THROTTLED';
                    $this->waitForBudget($throttle, $requested > 0 ? $requested : 500.0);
                    continue;
                }
                throw new ShopifyException('Erreur GraphQL : ' . $this->formatErrors($data['errors']));
            }

            // Ralentissement préventif si le « seau » de points se vide
            if (is_array($throttle) && $requested > 0
                && (float) ($throttle['currentlyAvailable'] ?? PHP_INT_MAX) < $requested * 2) {
                $this->waitForBudget($throttle, $requested * 2);
            }

            return is_array($data['data'] ?? null) ? $data['data'] : [];
        }

        throw new ShopifyException("Shopify indisponible après " . self::MAX_ATTEMPTS . " tentatives ($lastError)");
    }

    public function requestCount(): int
    {
        return $this->requestCount;
    }

    /** @param array<mixed> $errors */
    private function isThrottled(array $errors): bool
    {
        foreach ($errors as $error) {
            if (($error['extensions']['code'] ?? '') === 'THROTTLED') {
                return true;
            }
        }
        return false;
    }

    /** @param array<mixed> $errors */
    private function formatErrors(array $errors): string
    {
        return implode(' | ', array_map(
            static fn ($e): string => is_array($e) ? (string) ($e['message'] ?? json_encode($e)) : (string) $e,
            $errors
        ));
    }

    /** @param array<string, mixed>|null $throttle */
    private function waitForBudget(?array $throttle, float $needed): void
    {
        $available = (float) ($throttle['currentlyAvailable'] ?? 0);
        $restoreRate = max(1.0, (float) ($throttle['restoreRate'] ?? 50));
        $seconds = min(60.0, max(1.0, ($needed - $available) / $restoreRate));
        $this->logger?->debug(sprintf('Limite Shopify : pause de %.1f s', $seconds));
        ($this->sleeper)($seconds);
    }

    private function backoff(int $attempt, string $reason): void
    {
        if ($attempt >= self::MAX_ATTEMPTS) {
            return;
        }
        $seconds = min(60, 2 ** $attempt);
        $this->logger?->warning("Shopify : $reason — nouvelle tentative dans {$seconds}s ($attempt/" . self::MAX_ATTEMPTS . ')');
        ($this->sleeper)((float) $seconds);
    }
}

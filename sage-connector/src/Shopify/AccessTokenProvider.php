<?php

declare(strict_types=1);

namespace SageConnector\Shopify;

use SageConnector\Shopify\Http\HttpTransport;

/**
 * Fournit le jeton d'accès Admin API.
 *
 * Deux modes :
 *  1. Application créée dans le Dev Dashboard Shopify (cas normal depuis 2026) :
 *     client_id + client_secret échangés contre un jeton valable 24 h (« client credentials grant »).
 *     Le jeton est mis en cache dans var/ et renouvelé automatiquement 1 h avant expiration.
 *  2. Ancienne « application personnalisée » créée dans l'admin avant 2026 : jeton fixe shpat_… (access_token).
 */
final class AccessTokenProvider
{
    private ?string $token = null;
    private int $expiresAt = 0;
    private ?string $scopes = null;

    public function __construct(
        private HttpTransport $http,
        private string $shopDomain,
        private ?string $clientId,
        private ?string $clientSecret,
        private ?string $staticToken = null,
        private ?string $cachePath = null,
    ) {
        if (($staticToken === null || $staticToken === '') && (empty($clientId) || empty($clientSecret))) {
            throw new ShopifyException(
                'Identifiants Shopify manquants : renseignez shopify.client_id et shopify.client_secret '
                . '(application du Dev Dashboard) ou shopify.access_token (ancienne application personnalisée).'
            );
        }
    }

    public function token(): string
    {
        if ($this->staticToken !== null && $this->staticToken !== '') {
            return $this->staticToken;
        }
        if ($this->token !== null && $this->expiresAt - 3600 > time()) {
            return $this->token;
        }
        if ($this->loadCache()) {
            return (string) $this->token;
        }
        $this->requestToken();
        return (string) $this->token;
    }

    /** À appeler sur une réponse 401 : force la demande d'un nouveau jeton. */
    public function invalidate(): void
    {
        $this->token = null;
        $this->expiresAt = 0;
        if ($this->cachePath !== null && is_file($this->cachePath)) {
            @unlink($this->cachePath);
        }
    }

    public function canRefresh(): bool
    {
        return $this->staticToken === null || $this->staticToken === '';
    }

    /** Portées accordées (renvoyées lors de la demande de jeton), pour la commande check. */
    public function scopes(): ?string
    {
        return $this->scopes;
    }

    private function requestToken(): void
    {
        $response = $this->http->send(
            'POST',
            'https://' . $this->shopDomain . '/admin/oauth/access_token',
            ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'],
            http_build_query([
                'grant_type' => 'client_credentials',
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
            ])
        );
        $data = $response->json();
        if ($response->status !== 200 || !isset($data['access_token'])) {
            $detail = $data['error_description'] ?? $data['error'] ?? $data['errors'] ?? substr($response->body, 0, 300);
            throw new ShopifyException(sprintf(
                "Obtention du jeton Shopify impossible (HTTP %d) : %s\n"
                . "Vérifiez : domaine *.myshopify.com, client_id/secret, application installée sur la boutique, "
                . "boutique et application dans la même organisation Shopify.",
                $response->status,
                is_string($detail) ? $detail : json_encode($detail)
            ));
        }
        $this->token = (string) $data['access_token'];
        $this->expiresAt = time() + (int) ($data['expires_in'] ?? 86399);
        $this->scopes = isset($data['scope']) ? (string) $data['scope'] : null;
        $this->saveCache();
    }

    private function loadCache(): bool
    {
        if ($this->cachePath === null || !is_file($this->cachePath)) {
            return false;
        }
        $data = json_decode((string) file_get_contents($this->cachePath), true);
        if (!is_array($data)
            || ($data['shop'] ?? '') !== $this->shopDomain
            || ($data['client_id'] ?? '') !== $this->clientId
            || (int) ($data['expires_at'] ?? 0) - 3600 <= time()
        ) {
            return false;
        }
        $this->token = (string) $data['access_token'];
        $this->expiresAt = (int) $data['expires_at'];
        $this->scopes = $data['scope'] ?? null;
        return true;
    }

    private function saveCache(): void
    {
        if ($this->cachePath === null) {
            return;
        }
        $dir = dirname($this->cachePath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        @file_put_contents($this->cachePath, json_encode([
            'shop' => $this->shopDomain,
            'client_id' => $this->clientId,
            'access_token' => $this->token,
            'expires_at' => $this->expiresAt,
            'scope' => $this->scopes,
        ]), LOCK_EX);
        @chmod($this->cachePath, 0600);
    }

    /** Normalise « sonomusic », « sonomusic.myshopify.com » ou « https://sonomusic.myshopify.com/admin ». */
    public static function normalizeShopDomain(string $shop): string
    {
        $shop = strtolower(trim($shop));
        $shop = (string) preg_replace('#^https?://#', '', $shop);
        $shop = explode('/', $shop)[0];
        if ($shop === '') {
            throw new ShopifyException('shopify.shop non renseigné (ex. : ma-boutique.myshopify.com)');
        }
        if (!str_contains($shop, '.')) {
            $shop .= '.myshopify.com';
        }
        if (!str_ends_with($shop, '.myshopify.com')) {
            throw new ShopifyException(
                "shopify.shop doit être le domaine technique *.myshopify.com (pas le nom de domaine public) : $shop"
            );
        }
        return $shop;
    }
}

<?php

declare(strict_types=1);

namespace SageConnector\Shopify\Http;

use RuntimeException;

final class CurlTransport implements HttpTransport
{
    /**
     * @param string|null $caBundle Chemin vers cacert.pem. Sous Windows, PHP n'a souvent pas de magasin de
     *                              certificats : sans lui, erreur cURL 60 « SSL certificate problem ».
     */
    public function __construct(
        private int $timeout = 60,
        private ?string $caBundle = null,
        private string $userAgent = 'SageShopifyConnector/1.0',
    ) {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Extension PHP cURL manquante : activez extension=curl dans php.ini');
        }
    }

    public function send(string $method, string $url, array $headers, ?string $body): HttpResponse
    {
        $ch = curl_init($url);
        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        $responseHeaders = [];

        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_USERAGENT => $this->userAgent,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        if ($this->caBundle !== null && $this->caBundle !== '') {
            $options[CURLOPT_CAINFO] = $this->caBundle;
        }
        curl_setopt_array($ch, $options);

        $result = curl_exec($ch);
        if ($result === false) {
            $error = curl_error($ch);
            $code = curl_errno($ch);
            curl_close($ch);
            $hint = $code === 60 || $code === 77
                ? ' — téléchargez https://curl.se/ca/cacert.pem et renseignez shopify.ca_bundle dans la config'
                : '';
            throw new RuntimeException("Erreur réseau cURL $code : $error$hint");
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return new HttpResponse($status, $responseHeaders, (string) $result);
    }
}

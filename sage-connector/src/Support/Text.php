<?php

declare(strict_types=1);

namespace SageConnector\Support;

/**
 * Utilitaires texte : encodage Sage -> UTF-8, clés de correspondance des références, formats.
 */
final class Text
{
    /**
     * Convertit une chaîne issue de Sage en UTF-8.
     * 'auto' : convertit depuis Windows-1252 uniquement si la chaîne n'est pas déjà de l'UTF-8 valide
     * (pdo_sqlsrv renvoie de l'UTF-8, pdo_odbc renvoie souvent du Windows-1252).
     */
    public static function toUtf8(?string $value, string $sourceEncoding = 'auto'): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if ($sourceEncoding === 'UTF-8') {
            return $value;
        }
        if ($sourceEncoding === 'auto') {
            if (mb_check_encoding($value, 'UTF-8')) {
                return $value;
            }
            $sourceEncoding = 'Windows-1252';
        }
        $converted = @mb_convert_encoding($value, 'UTF-8', $sourceEncoding);
        return is_string($converted) ? $converted : $value;
    }

    /** Clé de correspondance Sage <-> Shopify : trim + majuscules. */
    public static function refKey(string $reference): string
    {
        return mb_strtoupper(trim($reference), 'UTF-8');
    }

    /** Nettoie une désignation : espaces multiples, espaces de bord. */
    public static function cleanLabel(string $label): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $label));
    }

    /** Montant décimal sans séparateur de milliers, ex. 10710.000 (format attendu par Shopify). */
    public static function decimal(float $value, int $decimals): string
    {
        return number_format($value, $decimals, '.', '');
    }

    /** UUID v4 (clé d'idempotence Shopify). */
    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}

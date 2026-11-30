<?php

declare(strict_types=1);

namespace SageConnector\Support;

use RuntimeException;

/**
 * Écrit un CSV lisible directement dans Excel (version française) : UTF-8 avec BOM, séparateur « ; ».
 */
final class CsvWriter
{
    /**
     * @param list<string>               $header
     * @param iterable<list<scalar|null>> $rows
     */
    public static function write(string $path, array $header, iterable $rows): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Impossible de créer le dossier $dir");
        }
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException("Impossible d'écrire $path");
        }
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, $header, ';', '"', '');
        foreach ($rows as $row) {
            fputcsv($handle, array_map(static fn ($v) => $v === null ? '' : (string) $v, $row), ';', '"', '');
        }
        fclose($handle);
    }
}

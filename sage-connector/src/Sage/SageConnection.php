<?php

declare(strict_types=1);

namespace SageConnector\Sage;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Ouvre la connexion PDO vers la base SQL Server de Sage 100cloud. Le connecteur ne fait QUE des SELECT.
 *
 * Deux pilotes possibles sous Windows :
 *  - pdo_sqlsrv (recommandé) : 'sqlsrv:Server=localhost\SAGE100;Database=SONO_STORE;TrustServerCertificate=1'
 *  - pdo_odbc  (DSN existant) : 'odbc:SONO_STORE'
 *    ⚠ un PHP 64 bits ne voit que les DSN créés dans l'administrateur ODBC 64 bits.
 */
final class SageConnection
{
    public static function create(string $dsn, ?string $user, ?string $password): PDO
    {
        $driver = strtolower((string) strstr($dsn, ':', true));
        if ($driver === '' || !in_array($driver, PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException(sprintf(
                "Pilote PDO '%s' non disponible dans ce PHP (%d bits). Pilotes chargés : %s.\n"
                . 'Activez extension=pdo_sqlsrv (ou extension=pdo_odbc) dans le php.ini utilisé par le connecteur.',
                $driver,
                PHP_INT_SIZE * 8,
                implode(', ', PDO::getAvailableDrivers()) ?: 'aucun'
            ));
        }

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            // Noms de colonnes en MAJUSCULES quel que soit le pilote : le code ne dépend pas de la casse
            PDO::ATTR_CASE => PDO::CASE_UPPER,
        ];
        if ($driver === 'sqlsrv' && defined('PDO::SQLSRV_ATTR_ENCODING')) {
            $options[constant('PDO::SQLSRV_ATTR_ENCODING')] = constant('PDO::SQLSRV_ENCODING_UTF8');
        }

        try {
            $pdo = new PDO($dsn, $user ?: null, $password ?: null, $options);
        } catch (PDOException $e) {
            throw new RuntimeException('Connexion à la base Sage impossible (' . $dsn . ') : ' . $e->getMessage(), 0, $e);
        }

        if ($driver === 'sqlsrv' || $driver === 'odbc') {
            // Lecture sans poser de verrous sur les tables Sage (aucun blocage des utilisateurs Sage)
            try {
                $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ UNCOMMITTED');
            } catch (PDOException) {
                // non bloquant
            }
        }
        return $pdo;
    }
}

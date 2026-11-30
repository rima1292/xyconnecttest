<?php

declare(strict_types=1);

/**
 * Connecteur Sage 100cloud -> Shopify — point d'entrée ligne de commande.
 * Exemple : php bin\sync.php run --dry-run
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Ce script s'exécute uniquement en ligne de commande.\n");
}
if (PHP_VERSION_ID < 80100) {
    fwrite(STDERR, 'PHP 8.1 minimum requis (version actuelle : ' . PHP_VERSION . ")\n");
    exit(2);
}
foreach (['pdo', 'mbstring', 'json', 'curl'] as $extension) {
    if (!extension_loaded($extension)) {
        fwrite(STDERR, "Extension PHP manquante : $extension (activez-la dans php.ini)\n");
        exit(2);
    }
}

date_default_timezone_set(getenv('SYNC_TIMEZONE') ?: 'Africa/Tunis');
set_time_limit(0);
ini_set('memory_limit', '1024M');

require dirname(__DIR__) . '/src/autoload.php';

exit((new SageConnector\Cli\Application(dirname(__DIR__)))->run($argv));

<?php

declare(strict_types=1);

namespace SageConnector\Sync;

/**
 * Options d'un lancement (ligne de commande).
 */
final class SyncOptions
{
    /** @param list<string> $skus limiter la synchro à quelques références (tests) */
    public function __construct(
        public readonly bool $dryRun = false,
        public readonly bool $prices = true,
        public readonly bool $stock = true,
        public readonly array $skus = [],
        /** Ignore les garde-fous (variation de prix, mise à zéro massive du stock) */
        public readonly bool $force = false,
    ) {
    }
}

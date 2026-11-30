<?php

declare(strict_types=1);

namespace SageConnector\Sage;

/**
 * Stock d'une référence, cumulé sur les dépôts configurés, avec le détail des quantités Sage.
 */
final class SageStock
{
    public function __construct(
        public readonly string $reference,
        /** AS_QteSto : stock réel */
        public readonly float $onHand,
        /** AS_QteRes : réservé (commandes clients Sage) */
        public readonly float $reserved,
        /** AS_QtePrepa : en préparation (BL / préparations de livraison) */
        public readonly float $preparing,
        /** AS_QteCom : commandé fournisseur */
        public readonly float $ordered,
    ) {
    }

    /**
     * Quantité selon le mode XYConnect :
     *  - real      : stock réel
     *  - available : réel - réservé - en préparation  (recommandé : évite la survente)
     *  - forecast  : disponible + commandé fournisseur (à terme)
     */
    public function quantity(string $mode): float
    {
        return match ($mode) {
            'real' => $this->onHand,
            'available' => $this->onHand - $this->reserved - $this->preparing,
            'forecast' => $this->onHand - $this->reserved - $this->preparing + $this->ordered,
            default => throw new \InvalidArgumentException("Mode de stock inconnu : $mode (real|available|forecast)"),
        };
    }
}

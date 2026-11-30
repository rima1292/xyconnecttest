<?php

declare(strict_types=1);

namespace SageConnector\Sync;

/**
 * Résultat d'une synchronisation : compteurs + lignes détaillées pour les rapports CSV.
 */
final class SyncReport
{
    /** @var array<string, int> */
    private array $counters = [];

    /** @var list<array{0:string,1:string,2:string,3:string,4:string,5:string,6:string}> */
    public array $changes = [];
    /** @var list<array{0:string,1:string,2:string,3:string}> */
    public array $unmatchedShopify = [];
    /** @var list<array{0:string,1:string,2:string,3:string}> */
    public array $missingInShopify = [];
    /** @var list<array{0:string,1:string,2:string}> */
    public array $duplicates = [];

    /** @var array<string, true> SKU dont le prix a été bloqué par le garde-fou (prix barré non modifié non plus) */
    public array $blockedSkus = [];

    public bool $aborted = false;
    public ?string $abortReason = null;
    public float $startedAt;
    public ?float $finishedAt = null;

    public function __construct(public readonly bool $dryRun)
    {
        $this->startedAt = microtime(true);
    }

    public function inc(string $counter, int $by = 1): void
    {
        $this->counters[$counter] = ($this->counters[$counter] ?? 0) + $by;
    }

    public function get(string $counter): int
    {
        return $this->counters[$counter] ?? 0;
    }

    /** @return array<string, int> */
    public function counters(): array
    {
        ksort($this->counters);
        return $this->counters;
    }

    public function addChange(string $sku, string $product, string $field, string $before, string $after, string $status, string $message = ''): void
    {
        $this->changes[] = [$sku, $product, $field, $before, $after, $status, $message];
    }

    public function duration(): float
    {
        return round(($this->finishedAt ?? microtime(true)) - $this->startedAt, 1);
    }

    public function hasErrors(): bool
    {
        return $this->aborted || $this->get('erreurs_prix') > 0 || $this->get('erreurs_stock') > 0;
    }

    /** Résumé lisible pour le journal. */
    public function summary(): string
    {
        $labels = [
            'variantes_shopify' => 'variantes Shopify',
            'articles_sage' => 'articles Sage',
            'correspondances' => 'correspondances SKU',
            'prix_modifies' => 'prix modifiés',
            'prix_identiques' => 'prix inchangés',
            'prix_bloques' => 'prix bloqués (garde-fou)',
            'prix_ignores' => 'prix ignorés',
            'erreurs_prix' => 'erreurs prix',
            'stocks_modifies' => 'stocks modifiés',
            'stocks_identiques' => 'stocks inchangés',
            'stocks_ignores' => 'stocks ignorés',
            'stocks_concurrents' => 'stocks reportés (vente en cours)',
            'suivi_active' => 'suivi de stock activé',
            'erreurs_stock' => 'erreurs stock',
            'sans_correspondance' => 'variantes sans article Sage',
            'sans_sku' => 'variantes sans SKU',
            'doublons_sku' => 'SKU en double',
            'exclues_tag' => 'variantes exclues (tag)',
        ];
        $parts = [];
        foreach ($labels as $key => $label) {
            if (isset($this->counters[$key])) {
                $parts[] = $this->counters[$key] . ' ' . $label;
            }
        }
        $prefix = $this->dryRun ? '[SIMULATION — aucune écriture] ' : '';
        if ($this->aborted) {
            $prefix .= '[INTERROMPU : ' . $this->abortReason . '] ';
        }
        return $prefix . implode(', ', $parts) . sprintf(' — durée %.1f s', $this->duration());
    }

    /** @return array<string, mixed> pour var/state.json */
    public function toArray(): array
    {
        return [
            'date' => date(DATE_ATOM, (int) $this->startedAt),
            'simulation' => $this->dryRun,
            'interrompu' => $this->aborted,
            'raison' => $this->abortReason,
            'duree_s' => $this->duration(),
            'compteurs' => $this->counters(),
        ];
    }
}

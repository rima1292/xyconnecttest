<?php

declare(strict_types=1);

namespace SageConnector\Support;

use RuntimeException;

/**
 * Petit stockage clé/valeur JSON (dernière synchronisation, etc.) dans var/state.json.
 */
final class StateStore
{
    public function __construct(private string $path)
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->all()[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $state = $this->all();
        $state[$key] = $value;
        $dir = dirname($this->path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || file_put_contents($this->path, $json, LOCK_EX) === false) {
            throw new RuntimeException("Impossible d'écrire le fichier d'état : {$this->path}");
        }
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        if (!is_file($this->path)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($this->path), true);
        return is_array($data) ? $data : [];
    }
}

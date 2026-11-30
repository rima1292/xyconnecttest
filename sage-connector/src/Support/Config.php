<?php

declare(strict_types=1);

namespace SageConnector\Support;

use InvalidArgumentException;

/**
 * Accès en lecture à la configuration (tableau PHP) avec notation pointée : get('sage.dsn').
 */
final class Config
{
    /** @param array<string, mixed> $data */
    public function __construct(private array $data)
    {
    }

    public static function fromFile(string $path): self
    {
        if (!is_file($path)) {
            throw new InvalidArgumentException(
                "Fichier de configuration introuvable : $path\n"
                . "Copiez config/config.dist.php vers config/config.php puis adaptez-le."
            );
        }
        $data = require $path;
        if (!is_array($data)) {
            throw new InvalidArgumentException("Le fichier $path doit retourner un tableau PHP.");
        }
        return new self($data);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $node = $this->data;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($node) || !array_key_exists($segment, $node)) {
                return $default;
            }
            $node = $node[$segment];
        }
        return $node;
    }

    public function require(string $key): mixed
    {
        $value = $this->get($key);
        if ($value === null || $value === '') {
            throw new InvalidArgumentException("Paramètre de configuration obligatoire manquant : $key");
        }
        return $value;
    }

    public function bool(string $key, bool $default = false): bool
    {
        return (bool) $this->get($key, $default);
    }

    public function int(string $key, int $default = 0): int
    {
        return (int) $this->get($key, $default);
    }

    /** @return array<mixed> */
    public function array(string $key, array $default = []): array
    {
        $value = $this->get($key, $default);
        return is_array($value) ? $value : $default;
    }

    /** Retourne une copie de la config avec une valeur surchargée (utile pour les options CLI / tests). */
    public function with(string $key, mixed $value): self
    {
        $data = $this->data;
        $node = &$data;
        foreach (explode('.', $key) as $segment) {
            if (!isset($node[$segment]) || !is_array($node[$segment])) {
                $node[$segment] = [];
            }
            $node = &$node[$segment];
        }
        $node = $value;
        unset($node);
        return new self($data);
    }
}

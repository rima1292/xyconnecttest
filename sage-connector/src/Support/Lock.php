<?php

declare(strict_types=1);

namespace SageConnector\Support;

use RuntimeException;

/**
 * Verrou exclusif (flock) : empêche deux synchronisations de tourner en même temps
 * (ex. tâche planifiée qui se chevauche avec un lancement manuel).
 * Le verrou est libéré automatiquement par l'OS si le processus plante.
 */
final class Lock
{
    /** @var resource|null */
    private $handle = null;

    public function __construct(private string $path)
    {
    }

    public function acquire(): bool
    {
        $dir = dirname($this->path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $handle = @fopen($this->path, 'c+');
        if ($handle === false) {
            throw new RuntimeException("Impossible d'ouvrir le fichier de verrou : {$this->path}");
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return false;
        }
        ftruncate($handle, 0);
        fwrite($handle, (string) getmypid() . ' ' . date('c'));
        fflush($handle);
        $this->handle = $handle;
        return true;
    }

    public function release(): void
    {
        if ($this->handle !== null) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}

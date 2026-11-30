<?php

declare(strict_types=1);

namespace SageConnector\Support;

/**
 * Logger fichier + console.
 * - Un fichier par jour : var/log/sync-YYYYMMDD.log
 * - Purge automatique des fichiers plus vieux que N jours
 * - Compteur d'erreurs/avertissements pour le code retour du script
 */
final class Logger
{
    public const DEBUG = 10;
    public const INFO = 20;
    public const WARNING = 30;
    public const ERROR = 40;

    private const NAMES = [10 => 'DEBUG', 20 => 'INFO', 30 => 'WARN', 40 => 'ERROR'];

    private int $errorCount = 0;
    private int $warningCount = 0;

    public function __construct(
        private ?string $directory,
        private int $consoleLevel = self::INFO,
        private int $fileLevel = self::DEBUG,
        private int $retentionDays = 30,
        private bool $console = true,
    ) {
        if ($this->directory !== null) {
            if (!is_dir($this->directory)) {
                @mkdir($this->directory, 0775, true);
            }
            $this->purge();
        }
    }

    public function debug(string $message): void
    {
        $this->log(self::DEBUG, $message);
    }

    public function info(string $message): void
    {
        $this->log(self::INFO, $message);
    }

    public function warning(string $message): void
    {
        $this->warningCount++;
        $this->log(self::WARNING, $message);
    }

    public function error(string $message): void
    {
        $this->errorCount++;
        $this->log(self::ERROR, $message);
    }

    public function errorCount(): int
    {
        return $this->errorCount;
    }

    public function warningCount(): int
    {
        return $this->warningCount;
    }

    public function setConsoleLevel(int $level): void
    {
        $this->consoleLevel = $level;
    }

    private function log(int $level, string $message): void
    {
        $line = sprintf('%s [%s] %s', date('Y-m-d H:i:s'), self::NAMES[$level], $message);

        if ($this->console && $level >= $this->consoleLevel) {
            $stream = $level >= self::WARNING ? STDERR : STDOUT;
            fwrite($stream, $line . PHP_EOL);
        }
        if ($this->directory !== null && $level >= $this->fileLevel) {
            @file_put_contents(
                $this->directory . DIRECTORY_SEPARATOR . 'sync-' . date('Ymd') . '.log',
                $line . PHP_EOL,
                FILE_APPEND | LOCK_EX
            );
        }
    }

    private function purge(): void
    {
        if ($this->retentionDays <= 0) {
            return;
        }
        $limit = time() - $this->retentionDays * 86400;
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . 'sync-*.log') ?: [] as $file) {
            if (@filemtime($file) < $limit) {
                @unlink($file);
            }
        }
    }
}

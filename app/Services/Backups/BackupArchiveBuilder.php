<?php

namespace App\Services\Backups;

use App\Models\BackupRun;
use ZipArchive;

class BackupArchiveBuilder
{
    public function __construct(private readonly DatabaseDumpExporter $databaseExporter) {}

    public function build(BackupRun $run, string $workspace, bool $encrypt): string
    {
        if (! class_exists(ZipArchive::class)) {
            throw new BackupException('The PHP Zip extension is required to create backup archives.');
        }
        if ($encrypt && ! $this->encryptionAvailable()) {
            throw new BackupException('Backup encryption is enabled but BACKUP_ENCRYPTION_KEY is not configured.');
        }

        $archivePath = $workspace.DIRECTORY_SEPARATOR.$run->identifier.'.zip';
        $zip = new ZipArchive;
        if ($zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new BackupException('The backup archive could not be created.');
        }

        $manifest = [
            'format' => 1,
            'identifier' => $run->identifier,
            'type' => $run->type,
            'created_at' => $run->started_at->toIso8601String(),
            'laravel_version' => app()->version(),
            'database_driver' => null,
            'contents' => [],
            'encrypted' => $encrypt,
        ];

        try {
            if ($encrypt) {
                $zip->setPassword((string) config('backups.encryption_key'));
            }

            if ($run->type === 'database') {
                $dumpPath = $workspace.DIRECTORY_SEPARATOR.'database.sql';
                $dump = $this->databaseExporter->export($dumpPath);
                $entryName = $dump['driver'] === 'sqlite' ? 'database.sqlite' : 'database.sql';
                $this->addFile($zip, $dump['file'], $entryName, $encrypt);
                $manifest['database_driver'] = $dump['driver'];
                $manifest['contents'][] = $entryName;
            } else {
                $manifest['contents'] = $this->addStorageFiles($zip, $encrypt);
            }

            $manifestContents = json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
            if (! $zip->addFromString('manifest.json', $manifestContents)) {
                throw new BackupException('The backup manifest could not be added to the archive.');
            }
            if ($encrypt && ! $zip->setEncryptionName('manifest.json', ZipArchive::EM_AES_256)) {
                throw new BackupException('The PHP Zip extension cannot encrypt backup archive entries.');
            }
            if (! $zip->close()) {
                throw new BackupException('The backup archive could not be finalized.');
            }
        } catch (\Throwable $exception) {
            $zip->close();
            throw $exception;
        }

        $verification = new ZipArchive;
        if ($verification->open($archivePath, ZipArchive::CHECKCONS) !== true) {
            throw new BackupException('The generated backup archive failed its integrity check.');
        }
        if ($encrypt) {
            $verification->setPassword((string) config('backups.encryption_key'));
        }
        $verifiedManifest = $verification->getFromName('manifest.json');
        $verification->close();

        if ($verifiedManifest !== $manifestContents) {
            throw new BackupException('The generated backup archive failed its manifest verification.');
        }

        return $archivePath;
    }

    public function encryptionKeyAvailable(): bool
    {
        $key = config('backups.encryption_key');

        return is_string($key) && strlen($key) >= 32 && extension_loaded('openssl');
    }

    public function encryptionAvailable(): bool
    {
        return class_exists(ZipArchive::class)
            && $this->encryptionKeyAvailable()
            && defined('ZipArchive::EM_AES_256')
            && method_exists(ZipArchive::class, 'setEncryptionName');
    }

    private function addStorageFiles(ZipArchive $zip, bool $encrypt): array
    {
        $roots = config('backups.storage_roots', []);
        $contents = [];
        $includedFiles = [];

        foreach ($roots as $archiveRoot => $relativeSourceRoot) {
            $sourceRoot = storage_path($relativeSourceRoot);
            if (! is_dir($sourceRoot) || $this->containsSymlink($sourceRoot)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($sourceRoot, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
            );
            foreach ($iterator as $file) {
                if (! $file->isFile() || $file->isLink()) {
                    continue;
                }

                $relativePath = str_replace(
                    DIRECTORY_SEPARATOR,
                    '/',
                    substr($file->getPathname(), strlen($sourceRoot) + 1),
                );
                if ($this->isRegenerablePath($relativePath)) {
                    continue;
                }

                $realPath = realpath($file->getPathname());
                if ($realPath === false || isset($includedFiles[$realPath])) {
                    continue;
                }
                $includedFiles[$realPath] = true;
                $entryName = $archiveRoot.'/'.$relativePath;
                $this->addFile($zip, $file->getPathname(), $entryName, $encrypt);
                $contents[] = $entryName;
            }
        }

        return $contents;
    }

    private function isRegenerablePath(string $relativePath): bool
    {
        foreach (explode('/', strtolower($relativePath)) as $segment) {
            if (in_array($segment, ['cache', 'caches', 'sessions', 'logs', 'tmp', 'temp'], true)
                || str_ends_with($segment, '.tmp')
                || str_ends_with($segment, '.part')) {
                return true;
            }
        }

        return false;
    }

    private function containsSymlink(string $path): bool
    {
        $current = $path;
        while ($current !== dirname($current)) {
            if (is_link($current)) {
                return true;
            }
            $current = dirname($current);
        }

        return false;
    }

    private function addFile(ZipArchive $zip, string $source, string $entryName, bool $encrypt): void
    {
        if (! $zip->addFile($source, $entryName)) {
            throw new BackupException('A file could not be added to the backup archive.');
        }
        if ($encrypt && ! $zip->setEncryptionName($entryName, ZipArchive::EM_AES_256)) {
            throw new BackupException('The PHP Zip extension cannot encrypt backup archive entries.');
        }
    }
}

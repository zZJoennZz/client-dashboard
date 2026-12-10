<?php

namespace App\Services\Backups;

use App\Models\BackupRun;
use ZipArchive;

class BackupRestorer
{
    public function __construct(private readonly DatabaseDumpExporter $databaseExporter) {}

    /**
     * @return array{valid: bool, type: string, file_count: int, database_driver: ?string, encrypted: bool}
     */
    public function inspect(BackupRun $run, string $archivePath): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new BackupException('The PHP Zip extension is required to inspect backup archives.');
        }
        if (! is_file($archivePath) || ! is_readable($archivePath)) {
            throw new BackupException('The selected backup archive is unavailable.');
        }

        $zip = new ZipArchive;
        if ($zip->open($archivePath, ZipArchive::CHECKCONS) !== true) {
            throw new BackupException('The selected backup archive is invalid or corrupted.');
        }

        try {
            if ($run->encrypted) {
                $key = config('backups.encryption_key');
                if (! is_string($key) || $key === '' || ! $zip->setPassword($key)) {
                    throw new BackupException('The backup encryption key is unavailable or invalid.');
                }
            }

            $manifestContents = $zip->getFromName('manifest.json');
            if (! is_string($manifestContents)) {
                throw new BackupException('The backup manifest is missing or cannot be decrypted.');
            }
            try {
                $manifest = json_decode($manifestContents, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new BackupException('The backup manifest is invalid.', previous: $exception);
            }

            if (! is_array($manifest)
                || ($manifest['format'] ?? null) !== 1
                || ($manifest['identifier'] ?? null) !== $run->identifier
                || ($manifest['type'] ?? null) !== $run->type
                || ($manifest['encrypted'] ?? null) !== $run->encrypted
                || ! is_array($manifest['contents'] ?? null)
                || ! array_is_list($manifest['contents'])) {
                throw new BackupException('The backup manifest is incompatible with its backup record or format.');
            }

            $contents = $manifest['contents'];
            if (count(array_filter($contents, 'is_string')) !== count($contents)) {
                throw new BackupException('The backup manifest contains an invalid entry.');
            }
            if (count($contents) !== count(array_unique($contents)) || in_array('manifest.json', $contents, true)) {
                throw new BackupException('The backup manifest contains duplicate or reserved archive paths.');
            }
            if (isset($manifest['laravel_version'])
                && (! is_string($manifest['laravel_version'])
                    || explode('.', $manifest['laravel_version'])[0] !== explode('.', app()->version())[0])) {
                throw new BackupException('The backup was created by an incompatible Laravel application version.');
            }

            $entries = [];
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = $zip->getNameIndex($index);
                if (! is_string($name) || isset($entries[$name])) {
                    throw new BackupException('The backup archive contains duplicate or invalid entries.');
                }
                $this->assertSafeEntryName($name);
                if ($this->isSymlink($zip, $index)) {
                    throw new BackupException('The backup archive contains a symbolic link.');
                }
                $entries[$name] = true;
                $this->verifyEntryReadable($zip, $name);
            }

            $expectedEntries = array_fill_keys([...$contents, 'manifest.json'], true);
            if (array_keys($entries) !== array_keys($expectedEntries)) {
                $actualNames = array_keys($entries);
                sort($actualNames);
                $expectedNames = array_keys($expectedEntries);
                sort($expectedNames);
                if ($actualNames !== $expectedNames) {
                    throw new BackupException('The archive entries do not match the backup manifest.');
                }
            }

            $driver = null;
            if ($run->type === 'database') {
                $driver = $manifest['database_driver'] ?? null;
                if (! is_string($driver) || count($contents) !== 1) {
                    throw new BackupException('The database backup manifest is incomplete.');
                }
                $expectedFilename = $driver === 'sqlite' ? 'database.sqlite' : 'database.sql';
                if ($contents[0] !== $expectedFilename) {
                    throw new BackupException('The database backup payload does not match its declared driver.');
                }
                $this->assertCompatibleDriver($driver);
            } elseif ($run->type === 'storage') {
                foreach ($contents as $entryName) {
                    $this->storageDestination($entryName);
                }
            } else {
                throw new BackupException('This backup type cannot be restored.');
            }

            return [
                'valid' => true,
                'type' => $run->type,
                'file_count' => count($contents),
                'database_driver' => $driver,
                'encrypted' => $run->encrypted,
            ];
        } finally {
            $zip->close();
        }
    }

    /**
     * @return array{type: string, restored_files: int, database_driver: ?string}
     */
    public function restore(BackupRun $run, string $archivePath, string $workspace): array
    {
        $inspection = $this->inspect($run, $archivePath);
        $zip = new ZipArchive;
        if ($zip->open($archivePath, ZipArchive::CHECKCONS) !== true) {
            throw new BackupException('The selected backup archive is invalid or corrupted.');
        }
        if ($run->encrypted) {
            $zip->setPassword((string) config('backups.encryption_key'));
        }

        try {
            $manifest = json_decode((string) $zip->getFromName('manifest.json'), true, 512, JSON_THROW_ON_ERROR);
            if ($run->type === 'database') {
                $extension = $inspection['database_driver'] === 'sqlite' ? '.sqlite' : '.sql';
                $source = $workspace.DIRECTORY_SEPARATOR.'database-'.hash('sha256', $run->identifier).$extension;
                $this->copyEntry($zip, $manifest['contents'][0], $source);
                $this->databaseExporter->restore($source, $inspection['database_driver']);

                return ['type' => 'database', 'restored_files' => 1, 'database_driver' => $inspection['database_driver']];
            }

            $restored = 0;
            foreach ($manifest['contents'] as $entryName) {
                $destination = $this->storageDestination($entryName);
                $this->assertSafeDestination($destination['root'], $destination['path']);
                $this->writeStorageEntry($zip, $entryName, $destination['path']);
                $restored++;
            }

            return ['type' => 'storage', 'restored_files' => $restored, 'database_driver' => null];
        } finally {
            $zip->close();
        }
    }

    private function assertCompatibleDriver(string $backupDriver): void
    {
        $currentDriver = app('db')->connection(
            config('backups.database_connection') ?: config('database.default'),
        )->getDriverName();
        $compatible = $currentDriver === $backupDriver
            || in_array([$currentDriver, $backupDriver], [['mysql', 'mariadb'], ['mariadb', 'mysql']], true);
        if (! $compatible) {
            throw new BackupException('The backup database driver is not compatible with the configured database.');
        }
        if (! ($this->databaseExporter->capability()['restore_available'] ?? false)) {
            throw new BackupException('The required database restore utility is unavailable on this hosting account.');
        }
    }

    private function assertSafeEntryName(string $name): void
    {
        if ($name === '' || str_contains($name, "\0") || str_contains($name, '\\')
            || str_starts_with($name, '/') || preg_match('/^[A-Za-z]:/', $name)) {
            throw new BackupException('The backup archive contains an unsafe path.');
        }
        foreach (explode('/', $name) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new BackupException('The backup archive contains an unsafe path.');
            }
        }
    }

    private function isSymlink(ZipArchive $zip, int $index): bool
    {
        if (! defined('ZipArchive::OPSYS_UNIX') || ! method_exists($zip, 'getExternalAttributesIndex')) {
            return false;
        }
        $opsys = 0;
        $attributes = 0;
        if (! $zip->getExternalAttributesIndex($index, $opsys, $attributes) || $opsys !== ZipArchive::OPSYS_UNIX) {
            return false;
        }

        return (($attributes >> 16) & 0170000) === 0120000;
    }

    private function verifyEntryReadable(ZipArchive $zip, string $name): void
    {
        $stream = $zip->getStream($name);
        if (! is_resource($stream)) {
            throw new BackupException('A backup archive entry could not be decrypted or read.');
        }
        try {
            while (! feof($stream)) {
                if (fread($stream, 1024 * 1024) === false) {
                    throw new BackupException('A backup archive entry failed its integrity check.');
                }
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * @return array{root: string, path: string}
     */
    private function storageDestination(string $entryName): array
    {
        $this->assertSafeEntryName($entryName);
        foreach (config('backups.storage_roots', []) as $archiveRoot => $relativeSourceRoot) {
            if ($entryName === $archiveRoot || str_starts_with($entryName, $archiveRoot.'/')) {
                $relative = ltrim(substr($entryName, strlen($archiveRoot)), '/');
                if ($relative === '') {
                    break;
                }
                $sourceRoot = storage_path($relativeSourceRoot);

                return [
                    'root' => rtrim($sourceRoot, DIRECTORY_SEPARATOR),
                    'path' => rtrim($sourceRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR
                        .str_replace('/', DIRECTORY_SEPARATOR, $relative),
                ];
            }
        }

        throw new BackupException('The storage backup contains a path outside the configured upload directories.');
    }

    private function assertSafeDestination(string $root, string $path): void
    {
        $root = rtrim($root, DIRECTORY_SEPARATOR);
        if ($root === '' || ! str_starts_with($path, $root.DIRECTORY_SEPARATOR)) {
            throw new BackupException('The storage backup destination is invalid.');
        }

        $ancestor = dirname($root);
        while ($ancestor !== dirname($ancestor)) {
            if (is_link($ancestor)) {
                throw new BackupException('The storage backup destination contains a symbolic link.');
            }
            $ancestor = dirname($ancestor);
        }
        $current = $root;
        if (is_link($current)) {
            throw new BackupException('The storage backup destination contains a symbolic link.');
        }
        $relative = substr($path, strlen($root) + 1);
        $segments = explode(DIRECTORY_SEPARATOR, $relative);
        foreach ($segments as $index => $segment) {
            $current .= DIRECTORY_SEPARATOR.$segment;
            if (is_link($current)) {
                throw new BackupException('The storage backup destination contains a symbolic link.');
            }
            if ($index < count($segments) - 1 && file_exists($current) && ! is_dir($current)) {
                throw new BackupException('A storage backup parent path is not a directory.');
            }
        }

        if (file_exists($path) && ! is_file($path)) {
            throw new BackupException('A storage backup file destination is not a regular file.');
        }
    }

    private function writeStorageEntry(ZipArchive $zip, string $entryName, string $destination): void
    {
        $directory = dirname($destination);
        if (! is_dir($directory) && ! mkdir($directory, 0750, true) && ! is_dir($directory)) {
            throw new BackupException('The storage backup destination directory could not be created.');
        }
        $root = null;
        foreach (config('backups.storage_roots', []) as $archiveRoot => $relativeSourceRoot) {
            if (str_starts_with($entryName, $archiveRoot.'/')) {
                $root = rtrim(storage_path($relativeSourceRoot), DIRECTORY_SEPARATOR);
                break;
            }
        }
        if ($root === null) {
            throw new BackupException('The storage backup destination is invalid.');
        }
        $this->assertSafeDestination($root, $destination);
        $temporary = $destination.'.restore-'.bin2hex(random_bytes(8));
        $this->copyEntry($zip, $entryName, $temporary);
        if (! chmod($temporary, 0640)) {
            if (is_file($temporary) && ! unlink($temporary)) {
                throw new BackupException('A restored storage file could not be protected or its temporary file removed.');
            }
            throw new BackupException('A restored storage file could not be protected with private permissions.');
        }
        if (! rename($temporary, $destination)) {
            if (is_file($temporary) && ! unlink($temporary)) {
                throw new BackupException('A restored storage file could not be installed and its temporary file removed.');
            }
            throw new BackupException('A restored storage file could not be safely installed.');
        }
    }

    private function copyEntry(ZipArchive $zip, string $entryName, string $destination): void
    {
        $input = $zip->getStream($entryName);
        if (! is_resource($input)) {
            throw new BackupException('A backup archive entry could not be read.');
        }
        $output = fopen($destination, 'xb');
        if (! is_resource($output)) {
            fclose($input);
            throw new BackupException('A backup archive entry could not be staged in the protected workspace.');
        }

        try {
            if (stream_copy_to_stream($input, $output) === false || ! fflush($output)) {
                throw new BackupException('A backup archive entry could not be written completely.');
            }
        } finally {
            fclose($input);
            fclose($output);
        }
    }
}

<?php

namespace App\Services\Backups;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class DatabaseDumpExporter
{
    /**
     * Export the configured database to a native, restorable dump file.
     *
     * @return array{file: string, driver: string}
     */
    public function export(string $destination): array
    {
        $connectionName = config('backups.database_connection') ?: config('database.default');
        $connection = app('db')->connection($connectionName);
        $driver = $connection->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $this->exportMysql($connection, $destination);

            return ['file' => $destination, 'driver' => $driver];
        }

        if ($driver === 'pgsql') {
            $this->exportPostgres($connection, $destination);

            return ['file' => $destination, 'driver' => $driver];
        }

        if ($driver === 'sqlite') {
            $sqliteDestination = preg_replace('/\.sql$/', '.sqlite', $destination) ?: $destination.'.sqlite';
            $this->exportSqlite($connection, $sqliteDestination);

            return ['file' => $sqliteDestination, 'driver' => $driver];
        }

        throw new BackupException('Automated database exports are not supported for the configured database driver.');
    }

    /**
     * @return array{available: bool, driver: string, utility: ?string, restore_available: bool, restore_utility: ?string}
     */
    public function capability(): array
    {
        $connectionName = config('backups.database_connection') ?: config('database.default');
        $connection = app('db')->connection($connectionName);
        $driver = $connection->getDriverName();
        $exportBinary = match ($driver) {
            'mysql', 'mariadb' => config('backups.mysql_dump_binary'),
            'pgsql' => config('backups.postgres_dump_binary'),
            'sqlite' => null,
            default => null,
        };
        $restoreBinary = match ($driver) {
            'mysql', 'mariadb' => config('backups.mysql_client_binary'),
            'pgsql' => config('backups.postgres_client_binary'),
            'sqlite' => null,
            default => null,
        };

        if ($driver === 'sqlite') {
            $databasePath = $connection->getDatabaseName();
            $available = class_exists(\SQLite3::class)
                && in_array('sqlite', \PDO::getAvailableDrivers(), true)
                && $databasePath !== ':memory:'
                && is_file($databasePath);
            $restoreAvailable = $available && is_writable(dirname($databasePath));

            return [
                'available' => $available,
                'driver' => $driver,
                'utility' => 'PHP SQLite3',
                'restore_available' => $restoreAvailable,
                'restore_utility' => 'PHP SQLite3',
            ];
        }

        $finder = new ExecutableFinder;
        $resolvedExportBinary = is_string($exportBinary) && $exportBinary !== ''
            ? $finder->find($exportBinary)
            : null;
        $resolvedRestoreBinary = is_string($restoreBinary) && $restoreBinary !== ''
            ? $finder->find($restoreBinary)
            : null;

        return [
            'available' => $resolvedExportBinary !== null && function_exists('proc_open'),
            'driver' => $driver,
            'utility' => $resolvedExportBinary === null ? null : basename($resolvedExportBinary),
            'restore_available' => $resolvedRestoreBinary !== null && function_exists('proc_open'),
            'restore_utility' => $resolvedRestoreBinary === null ? null : basename($resolvedRestoreBinary),
        ];
    }

    public function restore(string $source, string $driver): void
    {
        $connectionName = config('backups.database_connection') ?: config('database.default');
        $connection = app('db')->connection($connectionName);
        if ($connection->getDriverName() !== $driver
            && ! in_array([$connection->getDriverName(), $driver], [['mysql', 'mariadb'], ['mariadb', 'mysql']], true)) {
            throw new BackupException('The backup database driver is not compatible with the configured database.');
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $this->restoreMysql($source, $connectionName, $connection);

            return;
        }

        if ($driver === 'pgsql') {
            $this->restorePostgres($source, $connectionName, $connection);

            return;
        }

        if ($driver === 'sqlite') {
            $this->restoreSqlite($source, $connectionName, $connection);

            return;
        }

        throw new BackupException('Restoration is not supported for the configured database driver.');
    }

    private function restoreMysql(string $source, string $connectionName, Connection $connection): void
    {
        $database = config("database.connections.{$connectionName}");
        $binary = $this->requireBinary(config('backups.mysql_client_binary'));
        $optionFile = dirname($source).DIRECTORY_SEPARATOR.'.mysql-restore-'.bin2hex(random_bytes(8)).'.cnf';
        $clientOptions = ['[client]'];

        foreach (['host', 'port', 'user', 'password', 'socket', 'default-character-set'] as $key) {
            $configKey = match ($key) {
                'user' => 'username',
                'socket' => 'unix_socket',
                'default-character-set' => null,
                default => $key,
            };
            $value = $key === 'default-character-set' ? 'utf8mb4' : ($database[$configKey] ?? null);
            if ($value !== null && $value !== '') {
                $clientOptions[] = $key.'="'.$this->escapeMysqlOption((string) $value).'"';
            }
        }
        if (file_put_contents($optionFile, implode(PHP_EOL, $clientOptions).PHP_EOL, LOCK_EX) === false
            || ! @chmod($optionFile, 0600)) {
            @unlink($optionFile);
            throw new BackupException('Could not create a protected database client configuration file.');
        }

        try {
            $input = fopen($source, 'rb');
            if ($input === false) {
                throw new BackupException('The staged database backup could not be opened for restoration.');
            }
            $process = new Process([
                $binary,
                '--defaults-extra-file='.$optionFile,
                '--binary-mode=1',
                (string) ($database['database'] ?? $connection->getDatabaseName()),
            ]);
            $process->setTimeout(3600);
            try {
                $process->setInput($input);
                $process->run();
            } finally {
                fclose($input);
            }
            if (! $process->isSuccessful()) {
                $errorOutput = trim($process->getErrorOutput() ?: $process->getOutput());
                throw new BackupException(sprintf(
                    'The MariaDB/MySQL restore utility failed (exit code: %s)%s.',
                    $process->getExitCode() ?? 'unknown',
                    $errorOutput !== '' ? ': '.$errorOutput : '',
                ));
            }
        } finally {
            if (is_file($optionFile) && ! @unlink($optionFile)) {
                throw new BackupException('The protected database client configuration file could not be removed.');
            }
        }
    }

    private function restorePostgres(string $source, string $connectionName, Connection $connection): void
    {
        $database = config("database.connections.{$connectionName}");
        $binary = $this->requireBinary(config('backups.postgres_client_binary'));
        $arguments = [$binary, '--no-password', '--set=ON_ERROR_STOP=1', '--single-transaction'];
        foreach (['host' => '--host', 'port' => '--port', 'username' => '--username'] as $key => $option) {
            if (! empty($database[$key])) {
                $arguments[] = $option.'='.$database[$key];
            }
        }
        $arguments[] = '--dbname='.(string) ($database['database'] ?? $connection->getDatabaseName());
        $arguments[] = '--file='.$source;

        $process = new Process($arguments, null, [
            'PGPASSWORD' => (string) ($database['password'] ?? ''),
        ]);
        $process->setTimeout(3600);
        $process->run();
        if (! $process->isSuccessful()) {
            $errorOutput = trim($process->getErrorOutput() ?: $process->getOutput());
            throw new BackupException(sprintf(
                'The PostgreSQL restore utility failed (exit code: %s)%s.',
                $process->getExitCode() ?? 'unknown',
                $errorOutput !== '' ? ': '.$errorOutput : '',
            ));
        }
    }

    private function restoreSqlite(string $source, string $connectionName, Connection $connection): void
    {
        if (! class_exists(\SQLite3::class)) {
            throw new BackupException('The PHP SQLite3 extension is required for SQLite restoration.');
        }

        $destination = $connection->getDatabaseName();
        if ($destination === ':memory:' || ! is_file($source) || ! is_file($destination)) {
            throw new BackupException('SQLite restoration requires valid file-backed source and destination databases.');
        }

        $sourceDatabase = new \SQLite3($source, SQLITE3_OPEN_READONLY);
        try {
            $integrity = $sourceDatabase->querySingle('PRAGMA integrity_check');
            if ($integrity !== 'ok') {
                throw new BackupException('The SQLite backup failed its database integrity check.');
            }
            DB::purge($connectionName);
            $targetDatabase = new \SQLite3($destination);
            try {
                if (! $sourceDatabase->backup($targetDatabase)) {
                    throw new BackupException('The SQLite backup could not be restored to the configured database.');
                }
            } finally {
                $targetDatabase->close();
            }
        } finally {
            $sourceDatabase->close();
        }
    }

    private function exportMysql(Connection $connection, string $destination): void
    {
        $connectionName = config('backups.database_connection') ?: config('database.default');
        $database = config("database.connections.{$connectionName}");
        $binary = $this->requireBinary(config('backups.mysql_dump_binary'));
        $optionFile = dirname($destination).DIRECTORY_SEPARATOR.'.mysql-'.bin2hex(random_bytes(8)).'.cnf';
        $clientOptions = ['[client]'];

        foreach (['host', 'port', 'user', 'password', 'socket', 'default-character-set'] as $key) {
            $configKey = match ($key) {
                'user' => 'username',
                'socket' => 'unix_socket',
                'default-character-set' => null,
                default => $key,
            };
            $value = $key === 'default-character-set' ? 'utf8mb4' : ($database[$configKey] ?? null);
            if ($value !== null && $value !== '') {
                $clientOptions[] = $key.'="'.$this->escapeMysqlOption((string) $value).'"';
            }
        }
        $sslCaOption = defined('Pdo\\Mysql::ATTR_SSL_CA')
            ? constant('Pdo\\Mysql::ATTR_SSL_CA')
            : (defined('PDO::MYSQL_ATTR_SSL_CA') ? constant('PDO::MYSQL_ATTR_SSL_CA') : null);
        $sslCa = $sslCaOption === null ? null : ($database['options'][$sslCaOption] ?? null);
        if (is_string($sslCa) && $sslCa !== '') {
            $clientOptions[] = 'ssl-ca="'.$this->escapeMysqlOption($sslCa).'"';
        }

        if (file_put_contents($optionFile, implode(PHP_EOL, $clientOptions).PHP_EOL, LOCK_EX) === false) {
            throw new BackupException('Could not create a protected database client configuration file.');
        }

        if (app()->environment('local')) {
            logger()->debug('MySQL dump option file created', [
                'path' => $optionFile,
                'exists' => is_file($optionFile),
                'size' => filesize($optionFile),
                'contents' => preg_replace(
                    '/^password=.*$/m',
                    'password="[REDACTED]"',
                    file_get_contents($optionFile)
                ),
            ]);
        }

        if (! @chmod($optionFile, 0600)) {
            @unlink($optionFile);
            throw new BackupException('The protected database client configuration file permissions could not be set.');
        }

        try {
            $process = new Process([
                $binary,
                '--defaults-extra-file='.$optionFile,
                '--single-transaction',
                '--triggers',
                '--hex-blob',
                '--no-tablespaces',
                '--result-file='.$destination,
                (string) ($database['database'] ?? $connection->getDatabaseName()),
            ]);
            $process->setTimeout(3600);
            Log::debug('MySQL dump process diagnostics', [
                'binary' => $binary,
                'option_file' => $optionFile,
                'option_file_exists' => is_file($optionFile),
                'option_file_size' => is_file($optionFile) ? filesize($optionFile) : null,
                'destination' => $destination,
                'destination_directory' => dirname($destination),
                'destination_directory_exists' => is_dir(dirname($destination)),
                'destination_directory_writable' => is_writable(dirname($destination)),
                'working_directory' => getcwd(),
                'php_binary' => PHP_BINARY,
                'php_os_family' => PHP_OS_FAMILY,
                'command' => $process->getCommandLine(),
                'php_sapi' => PHP_SAPI,
                'path' => getenv('PATH'),
                'system_root' => getenv('SystemRoot'),
                'windir' => getenv('WINDIR'),
                'comspec' => getenv('ComSpec'),
                'temp' => getenv('TEMP'),
                'tmp' => getenv('TMP'),
            ]);
            $process->run();

            if (! $process->isSuccessful() || ! is_file($destination) || filesize($destination) === 0) {
                $errorOutput = trim($process->getErrorOutput() ?: $process->getOutput());
                throw new BackupException(sprintf(
                    'The MariaDB/MySQL dump utility failed (exit code: %s)%s. Check the hosting database client and credentials.',
                    $process->getExitCode() ?? 'unknown',
                    $errorOutput !== '' ? ': '.$errorOutput : ''
                ));
            }
        } finally {
            if (is_file($optionFile) && ! @unlink($optionFile)) {
                throw new BackupException('The protected database client configuration file could not be removed.');
            }
        }
    }

    private function exportPostgres(Connection $connection, string $destination): void
    {
        $connectionName = config('backups.database_connection') ?: config('database.default');
        $database = config("database.connections.{$connectionName}");
        $binary = $this->requireBinary(config('backups.postgres_dump_binary'));
        $arguments = [
            $binary,
            '--no-password',
            '--format=plain',
            '--no-owner',
            '--no-acl',
            '--clean',
            '--if-exists',
            '--file='.$destination,
        ];

        foreach (['host' => '--host', 'port' => '--port', 'username' => '--username'] as $key => $option) {
            if (! empty($database[$key])) {
                $arguments[] = $option.'='.$database[$key];
            }
        }
        $arguments[] = (string) ($database['database'] ?? $connection->getDatabaseName());

        $process = new Process($arguments, null, [
            'PGPASSWORD' => (string) ($database['password'] ?? ''),
        ]);
        $process->setTimeout(3600);
        $process->run();

        if (! $process->isSuccessful() || ! is_file($destination) || filesize($destination) === 0) {
            throw new BackupException('The PostgreSQL dump utility failed. Check the hosting database client and credentials.');
        }
    }

    private function exportSqlite(Connection $connection, string $destination): void
    {
        if (! class_exists(\SQLite3::class)) {
            throw new BackupException('The PHP SQLite3 extension is required for SQLite database exports.');
        }

        $sourcePath = $connection->getDatabaseName();
        if ($sourcePath === ':memory:' || ! is_file($sourcePath)) {
            throw new BackupException('SQLite exports require a file-backed database.');
        }

        $source = new \SQLite3($sourcePath, SQLITE3_OPEN_READONLY);
        $target = new \SQLite3($destination);

        try {
            if (! $source->backup($target)) {
                throw new BackupException('The SQLite database snapshot could not be created.');
            }
        } finally {
            $source->close();
            $target->close();
        }
    }

    private function requireBinary(?string $binary): string
    {
        $resolvedBinary = is_string($binary) ? (new ExecutableFinder)->find($binary) : null;
        if ($resolvedBinary === null) {
            throw new BackupException('The required database dump utility is unavailable on this hosting account.');
        }

        return $resolvedBinary;
    }

    private function escapeMysqlOption(string $value): string
    {
        return str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\\"', '\\n', '\\r'], $value);
    }
}

<?php

namespace App\Services\Backups;

use Illuminate\Database\Connection;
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
     * @return array{available: bool, driver: string, utility: ?string}
     */
    public function capability(): array
    {
        $connectionName = config('backups.database_connection') ?: config('database.default');
        $driver = app('db')->connection($connectionName)->getDriverName();
        $binary = match ($driver) {
            'mysql', 'mariadb' => config('backups.mysql_dump_binary'),
            'pgsql' => config('backups.postgres_dump_binary'),
            'sqlite' => null,
            default => null,
        };

        if ($driver === 'sqlite') {
            return [
                'available' => class_exists(\SQLite3::class),
                'driver' => $driver,
                'utility' => 'PHP SQLite3',
            ];
        }

        if (! is_string($binary) || $binary === '') {
            return ['available' => false, 'driver' => $driver, 'utility' => null];
        }

        $resolvedBinary = (new ExecutableFinder)->find($binary);

        return [
            'available' => $resolvedBinary !== null && function_exists('proc_open'),
            'driver' => $driver,
            'utility' => $resolvedBinary === null ? null : basename($resolvedBinary),
        ];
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
        $arguments = [$binary, '--no-password', '--format=plain', '--no-owner', '--no-acl', '--file='.$destination];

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

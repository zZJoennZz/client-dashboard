<?php

namespace Tests\Feature;

use App\Models\BackupRun;
use App\Services\Backups\BackupArchiveBuilder;
use App\Services\Backups\BackupException;
use App\Services\Backups\DatabaseDumpExporter;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

class BackupArchiveBuilderTest extends TestCase
{
    public function test_storage_archive_is_created_encrypted_and_contains_only_selected_persistent_paths(): void
    {
        $originalStoragePath = app()->storagePath();
        $testStoragePath = storage_path('framework/testing/backup-archive-'.str()->uuid());
        app()->useStoragePath($testStoragePath);

        try {
            $businessUploads = storage_path('app/private/businesses/42/images');
            $temporaryFiles = storage_path('app/private/tmp');
            $publicUploads = storage_path('app/public/campaigns/2026');
            $publicCache = storage_path('app/public/cache');
            File::ensureDirectoryExists($businessUploads);
            File::ensureDirectoryExists($temporaryFiles);
            File::ensureDirectoryExists($publicUploads);
            File::ensureDirectoryExists($publicCache);
            file_put_contents($businessUploads.DIRECTORY_SEPARATOR.'profile.txt', 'persistent business upload');
            file_put_contents($temporaryFiles.DIRECTORY_SEPARATOR.'not-backed-up.txt', 'temporary');
            file_put_contents($publicUploads.DIRECTORY_SEPARATOR.'banner.txt', 'persistent public upload');
            file_put_contents($publicUploads.DIRECTORY_SEPARATOR.'partial.tmp', 'temporary public file');
            file_put_contents($publicCache.DIRECTORY_SEPARATOR.'cache.txt', 'regenerable cache');

            $workspace = storage_path('app/private/backups/.working/test');
            File::ensureDirectoryExists($workspace);
            $run = new BackupRun([
                'identifier' => (string) str()->uuid(),
                'type' => 'storage',
                'started_at' => now(),
            ]);
            config(['backups.encryption_key' => str_repeat('test-encryption-key-', 3)]);

            $archive = app(BackupArchiveBuilder::class)->build($run, $workspace, true);
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($archive, ZipArchive::CHECKCONS));
            $zip->setPassword(config('backups.encryption_key'));
            $this->assertSame(
                'persistent business upload',
                $zip->getFromName('storage/app/private/businesses/42/images/profile.txt'),
            );
            $this->assertSame(
                'persistent public upload',
                $zip->getFromName('storage/app/public/campaigns/2026/banner.txt'),
            );
            $this->assertFalse($zip->locateName('storage/app/private/tmp/not-backed-up.txt'));
            $this->assertFalse($zip->locateName('storage/app/public/campaigns/2026/partial.tmp'));
            $this->assertFalse($zip->locateName('storage/app/public/cache/cache.txt'));
            $this->assertStringContainsString('"encrypted": true', $zip->getFromName('manifest.json'));
            $zip->close();
        } finally {
            app()->useStoragePath($originalStoragePath);
            File::deleteDirectory($testStoragePath);
        }
    }

    public function test_sqlite_export_reports_missing_cli_capability_instead_of_creating_a_fake_backup(): void
    {
        config([
            'database.connections.backup_test_source' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'backups.database_connection' => 'backup_test_source',
        ]);
        app('db')->purge('backup_test_source');

        try {
            $this->expectException(BackupException::class);
            $this->expectExceptionMessage(
                class_exists(\SQLite3::class)
                    ? 'SQLite exports require a file-backed database.'
                    : 'The PHP SQLite3 extension is required for SQLite database exports.',
            );
            app(DatabaseDumpExporter::class)->export(storage_path('database.sql'));
        } finally {
            app('db')->purge('backup_test_source');
        }
    }

    public function test_sqlite_database_restore_replaces_a_file_backed_database_after_integrity_check(): void
    {
        if (! class_exists(\SQLite3::class)) {
            $this->markTestSkipped('The PHP SQLite3 extension is not available in this test environment.');
        }

        $workspace = storage_path('framework/testing/sqlite-restore-'.str()->uuid());
        File::ensureDirectoryExists($workspace);
        $source = $workspace.DIRECTORY_SEPARATOR.'source.sqlite';
        $destination = $workspace.DIRECTORY_SEPARATOR.'destination.sqlite';
        $sourceDatabase = new \SQLite3($source);
        $sourceDatabase->exec('CREATE TABLE restore_probe (value TEXT)');
        $sourceDatabase->exec("INSERT INTO restore_probe (value) VALUES ('from-backup')");
        $sourceDatabase->close();
        $targetDatabase = new \SQLite3($destination);
        $targetDatabase->exec('CREATE TABLE restore_probe (value TEXT)');
        $targetDatabase->exec("INSERT INTO restore_probe (value) VALUES ('before-restore')");
        $targetDatabase->close();
        config([
            'database.connections.backup_restore_test' => [
                'driver' => 'sqlite',
                'database' => $destination,
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'backups.database_connection' => 'backup_restore_test',
        ]);
        app('db')->purge('backup_restore_test');

        try {
            app(DatabaseDumpExporter::class)->restore($source, 'sqlite');
            $restored = new \SQLite3($destination, SQLITE3_OPEN_READONLY);
            $this->assertSame('from-backup', $restored->querySingle('SELECT value FROM restore_probe'));
            $restored->close();
        } finally {
            app('db')->purge('backup_restore_test');
            File::deleteDirectory($workspace);
        }
    }
}

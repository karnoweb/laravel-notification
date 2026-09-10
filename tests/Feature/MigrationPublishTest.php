<?php

declare(strict_types=1);

namespace Karnoweb\LaravelNotification\Tests\Feature;

use Illuminate\Support\Facades\File;
use Karnoweb\LaravelNotification\LaravelNotificationServiceProvider;
use Karnoweb\LaravelNotification\Tests\TestCase;

class MigrationPublishTest extends TestCase
{
    public function test_migrations_are_publishable_under_stable_tag(): void
    {
        $publishes = LaravelNotificationServiceProvider::pathsToPublish(
            LaravelNotificationServiceProvider::class,
            'karnoweb-notification-migrations'
        );

        $this->assertSame([database_path('migrations')], array_values($publishes));
        $this->assertDirectoryExists(array_key_first($publishes));
    }

    public function test_vendor_publish_keeps_source_migration_filenames(): void
    {
        $sourceDir = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'database'.DIRECTORY_SEPARATOR.'migrations';
        $sourceBasenames = $this->phpMigrationBasenames($sourceDir);

        $this->assertSame([
            '2024_01_01_000001_create_notification_logs_table.php',
            '2024_01_01_000002_create_notification_preferences_table.php',
            '2024_01_01_000003_create_notification_templates_table.php',
        ], $sourceBasenames);

        $this->artisan('vendor:publish', [
            '--provider' => LaravelNotificationServiceProvider::class,
            '--tag' => 'karnoweb-notification-migrations',
            '--force' => true,
        ])->assertSuccessful();

        $publishedDir = database_path('migrations');

        try {
            $publishedBasenames = $this->phpMigrationBasenames($publishedDir);
            $publishedFromPackage = array_values(array_intersect($sourceBasenames, $publishedBasenames));

            $this->assertSame(
                $sourceBasenames,
                $publishedFromPackage,
                'vendor:publish --tag=karnoweb-notification-migrations must copy migrations with their original basenames.'
            );

            foreach ($sourceBasenames as $basename) {
                $this->assertFileExists($publishedDir.DIRECTORY_SEPARATOR.$basename);
            }
        } finally {
            foreach ($sourceBasenames as $basename) {
                File::delete($publishedDir.DIRECTORY_SEPARATOR.$basename);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function phpMigrationBasenames(string $directory): array
    {
        return collect(File::files($directory))
            ->map(fn ($file) => $file->getFilename())
            ->filter(fn (string $name) => str_ends_with($name, '.php'))
            ->sort()
            ->values()
            ->all();
    }
}

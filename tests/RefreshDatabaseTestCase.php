<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Bookmarks\Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Pharaonic\Laravel\Bookmarks\Tests\Fixtures\Schema;

/**
 * An application's test case that uses RefreshDatabase: the transaction it
 * wraps each test in never commits, so it is not the outermost transaction.
 */
abstract class RefreshDatabaseTestCase extends TestCase
{
    use RefreshDatabase;

    private ?string $file = null;

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        // RefreshDatabase wraps an in-memory SQLite database in no transaction on some lines.
        if ($app['config']->get('database.connections.testing.driver') === 'sqlite') {
            $this->file = (string) tempnam(sys_get_temp_dir(), 'laravel-bookmarks-');
            $app['config']->set('database.connections.testing.database', $this->file);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->beforeApplicationDestroyed(function () {
            if ($this->file !== null) {
                DB::disconnect('testing');
                @unlink($this->file);
            }
        });
    }

    /**
     * RefreshDatabase migrates the database itself.
     */
    protected function freshDatabase(): void
    {
    }

    /**
     * Migrate and create the fixture tables, then let RefreshDatabase open its transaction.
     */
    protected function refreshTestDatabase()
    {
        $this->app->make(Kernel::class)->call('migrate:fresh');
        Schema::create();
        $this->app->make(Kernel::class)->setArtisan(null);

        $this->beginDatabaseTransaction();
    }
}

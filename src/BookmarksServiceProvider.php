<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Bookmarks;

use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Pharaonic\Laravel\Bookmarks\Support\Transactions;

final class BookmarksServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/bookmarks.php', 'pharaonic.bookmarks');

        $this->app->singleton(Transactions::class);
    }

    public function boot(): void
    {
        // Package events wait for the outermost commit (Laravel's own after-commit support starts at 8.19).
        Event::listen(TransactionBeginning::class, function (TransactionBeginning $event): void {
            $this->transactions()->began($event);
        });
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event): void {
            $this->transactions()->committed($event);
        });
        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event): void {
            $this->transactions()->rolledBack($event);
        });

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'bookmarks');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/bookmarks.php' => $this->app->configPath('pharaonic/bookmarks.php'),
            ], ['pharaonic', 'laravel-bookmarks', 'pharaonic-config', 'bookmarks-config']);

            $this->publishes([
                __DIR__.'/../database/migrations' => $this->app->databasePath('migrations'),
            ], ['pharaonic', 'laravel-bookmarks', 'pharaonic-migrations', 'bookmarks-migrations']);

            $this->publishes([
                __DIR__.'/../resources/lang' => $this->app->resourcePath('lang/vendor/bookmarks'),
            ], ['pharaonic', 'laravel-bookmarks', 'pharaonic-translations', 'bookmarks-translations']);
        }
    }

    private function transactions(): Transactions
    {
        $transactions = $this->app->make(Transactions::class);

        return $transactions instanceof Transactions ? $transactions : new Transactions;
    }
}

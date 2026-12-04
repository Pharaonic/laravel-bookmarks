<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Pharaonic\Laravel\Bookmarks\Tests\TestCase;

uses(TestCase::class)->in('Feature', 'Unit');

/**
 * The package migration, as Laravel records it.
 */
const BOOKMARKS_MIGRATION = '2026_11_13_000001_create_pharaonic_bookmarks_table';

/**
 * Run an Artisan command and expect it to succeed.
 *
 * @param  array<string, mixed>  $parameters
 */
function runArtisan(string $command, array $parameters = []): void
{
    expect(app(Kernel::class)->call($command, $parameters))->toBe(0);
}

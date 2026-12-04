<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;

const BOOKMARKS_BOOST_ROOT = __DIR__.'/../../resources/boost';

test('the guideline exists and names the skill', function () {
    $guideline = (string) file_get_contents(BOOKMARKS_BOOST_ROOT.'/guidelines/core.blade.php');

    expect($guideline)->toContain('pharaonic/laravel-bookmarks')
        ->and($guideline)->toContain('bookmarks-development')
        ->and(substr_count($guideline, '@verbatim'))->toBe(substr_count($guideline, '@endverbatim'))
        ->and(substr_count($guideline, '<code-snippet'))->toBe(substr_count($guideline, '@verbatim'));
});

test('the guideline renders through blade with its code intact', function () {
    // Boost compiles the guideline with Blade, with the package's provider loaded.
    $rendered = Blade::render((string) file_get_contents(BOOKMARKS_BOOST_ROOT.'/guidelines/core.blade.php'));

    expect($rendered)->not->toContain('@verbatim')
        ->and($rendered)->not->toContain('@endverbatim')
        ->and($rendered)->toContain('<code-snippet name="Bookmark with metadata" lang="php">')
        ->and($rendered)->toContain("\$bookmark = \$user->bookmark(\$post, ['note' => 'Read later', 'priority' => 5]);")
        ->and($rendered)->toContain('$posts = Post::withBookmarkedBy($request->user())  // adds is_bookmarked')
        ->and($rendered)->toContain("\$user->givenBookmarks()->where('meta->priority', '>=', 3)->with('bookmarkable')->get();")
        ->and($rendered)->toContain('`Bookmark::withoutBookmarkEvents()`')
        ->and($rendered)->toContain('`bookmarks-development`');
});

test('every skill has frontmatter matching its folder', function () {
    $skills = glob(BOOKMARKS_BOOST_ROOT.'/skills/*/SKILL.md') ?: [];
    expect(array_map(fn (string $path): string => basename(dirname($path)), $skills))->toBe(['bookmarks-development']);

    foreach ($skills as $path) {
        $contents = str_replace("\r\n", "\n", (string) file_get_contents($path));
        expect(preg_match('/\A---\n(.*?)\n---\n/s', $contents, $match))->toBe(1);

        $fields = [];

        foreach (explode("\n", $match[1]) as $line) {
            if (preg_match('/^([a-z]+):\s*(.+)$/', $line, $field) === 1) {
                $fields[$field[1]] = $field[2];
            }
        }

        expect($fields['name'] ?? null)->toBe(basename(dirname($path)))
            ->and(trim($fields['description'] ?? ''))->not->toBe('');
    }
});

test('the resources name only public classes of the package', function () {
    $files = array_merge([BOOKMARKS_BOOST_ROOT.'/guidelines/core.blade.php'], glob(BOOKMARKS_BOOST_ROOT.'/skills/*/SKILL.md') ?: []);

    foreach ($files as $path) {
        preg_match_all('/Pharaonic\\\\Laravel\\\\Bookmarks\\\\[A-Za-z\\\\]+/', (string) file_get_contents($path), $matches);

        foreach ($matches[0] as $class) {
            expect(class_exists($class) || trait_exists($class))->toBeTrue($class.' in '.basename($path))
                ->and($class)->not->toContain('\\Support\\');
        }
    }
});

test('the boost resources ship in the package archive', function () {
    $attributes = (string) file_get_contents(__DIR__.'/../../.gitattributes');

    expect($attributes)->not->toContain('/resources');
});

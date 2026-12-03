<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Bookmarks\Tests\Feature;

use Illuminate\Container\Container;
use InvalidArgumentException;
use LogicException;
use Pharaonic\Laravel\Bookmarks\Tests\Fixtures\Post;
use Pharaonic\Laravel\Bookmarks\Tests\Fixtures\User;
use Pharaonic\Laravel\Bookmarks\Tests\TestCase;
use Pharaonic\Laravel\Bookmarks\ValueObjects\BookmarkMeta;

class LocalizationTest extends TestCase
{
    public function test_english_and_arabic_define_the_same_messages(): void
    {
        $english = require __DIR__.'/../../resources/lang/en/messages.php';
        $arabic = require __DIR__.'/../../resources/lang/ar/messages.php';

        $this->assertIsArray($english);
        $this->assertIsArray($arabic);
        $this->assertSame(array_keys($english), array_keys($arabic));

        foreach ($english as $key => $line) {
            preg_match_all('/:[a-z]+/', $line, $placeholders);
            preg_match_all('/:[a-z]+/', $arabic[$key], $translated);
            $expected = array_unique($placeholders[0]);
            $actual = array_unique($translated[0]);
            sort($expected);
            sort($actual);
            $this->assertSame($expected, $actual, $key);
        }
    }

    public function test_messages_follow_the_current_locale_on_every_call(): void
    {
        $user = User::create();
        $post = new Post;

        $this->assertStringContainsString('is not saved', $this->unsavedMessage($user, $post));

        $this->app->setLocale('ar');
        $arabic = $this->unsavedMessage($user, $post);
        $this->assertStringContainsString('غير محفوظ', $arabic);
        $this->assertStringContainsString(Post::class, $arabic);
        $this->assertStringContainsString('النموذج المحفوظ', $arabic);

        $this->app->setLocale('en');
        $this->assertStringContainsString('The bookmarkable ['.Post::class.'] is not saved', $this->unsavedMessage($user, $post));
    }

    public function test_an_application_override_replaces_a_message(): void
    {
        $directory = $this->app->resourcePath('lang/vendor/bookmarks/en');
        $file = $directory.'/messages.php';
        $created = ! is_dir($directory);

        if ($created) {
            mkdir($directory, 0777, true);
        }

        file_put_contents($file, "<?php\n\nreturn ['meta_read_only_set' => 'Custom: :key is frozen.'];\n");

        try {
            $meta = new BookmarkMeta(['a' => 1]);
            $meta->a = 2;
            $this->fail('The metadata was written.');
        } catch (LogicException $exception) {
            $this->assertSame('Custom: a is frozen.', $exception->getMessage());
        } finally {
            unlink($file);

            if ($created) {
                rmdir($directory);
                @rmdir(dirname($directory));
                @rmdir(dirname($directory, 2));
            }
        }
    }

    public function test_messages_fall_back_to_english_without_a_translator(): void
    {
        $container = Container::getInstance();
        Container::setInstance(new Container);

        try {
            $meta = new BookmarkMeta;
            $meta->a = 1;
            $this->fail('The metadata was written.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Bookmark metadata is read-only, so [a] cannot be set.', $exception->getMessage());
        } finally {
            Container::setInstance($container);
        }
    }

    private function unsavedMessage(User $user, Post $post): string
    {
        try {
            $user->bookmark($post);
        } catch (InvalidArgumentException $exception) {
            return $exception->getMessage();
        }

        $this->fail('An unsaved model was bookmarked.');
    }
}

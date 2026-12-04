## AI Ready

Laravel Bookmarks is AI ready. It ships [Laravel Boost](https://laravel.com/docs/boost) resources, so the coding agent in your application (Claude Code, Cursor, Codex, Copilot, Gemini CLI, Junie…) knows how to use the package.

### Install

With Laravel Boost in your application, run:

```bash title="Terminal" no-line-numbers
php artisan boost:install
```

Boost finds the package's guideline and skill in `vendor/` and adds them for the agents you choose. With [Laravel Boost](https://laravel.com/docs/boost) 1.8 (Laravel 10.49 or later), `boost:install` adds the guideline. The skill needs Boost 2, which supports Laravel 11.45.3 and later, so on Laravel 10 it ships but is not installed. After updating the package, refresh them with:

```bash title="Terminal" no-line-numbers
php artisan boost:update
```

### What the Agent Learns

| Resource | Loaded | Covers |
| --- | --- | --- |
| Guideline (`resources/boost/guidelines/core.blade.php`) | In every session | The two traits, what `bookmark()`, `unbookmark()` and `toggleBookmark()` return, whole-object metadata, counting and flagging in SQL, and events after commit |
| Skill `bookmarks-development` | When the agent works on bookmarks | Every public method, relation and scope, `BookmarkMeta`, configuration and publish tags, morph maps and keys, events, deletes, concurrency, pitfalls and testing |

:::tip Keep Them Current
Add `@php artisan boost:update --ansi` to your Composer `post-update-cmd` scripts so the agent always matches the installed release.
:::

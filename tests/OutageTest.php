<?php

declare(strict_types=1);

namespace WordPressPosts\Tests;

use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Cache\NullStore;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use UnexpectedValueException;

final class OutageTest extends TestCase
{
    public function test_no_url_is_no_blog_not_an_outage(): void
    {
        Exceptions::fake();
        $this->withBlog();
        $this->publish();
        $this->assertNotNull($this->posts()->random());
        $sent = Http::recorded()->count();

        foreach (['', null] as $url) {
            config(['wordpress-posts.url' => $url]);

            $this->assertNull($this->posts()->random(), 'A post cached before the blog was removed stays hidden.');
        }

        $this->assertCount($sent, Http::recorded(), 'Nothing is fetched.');
        Exceptions::assertNothingReported();
        $this->assertFalse(Cache::has('wordpress-posts:outage'));
    }

    /** @return array<string, array{mixed, int, array<string, string>}> */
    public static function failures(): array
    {
        $html = ['Content-Type' => 'text/html; charset=UTF-8'];

        return [
            'a server error'                => ['Bad gateway', 502, []],
            'the main app\'s HTML page'     => ['<!doctype html><title>Home</title>', 200, $html],
            'the main app\'s JSON 404'      => [['message' => 'Not Found'], 404, []],
            'a redirect, not followed'      => ['', 302, ['Location' => self::URL . '/wp-admin/install.php']],
            'a Cloudflare challenge'        => ['<!doctype html><title>Just a moment...</title>', 403, $html],
            'a plugin refusing anonymous'   => [['code' => 'rest_not_logged_in', 'message' => 'Only logged in users.', 'data' => ['status' => 401]], 401, []],
            'a JSON error at 200'           => [['code' => 'rest_no_route', 'message' => 'No route.'], 200, []],
            'a list of something else'      => [[['slug' => 'hello-world']], 200, []],
            'JSON sent as text'             => ['[]', 200, ['Content-Type' => 'text/plain']],
            'a list without its page count' => [[['id' => 1, 'content' => ['protected' => false]]], 200, []],
            'an id list over a megabyte'    => ['[' . str_repeat(' ', 1_000_000) . ']', 200, ['Content-Type' => 'application/json']],
        ];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('failures')]
    public function test_any_answer_but_wordpress_posts_is_an_outage(mixed $body, int $status, array $headers): void
    {
        Exceptions::fake();
        config(['wordpress-posts.url' => self::URL]);
        Http::fake(['*' => Http::response($body, $status, $headers)]);

        $this->assertNull($this->posts()->random());

        Exceptions::assertReported(UnexpectedValueException::class);
        Http::assertSentCount(1);
        $this->assertTrue(Cache::has('wordpress-posts:outage'));
        $this->assertFalse(Cache::has('wordpress-posts:ids'));
    }

    public function test_an_unreachable_blog_is_an_outage(): void
    {
        Exceptions::fake();
        config(['wordpress-posts.url' => self::URL]);
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

        $this->assertNull($this->posts()->random());

        Exceptions::assertReported(ConnectionException::class);
        $this->assertTrue(Cache::has('wordpress-posts:outage'));
    }

    public function test_a_post_that_fails_to_load_is_not_cached_as_gone(): void
    {
        Exceptions::fake();
        config(['wordpress-posts.url' => self::URL]);
        Cache::put('wordpress-posts:ids', [7]);
        Http::fake(['*' => Http::response('<!doctype html><title>Home</title>', 200, ['Content-Type' => 'text/html'])]);

        $this->assertNull($this->posts()->random());

        Exceptions::assertReportedCount(1);
        $this->assertFalse(Cache::has('wordpress-posts:post:7'), 'Shown again once the blog is back.');
        $this->assertTrue(Cache::has('wordpress-posts:outage'));
    }

    public function test_an_answer_for_another_post_is_an_outage(): void
    {
        Exceptions::fake();
        config(['wordpress-posts.url' => self::URL]);
        Cache::put('wordpress-posts:ids', [7]);
        Http::fake(['*' => Http::response([['id' => 8, 'title' => ['rendered' => 'T'], 'content' => ['rendered' => 'B', 'protected' => false]]])]);

        $this->assertNull($this->posts()->random());

        Exceptions::assertReportedCount(1);
        $this->assertFalse(Cache::has('wordpress-posts:post:7'));
    }

    public function test_a_failing_blog_is_tried_once_per_outage_window(): void
    {
        Exceptions::fake();
        config(['wordpress-posts.url' => self::URL]);
        Http::fake(['*' => Http::response('Bad gateway', 502)]);

        $this->assertNull($this->posts()->random());
        $this->assertNull($this->posts()->random());
        Exceptions::assertReportedCount(1);

        $this->travel(299)->seconds();
        $this->assertNull($this->posts()->random());
        Exceptions::assertReportedCount(1);

        $this->travel(2)->seconds();
        $this->assertNull($this->posts()->random());
        Exceptions::assertReportedCount(2);
        Http::assertSentCount(2);
    }

    public function test_a_cached_post_is_still_shown_while_the_blog_is_failing(): void
    {
        $this->withBlog();
        $this->publish(['title' => 'Warm']);
        $this->assertSame('Warm', $this->posts()->random()?->title);

        Cache::put('wordpress-posts:outage', true, 300);

        $this->assertSame('Warm', $this->posts()->random()?->title);
    }

    public function test_a_post_not_yet_cached_is_skipped_while_the_blog_is_failing(): void
    {
        $this->withBlog();
        $this->publish();
        Cache::put('wordpress-posts:outage', true, 300);

        $written = [];
        Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$written): void {
            $written[] = $event->key;
        });

        $this->assertNull($this->posts()->random());
        $this->assertSame([], $written, 'A refused claim caches nothing.');
        Http::assertNothingSent();
    }

    public function test_a_store_that_cannot_hold_the_marker_still_reads_the_blog(): void
    {
        $this->instance(Repository::class, Cache::repository(new NullStore));
        $this->withBlog();
        $this->publish(['title' => 'Read']);

        $this->assertSame('Read', $this->posts()->random()?->title);
    }
}

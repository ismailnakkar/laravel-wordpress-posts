<?php

declare(strict_types=1);

namespace WordPressPosts\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use WordPressPosts\Post;
use WordPressPosts\WordPressPosts;

final class RandomPostTest extends TestCase
{
    public function test_a_published_post_is_drawn(): void
    {
        $this->withBlog();
        $this->publish(['title' => 'Ten ways to share a link', 'content' => '<p>Read on.</p>']);

        $this->assertEquals(new Post('Ten ways to share a link', '<p>Read on.</p>'), $this->posts()->random());
    }

    public function test_each_call_sends_one_fixed_query_as_json(): void
    {
        config(['wordpress-posts.url' => self::URL . '/']);
        Http::fake([ // The README's fake.
            'blog.test/?rest_route=*&per_page=*' => Http::response(
                [['id' => 1, 'content' => ['protected' => false]]],
                headers: ['X-WP-TotalPages' => '1'],
            ),
            'blog.test/?rest_route=*&include=1&*' => Http::response(
                [['id' => 1, 'title' => ['rendered' => 'A title'], 'content' => ['rendered' => '<p>A body.</p>', 'protected' => false]]],
            ),
        ]);

        $this->assertEquals(new Post('A title', '<p>A body.</p>'), $this->posts()->random());

        // The exact strings a caching proxy keys on: the same for every app server and every request.
        $this->assertSame([
            self::URL . '/?rest_route=%2Fwp%2Fv2%2Fposts&per_page=100&page=1&orderby=id&order=asc&_fields=id%2Ccontent.protected',
            self::URL . '/?rest_route=%2Fwp%2Fv2%2Fposts&include=1&_fields=id%2Ctitle.rendered%2Ccontent.rendered%2Ccontent.protected',
        ], Http::recorded()->map(fn (array $pair): string => $pair[0]->url())->all());

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Accept', 'application/json')
            && $request->hasHeader('User-Agent', 'laravel-wordpress-posts'));
    }

    public function test_protected_posts_are_never_drawn(): void
    {
        $this->withBlog();
        $this->publish(['protected' => true]);

        $this->assertNull($this->posts()->random());
        $this->assertSame([], Cache::get('wordpress-posts:ids'));
        $this->assertFalse(Cache::has('wordpress-posts:outage'), 'An empty blog is not an outage.');
    }

    public function test_a_post_protected_since_the_list_was_cached_is_skipped(): void
    {
        $this->withBlog();
        $id = $this->publish();
        Cache::put('wordpress-posts:ids', [$id]);
        $this->blog[$id]['protected'] = true;

        $this->assertNull($this->posts()->random());
        $this->assertFalse(Cache::get('wordpress-posts:post:' . $id));
    }

    public function test_every_published_post_can_be_drawn(): void
    {
        $this->withBlog();
        $this->publish(['title' => 'First']);
        $this->publish(['title' => 'Second']);

        $titles = [];

        foreach (range(1, 64) as $ignored) {
            $titles[(string)$this->posts()->random()?->title] = true;
        }

        ksort($titles);

        $this->assertSame(['First', 'Second'], array_keys($titles));
    }

    public function test_the_id_list_is_read_page_by_page_up_to_the_last(): void
    {
        $this->withBlog();

        foreach (range(1, 201) as $ignored) {
            $this->publish();
        }

        $this->assertNotNull($this->posts()->random());
        $this->assertSame(range(1, 201), Cache::get('wordpress-posts:ids'));
        $this->assertSame(['1', '2', '3'], $this->listedPages());
    }

    public function test_the_id_list_stops_at_ten_pages(): void
    {
        $this->withBlog();

        foreach (range(1, 1_150) as $ignored) {
            $this->publish();
        }

        $this->assertNotNull($this->posts()->random());
        $this->assertSame(range(1, 1_000), Cache::get('wordpress-posts:ids'));
        $this->assertCount(10, $this->listedPages());
    }

    public function test_an_app_can_mock_it_in_its_own_tests(): void
    {
        $this->mock(WordPressPosts::class)->shouldReceive('random')->andReturn(new Post('Mocked', ''));

        $this->assertSame('Mocked', $this->posts()->random()?->title);
    }

    public function test_the_id_list_is_cached_for_thirty_days(): void
    {
        $this->withBlog();
        $first = $this->publish(['title' => 'Cached once']);

        $this->assertSame('Cached once', $this->posts()->random()?->title);

        unset($this->blog[$first]);
        $this->publish(['title' => 'Published since']);

        $this->travelTo(now()->addDays(30)->subSecond());
        $this->assertSame('Cached once', $this->posts()->random()?->title);

        $this->travel(2)->seconds();
        $this->assertSame('Published since', $this->posts()->random()?->title);
    }

    public function test_a_post_is_cached_for_thirty_days(): void
    {
        $this->withBlog();
        $id = $this->publish(['title' => 'Before']);

        $this->assertSame('Before', $this->posts()->random()?->title);

        $this->blog[$id]['title'] = 'After';

        $this->travelTo(now()->addDays(30)->subSecond());
        $this->assertSame('Before', $this->posts()->random()?->title);

        $this->travel(2)->seconds();
        $this->assertSame('After', $this->posts()->random()?->title);
    }

    public function test_one_request_at_a_time_reads_the_blog(): void
    {
        $this->withBlog();
        $this->publish();

        $claimed = [];
        Http::globalRequestMiddleware(function ($request) use (&$claimed) {
            $claimed[] = Cache::has('wordpress-posts:outage');

            return $request;
        });

        $this->assertNotNull($this->posts()->random());
        $this->assertSame([true, true], $claimed, 'The id list and the post are each read under the claim.');
        $this->assertFalse(Cache::has('wordpress-posts:outage'), 'A successful read releases the claim.');
    }

    public function test_each_post_is_cached_once_and_as_an_array(): void
    {
        $this->withBlog();
        $first = $this->publish(['title' => 'First']);
        $second = $this->publish(['title' => 'Second']);

        $this->posts()->random();

        $this->assertTrue(
            Cache::has('wordpress-posts:post:' . $first) !== Cache::has('wordpress-posts:post:' . $second),
            'Exactly one post is cached after one draw.',
        );
        $this->assertIsArray(Cache::get('wordpress-posts:post:' . $first) ?? Cache::get('wordpress-posts:post:' . $second));

        foreach (range(1, 20) as $ignored) {
            $this->posts()->random();
        }

        $this->assertLessThanOrEqual(3, Http::recorded()->count(), 'Only the not-yet-drawn post may still be read.');
    }

    public function test_a_vanished_post_is_cached_as_gone(): void
    {
        $this->withBlog();
        $id = $this->publish();
        $this->assertNotNull($this->posts()->random()); // Warms the id list.
        Cache::forget('wordpress-posts:post:' . $id);
        $this->blog = [];

        $this->assertNull($this->posts()->random());
        $this->assertFalse(Cache::get('wordpress-posts:post:' . $id));
        $this->assertFalse(Cache::has('wordpress-posts:outage'), 'A gone post is not an outage.');
    }

    public function test_an_empty_id_list_is_cached_only_for_the_outage_window(): void
    {
        $this->withBlog();
        $this->assertNull($this->posts()->random());

        $this->publish(['title' => 'First post']);
        $this->travel(301)->seconds();

        $this->assertSame('First post', $this->posts()->random()?->title);
    }

    public function test_a_post_gone_since_the_list_was_cached_is_skipped(): void
    {
        $this->withBlog();
        $gone = $this->publish(['title' => 'Gone']);
        $kept = $this->publish(['title' => 'Kept']);
        $this->posts()->random();

        // Forget whichever post the warm-up cached; keep the id list.
        Cache::forget('wordpress-posts:post:' . $gone);
        Cache::forget('wordpress-posts:post:' . $kept);

        unset($this->blog[$gone]);

        foreach (range(1, 32) as $ignored) {
            $this->assertSame('Kept', $this->posts()->random()?->title);
        }
    }

    /** @return list<string> */
    private function listedPages(): array
    {
        return array_values(Http::recorded()
            ->map(fn (array $pair): array => $this->queryOf($pair[0]))
            ->filter(fn (array $query): bool => isset($query['page']))
            ->map(fn (array $query): string => $query['page'])
            ->all());
    }
}

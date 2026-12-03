<?php

declare(strict_types=1);

namespace WordPressPosts\Tests;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase as BaseTestCase;
use WordPressPosts\WordPressPosts;
use WordPressPosts\WordPressPostsServiceProvider;

abstract class TestCase extends BaseTestCase
{
    protected const string URL = 'https://blog.test';

    /**
     * The faked blog's published posts by id, as WordPress renders them. Change it to change the blog.
     *
     * @var array<int, array{title: string, content: string, protected: bool}>
     */
    protected array $blog = [];

    protected function getPackageProviders($app): array
    {
        return [WordPressPostsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
    }

    protected function posts(): WordPressPosts
    {
        return app(WordPressPosts::class);
    }

    /** Points the package at a faked WordPress that answers its two queries like the real REST API. */
    protected function withBlog(): void
    {
        config(['wordpress-posts.url' => self::URL]);

        Http::fake(fn (Request $request): PromiseInterface => $this->wordPress($request));
    }

    /** @param array{title?: string, content?: string, protected?: bool} $post */
    protected function publish(array $post = []): int
    {
        $id = $this->blog === [] ? 1 : max(array_keys($this->blog)) + 1;
        $this->blog[$id] = ['title' => 'A post', 'content' => '<p>Body.</p>', 'protected' => false, ...$post];

        return $id;
    }

    /** @return array<string, string> */
    protected function queryOf(Request $request): array
    {
        parse_str((string)parse_url($request->url(), PHP_URL_QUERY), $query);

        /** @var array<string, string> $query The package sends flat queries only. */
        return $query;
    }

    private function wordPress(Request $request): PromiseInterface
    {
        $query = $this->queryOf($request);

        if (isset($query['include'])) {
            $post = $this->blog[(int)$query['include']] ?? null;

            return Http::response($post === null ? [] : [[
                'id'      => (int)$query['include'],
                'title'   => ['rendered' => $post['title']],
                'content' => ['rendered' => $post['protected'] ? '' : $post['content'], 'protected' => $post['protected']],
            ]]);
        }

        ksort($this->blog);
        $perPage = (int)$query['per_page'];
        $page = array_slice($this->blog, ((int)$query['page'] - 1) * $perPage, $perPage, preserve_keys: true);

        return Http::response(
            array_map(fn (int $id): array => ['id' => $id, 'content' => ['protected' => $this->blog[$id]['protected']]], array_keys($page)),
            headers: ['X-WP-Total' => (string)count($this->blog), 'X-WP-TotalPages' => (string)ceil(count($this->blog) / $perPage)],
        );
    }
}

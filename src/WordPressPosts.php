<?php

declare(strict_types=1);

namespace WordPressPosts;

use Closure;
use Dom\HTMLDocument;
use Dom\HTMLElement;
use Dom\Text;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\Response;
use Throwable;
use UnexpectedValueException;

/** Not final or readonly: apps mock it, and Mockery refuses both. */
class WordPressPosts
{
    private const string IDS_KEY = 'wordpress-posts:ids';

    private const string POST_KEY = 'wordpress-posts:post:';

    private const string OUTAGE_KEY = 'wordpress-posts:outage';

    /** WordPress's posts route, asked as `?rest_route=`: unlike `/wp-json/`, it answers under every permalink setting. */
    private const string POSTS_ROUTE = '/wp/v2/posts';

    /** WordPress's maximum page size; a larger one is refused. */
    private const int PER_PAGE = 100;

    /** ponytail: the id list reads at most 1,000 posts, the oldest by id; sample pages if a blog outgrows it. */
    private const int MAX_PAGES = 10;

    private const int CONNECT_TIMEOUT_SECONDS = 2;

    /** Per request, connect included. */
    private const int TIMEOUT_SECONDS = 3;

    /** Stable, so a Cloudflare or WAF rule can let the requests through. */
    private const string USER_AGENT = 'laravel-wordpress-posts';

    /** One fixed query per call, so a caching proxy shares the answer. */
    private const string LIST_FIELDS = 'id,content.protected';

    private const string POST_FIELDS = 'id,title.rendered,content.rendered,content.protected';

    /** Seconds the published-id list and each drawn post stay cached. */
    private const int CACHE_SECONDS = 60 * 60 * 24 * 30;

    /** Seconds a failing blog is left alone. */
    private const int OUTAGE_SECONDS = 300;

    /** Longer posts are skipped: no real one is this long, and a crafted one costs seconds to parse. */
    private const int MAX_BYTES = 200_000;

    /**
     * Larger answers are not read into PHP. A post at MAX_BYTES fits in JSON even with every character escaped as
     * `\uXXXX` (triple a UTF-8 Arabic letter's two bytes); a page of ids is a few kilobytes.
     */
    private const int MAX_RESPONSE_BYTES = 1_000_000;

    /** Deeper elements are dropped: only a crafted post nests this far, and each level costs memory. */
    private const int MAX_DEPTH = 64;

    /** Dropped whole: their text is code, not prose. */
    private const array DROPPED = ['script', 'style', 'template'];

    /** Formatting only: `div`, table parts, form controls and raw-text elements can break the page around the post. */
    private const array TAGS = ['p', 'h2', 'h3', 'strong', 'em', 's', 'del', 'sup', 'sub', 'blockquote', 'ul', 'ol', 'li'];

    public function __construct(
        private readonly Http $http,
        private readonly Cache $cache,
        private readonly Config $config,
    ) {}

    /**
     * A random published post; null when there is none to show, or it is not cached and cannot be read now.
     *
     * @phpstan-impure
     */
    public function random(): ?Post
    {
        // No URL is no blog: nothing to read, so no outage.
        if ($this->url() === '') {
            return null;
        }

        try {
            $ids = $this->remember(self::IDS_KEY, $this->publishedIds(...)) ?? [];

            // A second draw when the first is gone: a deleted post stays in the cached list.
            $keys = $ids === [] ? [] : (array)array_rand($ids, min(2, count($ids)));
            shuffle($keys);

            foreach ($keys as $key) {
                if (($post = $this->post($ids[$key])) !== null) {
                    return $post;
                }
            }

            return null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private function url(): string
    {
        return rtrim((string)$this->config->get('wordpress-posts.url'), '/');
    }

    private function post(int $id): ?Post
    {
        $post = $this->remember(self::POST_KEY . $id, fn (): array|false => $this->readPost($id));

        return is_array($post) ? new Post($post['title'], $post['content']) : null;
    }

    /**
     * Pages up to X-WP-TotalPages and no further: past it WordPress answers an error, not an empty page.
     * In id order, so a new post lands on the last page and the pages a proxy cached stay valid.
     *
     * @return list<int>
     */
    private function publishedIds(): array
    {
        $ids = [];
        $page = 1;
        $pages = null; // The first page's X-WP-TotalPages.

        do {
            $response = $this->get(['per_page' => self::PER_PAGE, 'page' => $page, 'orderby' => 'id', 'order' => 'asc', '_fields' => self::LIST_FIELDS]);

            foreach ($this->posts($response) as $post) {
                // A protected post is published, but listed with no content.
                if (! $post['content']['protected']) {
                    $ids[] = $post['id'];
                }
            }

            $pages ??= min($this->totalPages($response), self::MAX_PAGES);
        } while (++$page <= $pages);

        return $ids;
    }

    /** WordPress sends it with every list; without it, all but the first page would go unread, silently. */
    private function totalPages(Response $response): int
    {
        $pages = $response->header('X-WP-TotalPages');

        return ctype_digit($pages) ? (int)$pages : throw $this->unexpected($response);
    }

    /**
     * `false`, not null, for a post to skip: a cached null reads as a miss. An array, not a Post: an app's cache may
     * refuse objects (`cache.serializable_classes`).
     *
     * @return array{title: string, content: string}|false
     */
    private function readPost(int $id): array|false
    {
        // Through the list, not /posts/{id}: a gone post is an empty list, never an error a proxy replaces.
        $response = $this->get(['include' => $id, '_fields' => self::POST_FIELDS]);

        if ($this->oversized($response)) {
            return false; // Longer than MAX_BYTES once decoded, so skipped like one.
        }

        $posts = $this->posts($response);

        if ($posts === []) {
            return false; // Deleted, unpublished or trashed since the id list was read.
        }

        [$post] = $posts;
        $title = $post['title']['rendered'] ?? null;
        $rendered = $post['content']['rendered'] ?? null;

        if (array_column($posts, 'id') !== [$id] || ! is_string($title) || ! is_string($rendered)) {
            throw $this->unexpected($response);
        }

        if ($post['content']['protected'] || strlen($rendered) > self::MAX_BYTES) {
            return false;
        }

        $content = $this->content($rendered);

        if (! $this->hasText($content)) {
            return false;
        }

        return [
            'title'   => $this->title($title),
            'content' => $content,
        ];
    }

    /** Images and embeds alone leave no text to show. `\S` skips `&nbsp;` too. */
    private function hasText(string $content): bool
    {
        return preg_match('/\S/u', strip_tags($content)) === 1;
    }

    /** @param array<string, int|string> $query */
    private function get(array $query): Response
    {
        return $this->http
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->timeout(self::TIMEOUT_SECONDS)
            ->withoutRedirecting()
            ->withUserAgent(self::USER_AGENT)
            // No Accept-Encoding, so the bytes received are the bytes oversized() counts: no gzip bomb.
            ->withOptions(['decode_content' => false])
            ->acceptJson()
            ->get($this->url() . '/', ['rest_route' => self::POSTS_ROUTE, ...$query]);
    }

    /**
     * WordPress's list of posts, each with an integer `id` and a boolean `content.protected`. Anything else is the
     * blog failing, even a 200: a proxy's fallback page, a challenge, a redirect, an error or a plugin's refusal.
     *
     * @return list<array{id: int, content: array{protected: bool, rendered?: mixed}, title?: mixed}>
     */
    private function posts(Response $response): array
    {
        $json = $response->status() === 200 && str_starts_with($response->header('Content-Type'), 'application/json')
            && ! $this->oversized($response)
            ? $response->json()
            : null;

        if (! is_array($json) || ! array_is_list($json) || array_any($json, fn (mixed $post): bool => ! is_int($post['id'] ?? null)
            || ! is_bool($post['content']['protected'] ?? null))) {
            throw $this->unexpected($response);
        }

        return $json;
    }

    /** Asked before the body is read: until then it waits in Guzzle's temporary stream, off PHP's memory past 2 MB. */
    private function oversized(Response $response): bool
    {
        return ($response->toPsrResponse()->getBody()->getSize() ?? PHP_INT_MAX) > self::MAX_RESPONSE_BYTES;
    }

    private function unexpected(Response $response): UnexpectedValueException
    {
        return new UnexpectedValueException(sprintf(
            'The blog at %s answered %d (%s), not WordPress\'s posts.',
            $this->url(),
            $response->status(),
            $response->header('Content-Type') ?: 'no content type',
        ));
    }

    /**
     * Cache::remember() for one request at a time. The claim is the outage marker: released on success,
     * left for the window on failure, so other requests get null instead of queueing on a dead host.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T|null
     */
    private function remember(string $key, Closure $read): mixed
    {
        $value = $this->cache->get($key);

        if ($value !== null) {
            return $value;
        }

        // Refused with no marker: the store cannot keep one (null store), so read unclaimed.
        if (! $this->cache->add(self::OUTAGE_KEY, true, self::OUTAGE_SECONDS)
            && $this->cache->has(self::OUTAGE_KEY)) {
            return null;
        }

        $value = $read();

        // An empty list is cached only for the outage window, so a new blog's first post shows soon.
        $this->cache->put($key, $value, $value === [] ? self::OUTAGE_SECONDS : self::CACHE_SECONDS);
        $this->cache->forget(self::OUTAGE_KEY);

        return $value;
    }

    /** Printed unescaped: only TAGS and `br` leave here, without attributes. */
    private function content(string $rendered): string
    {
        $body = $this->body($rendered);

        return $body === null ? '' : $this->formatting($body);
    }

    /** WordPress renders the title as HTML: `&` comes as `&#038;`, quotes as `&#8217;`. */
    private function title(string $rendered): string
    {
        $body = $this->body($rendered);

        foreach ($body?->querySelectorAll('br') ?? [] as $br) {
            $br->replaceWith(' ');
        }

        return trim((string)$body?->textContent);
    }

    private function body(string $html): ?HTMLElement
    {
        return HTMLDocument::createFromString('<!doctype html>' . $html, LIBXML_NOERROR, 'UTF-8')->body;
    }

    /**
     * Text stays text and whitespace stays whitespace: WordPress has already turned the post's newlines into `<p>`
     * and `<br />`.
     */
    private function formatting(HTMLElement $parent, int $depth = 0): string
    {
        $html = '';

        foreach ($parent->childNodes as $node) {
            if ($node instanceof Text) {
                $html .= e($node->data);
            } elseif ($node instanceof HTMLElement && $depth < self::MAX_DEPTH && ! in_array($node->localName, self::DROPPED, true)) {
                // HTMLElement is the HTML namespace only: SVG and MathML are dropped whole.
                $tag = $node->localName;
                $inner = $this->formatting($node, $depth + 1);

                $html .= match (true) {
                    $tag === 'br'                    => '<br>',
                    in_array($tag, self::TAGS, true) => "<{$tag}>{$inner}</{$tag}>",
                    default                          => $inner,
                };
            }
        }

        return $html;
    }
}

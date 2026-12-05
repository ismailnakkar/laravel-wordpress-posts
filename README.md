# Laravel WordPress Posts

Draws a random published post from a WordPress blog for a Laravel page, typically as filler beside
the real content. It reads the blog's REST API anonymously, caches what it reads, reduces the post
to safe formatting HTML, and returns `null` instead of failing when the blog is down. A Blade
component renders the post, or nothing.

## Install

Needs PHP 8.4 with `ext-dom` and Laravel 12.1 or 13.

```bash
composer require ismailnakkar/laravel-wordpress-posts
php artisan vendor:publish --tag=wordpress-posts-config   # only to change a default
```

```dotenv
WORDPRESS_POSTS_URL=https://blog.example.com
```

The blog must answer anonymous GETs on `/?rest_route=/wp/v2/posts`, WordPress's REST route form that
works under every permalink setting:

- No security plugin or server rule blocks the REST API for visitors who are not logged in.
- No Cloudflare challenge (Bot Fight Mode, Browser Integrity Check, a WAF rule) stops requests from
  the app's servers. They send the User-Agent `laravel-wordpress-posts`.
- The URL is the name the blog is served and certified under; on a host with several blogs, another
  name can reach another blog.

Check from an app server; the answer is `200` with `content-type: application/json`:

```bash
curl -sI 'https://blog.example.com/?rest_route=/wp/v2/posts&per_page=1&_fields=id'
```

## Configuration

| Key   | Default | Purpose                                                            |
|-------|---------|--------------------------------------------------------------------|
| `url` | blank   | `WORDPRESS_POSTS_URL`, the blog's public base URL. Blank: no blog. |

Each request has a 2-second connect and 3-second total timeout, does not follow redirects and is
not retried.

## Usage

```blade
<x-wordpress-posts::post class="blog-post" />
```

Each tag draws one post with `random()` and renders nothing, not even its wrapper, when that is
`null`. Its attributes go on the wrapper, an `<article>` holding the title as `<h2>` and the content.

To change the markup, put your own at `resources/views/vendor/wordpress-posts/components/post.blade.php`
(`php artisan vendor:publish --tag=wordpress-posts-views` copies the default there). It gets the
`Post` as `$post` and the tag's `$attributes`.

To work with the `Post` yourself, call `random()`:

```php
use WordPressPosts\WordPressPosts;

public function __invoke(WordPressPosts $posts): View
{
    return view('page', ['post' => $posts->random()]);
}
```

```blade
@isset($post)
    <h2>{{ $post->title }}</h2>
    <div>{!! $post->content !!}</div>
@endisset
```

`random()` returns a `WordPressPosts\Post`, or `null` when nothing can be shown now: `url` is blank
(no blog: nothing is fetched, reported or shown from the cache); the blog has no published post; the
drawn post (and one redraw) is gone, empty or too large; or the id list or that post is not cached
while the blog is failing or another request is reading it.

WordPress renders the post as on the blog: shortcodes and blocks run, embeds expand, and blocks set
to *Omit from published content* are left out. The package then reduces that HTML:

- `title` is plain text, decoded from WordPress's HTML (`Fish &#038; Chips`). Escape it.
- `content` is safe to echo unescaped: only `p`, `h2`, `h3`, `strong`, `em`, `s`, `del`, `sup`,
  `sub`, `blockquote`, `ul`, `ol`, `li` and `br`, without attributes. Other elements, such as
  images, figures, links and embeds, are unwrapped to their text; `script`, `style`, `template`,
  SVG and MathML are dropped whole. A block hidden only on some screen sizes shows on all of them.
- Password-protected posts are never drawn.
- A post whose rendered content is over 200 KB, or whose answer is over 1 MB, or has no text left,
  is never shown, and elements nested more than 64 deep are dropped. The posts are fetched
  uncompressed, so no answer inflates past what was received.

## Caching and outages

- The id list and each drawn post stay cached for 30 days. New, edited or deleted posts show when
  the cache expires. To apply one now:

  ```php
  Cache::forget('wordpress-posts:post:' . $id); // the post
  Cache::forget('wordpress-posts:ids');         // the list it is drawn from
  ```

  A caching proxy in front of the blog adds its own delay: every call sends one fixed URL.
- The id list holds at most 1,000 posts, the oldest by id.
- An empty id list is cached for 5 minutes only, so a new blog's first post shows soon.
- Any answer but WordPress's posts JSON is a failure: a connection error or timeout, a status other
  than `200`, a redirect, an id list over 1 MB or without its `X-WP-TotalPages`, a body that is not `application/json` of the
  expected shape (a proxy's fallback page, a challenge, a plugin's refusal). It is reported to the
  exception handler and the blog is left alone for 5 minutes. A post that is gone since the id list was read is skipped and
  cached as gone, not a failure.
- One request at a time reads the blog; the others skip uncached posts instead of queueing on a
  dead host. A store that cannot hold a key (the `null` store, an unreachable Memcached) turns off
  this and the outage wait: every miss reads, and a failing blog is tried and reported on every view.
- Posts are cached as arrays, so `cache.serializable_classes` set to `false` works.

## Testing

Mock it in your app's tests:

```php
use WordPressPosts\Post;
use WordPressPosts\WordPressPosts;

$this->mock(WordPressPosts::class)
    ->shouldReceive('random')
    ->andReturn(new Post('A title', '<p>A body.</p>'));
```

The mock reaches `<x-wordpress-posts::post />` too. To test through the package instead, fake the
blog's two answers:

```php
config(['wordpress-posts.url' => 'https://blog.test']);

Http::fake([
    'blog.test/?rest_route=*&per_page=*' => Http::response(
        [['id' => 1, 'content' => ['protected' => false]]],
        headers: ['X-WP-TotalPages' => '1'],
    ),
    'blog.test/?rest_route=*&include=1&*' => Http::response(
        [['id' => 1, 'title' => ['rendered' => 'A title'], 'content' => ['rendered' => '<p>A body.</p>', 'protected' => false]]],
    ),
]);
```

With `WORDPRESS_POSTS_URL` blank in the test environment, nothing is fetched.

## API

| | |
|---|---|
| `<x-wordpress-posts::post />` | Draws a post and renders it, or nothing. Attributes go on the wrapper. |
| `random(): ?Post` on an injected `WordPressPosts\WordPressPosts` | A drawn post, or `null` ([Usage](#usage)). |
| `WordPressPosts\Post` | Readonly `title` (plain text) and `content` (safe HTML). |
| `wordpress-posts:ids`, `wordpress-posts:post:{id}` | The cache keys to forget ([Caching and outages](#caching-and-outages)). |
| `wordpress-posts-config`, `wordpress-posts-views` | The `vendor:publish` tags. |

## Upgrading

### From 3.0

The `tags` config key is gone. The package keeps 3.0's default tag list.

- Require `^4.0`.
- A published `config/wordpress-posts.php`: delete the `tags` key, or the whole file if `url` is
  left at `env('WORDPRESS_POSTS_URL')`. A `tags` value is ignored now, so a list other than the
  default no longer applies.

### From 2.0

The package reads the blog's REST API instead of its database.

- Require `^3.0`.
- Set `WORDPRESS_POSTS_URL` to the blog's public base URL once the blog passes the
  [Install](#install) check. Until then leave it blank: no post is shown.
- A published `config/wordpress-posts.php`: replace the `connection` key with
  `'url' => env('WORDPRESS_POSTS_URL'),`.
- Remove the `blog` connection from `config/database.php` and `BLOG_DB_*` and
  `WORDPRESS_POSTS_CONNECTION` from the environment if only this package used them. The blog's
  database user and any port opened for the app are no longer needed.
- Tests that seeded a blog table: mock `WordPressPosts` or fake the HTTP answers ([Testing](#testing)).
- Failures are reported as `Illuminate\Http\Client\ConnectionException` or `UnexpectedValueException`,
  no longer as database exceptions.
- Cached ids and posts carry over and keep 2.x's reduction until they expire; forget the
  [cache keys](#caching-and-outages) to apply 3.0's now.

### From 1.2

The `timeout`, `cache` and `outage` config keys are gone. The package keeps their 1.x defaults:
a 3-second read timeout, posts cached for 30 days, a failing database left alone for 5 minutes.

- Require `^2.0`.
- A published `config/wordpress-posts.php`: delete the three keys. They are ignored now, so a value
  other than the default no longer applies.

### From 1.1

Nothing to change.

### From 1.0

Nothing to change.

## Development

`composer check` runs Pint (`--test`), PHPStan, then PHPUnit with the blog faked through `Http::fake()`.

## Licence

MIT.

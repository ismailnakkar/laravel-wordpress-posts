<?php

declare(strict_types=1);

namespace WordPressPosts\Tests;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class ContentTest extends TestCase
{
    public function test_only_formatting_survives_without_attributes_or_foreign_content(): void
    {
        $this->assertSame(
            '<p>Read <strong>this &amp; that</strong>.</p><br><em>End</em>',
            $this->contentOf('<p onmouseover="alert(1)">Read <strong style="position:fixed">this &amp; that</strong>.</p>'
                . '<svg><foreignObject><p>Foreign</p></foreignObject></svg>'
                . '<script>alert(2)</script><img src=x onerror=alert(3)><br><em title="unsafe">End</em>'),
        );
    }

    public function test_escaped_markup_beside_a_block_stays_text(): void
    {
        $content = '<p>a</p>&lt;img src=x onerror=alert(1)&gt;<p>&amp;lt;b&amp;gt;</p>';

        $this->assertSame($content, $this->contentOf($content));
    }

    public function test_an_unlisted_element_is_unwrapped_to_its_text(): void
    {
        $this->assertSame('<p>A link and a <strong>word</strong></p>', $this->contentOf(
            '<p><a href="javascript:alert(1)">A link</a> and a <span class="x"><strong>word</strong></span></p>',
        ));
    }

    public function test_code_carrying_elements_are_dropped_whatever_the_tag_list_says(): void
    {
        config(['wordpress-posts.tags' => ['p', 'script', 'style', 'template']]);

        $this->assertSame('<p>Kept</p>', $this->contentOf('<p>Kept</p><script>alert(1)</script><style>p{}</style><template><p>x</p></template>'));
    }

    public function test_the_tag_list_is_configurable(): void
    {
        config(['wordpress-posts.tags' => ['p']]);

        $this->assertSame('<p>Plain bold</p>', $this->contentOf('<p>Plain <strong>bold</strong></p>'));
    }

    public function test_edits_quotes_and_super_and_subscripts_keep_their_markup(): void
    {
        $content = '<p><del>Closed</del> <s>today</s>. E = mc<sup>2</sup>, H<sub>2</sub>O.</p><blockquote><p>Quoted.</p></blockquote>';

        $this->assertSame($content, $this->contentOf($content));
    }

    public function test_newlines_are_whitespace_and_rendered_breaks_stay_single(): void
    {
        // WordPress has already turned a classic post's newlines into paragraphs and `<br />`.
        $this->assertSame(
            "<p>One<br>\nTwo</p>\n\n<p>Three</p>",
            $this->contentOf("<p>One<br />\nTwo</p>\n\n<p>Three<!-- more --></p>"),
        );
    }

    public function test_rendered_embeds_captions_and_galleries_leave_only_their_text(): void
    {
        $this->assertSame('<p>Look:</p>My cat.', $this->contentOf(
            '<p>Look:</p><figure class="wp-caption"><img src="cat.jpg" srcset="cat-300.jpg 300w" loading="lazy">'
            . '<figcaption class="wp-caption-text">My cat.</figcaption></figure>'
            . '<figure class="wp-block-embed is-type-video"><div class="wp-block-embed__wrapper">'
            . '<iframe src="https://www.youtube.com/embed/x" allowfullscreen></iframe></div></figure>'
            . '<figure class="wp-block-gallery"><figure class="wp-block-image"><img src="a.jpg"></figure></figure>',
        ));
    }

    public function test_a_post_too_large_to_reduce_is_left_out(): void
    {
        $this->withBlog();
        $id = $this->publish(['content' => str_repeat('a', 200_001)]);

        $this->assertNull($this->posts()->random());
        $this->assertFalse(Cache::get('wordpress-posts:post:' . $id), 'Cached as gone, so it is not read again.');
    }

    public function test_an_answer_over_a_megabyte_is_never_read(): void
    {
        config(['wordpress-posts.url' => self::URL]);
        $post = ['id' => 1, 'title' => ['rendered' => 'A title'], 'content' => ['rendered' => '<p>Body.</p>', 'protected' => false]];
        Http::fake([
            '*per_page=*' => Http::response([['id' => 1, 'content' => ['protected' => false]]], headers: ['X-WP-TotalPages' => '1']),
            // A short post the size cap alone refuses: padding JSON allows, as a hostile blog could send.
            '*include=1&*' => Http::response('[' . json_encode($post) . str_repeat(' ', 1_000_000) . ']', headers: ['Content-Type' => 'application/json']),
        ]);

        $this->assertNull($this->posts()->random());
        $this->assertFalse(Cache::get('wordpress-posts:post:1'), 'Cached as gone, like a post over the size limit.');
    }

    public function test_a_post_at_the_size_limit_is_kept(): void
    {
        $this->assertSame(str_repeat('a', 200_000), $this->contentOf(str_repeat('a', 200_000)));
    }

    public function test_a_post_with_no_text_left_is_left_out(): void
    {
        $this->withBlog();
        $id = $this->publish(['content' => "<figure class=\"wp-block-image\"><img src=\"a.jpg\"></figure>\n\n<p>&nbsp;</p>"]);

        $this->assertNull($this->posts()->random());
        $this->assertFalse(Cache::get('wordpress-posts:post:' . $id), 'Cached as gone, not failed.');
    }

    public function test_a_crafted_run_of_comments_reduces_in_linear_time(): void
    {
        $started = microtime(true);

        $this->contentOf('x' . str_repeat(' <?>', 49_999)); // The shortest HTML comment, just under the size limit.

        $this->assertLessThan(0.5, microtime(true) - $started);
    }

    public function test_nesting_up_to_64_deep_is_kept(): void
    {
        $this->assertSame(
            str_repeat('<blockquote>', 64) . 'deep' . str_repeat('</blockquote>', 64),
            $this->contentOf(str_repeat('<blockquote>', 64) . 'deep'),
        );
    }

    public function test_nesting_deeper_than_any_real_post_is_dropped(): void
    {
        $this->assertSame(
            '<p>kept</p>' . str_repeat('<blockquote>', 64) . str_repeat('</blockquote>', 64),
            $this->contentOf('<p>kept</p>' . str_repeat('<blockquote>', 65) . 'deep'),
        );
    }

    public function test_the_title_is_decoded_to_plain_text(): void
    {
        $this->withBlog();
        $this->publish(['title' => '<em> Fish &#038; Chips &#8217;n&#8217; peas,<br>1<2 </em>']);

        $this->assertSame('Fish & Chips ’n’ peas, 1<2', $this->posts()->random()?->title);
    }

    private function contentOf(string $rendered): string
    {
        $this->withBlog();
        $this->publish(['content' => $rendered]);

        $post = $this->posts()->random();
        $this->assertNotNull($post);

        return $post->content;
    }
}

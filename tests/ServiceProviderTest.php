<?php

declare(strict_types=1);

namespace WordPressPosts\Tests;

use Illuminate\Support\ServiceProvider;
use WordPressPosts\WordPressPostsServiceProvider;

final class ServiceProviderTest extends TestCase
{
    public function test_the_config_publishes_with_the_wordpress_posts_config_tag(): void
    {
        $paths = ServiceProvider::pathsToPublish(WordPressPostsServiceProvider::class, 'wordpress-posts-config');

        $this->assertSame([config_path('wordpress-posts.php')], array_values($paths));
        $this->assertFileEquals(__DIR__ . '/../config/wordpress-posts.php', (string)array_key_first($paths));
    }
}

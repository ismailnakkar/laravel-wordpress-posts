<?php

declare(strict_types=1);

return [
    // The blog's public base URL, such as https://blog.example.com; its REST API must answer anonymous GETs.
    // Blank means no blog: nothing is read and no post is shown.
    'url' => env('WORDPRESS_POSTS_URL'),
];

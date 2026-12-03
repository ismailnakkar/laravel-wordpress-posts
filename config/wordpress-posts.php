<?php

declare(strict_types=1);

return [
    // The blog's public base URL, such as https://blog.example.com; its REST API must answer anonymous GETs.
    // Blank means no blog: nothing is read and no post is shown.
    'url' => env('WORDPRESS_POSTS_URL'),

    // Elements kept from the rendered post, without attributes. `br` is always kept; `script`, `style`,
    // `template`, SVG and MathML are always dropped. List formatting only: `div`, table parts, form
    // controls and raw-text elements can break the page. Cached posts change when they expire.
    'tags' => [
        'p', 'h2', 'h3', 'strong', 'em', 's', 'del', 'sup', 'sub', 'blockquote', 'ul', 'ol', 'li',
    ],
];

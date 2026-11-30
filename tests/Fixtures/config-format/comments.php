<?php

// Synthetic file covering how comments are converted
// Note: this header is moved before the namespace

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

return App::config([
    'app' => [
        // a comment before an entry
        'name' => 'demo # not a comment', // a trailing comment
        'description' => "# not a comment either\nmulti-line text\n",
        'pattern' => '^/(_profiler|_wdt)', // the pattern ? > must not end the PHP code

        'list' => [ // a comment opening a list
            // a comment before an item
            'first', // a trailing comment on an item
            'second',
        ],

        'nested' => [
            'enabled' => true,
            // a comment closing the "nested" block
        ],
        // a comment closing the "app" block

        // Note: this is text, not configuration
        // 'enabled' => false,
        // 'sub' => [
        //     // a nested comment
        //     'key' => 'value',
        //     'list' => ['a', 'b'],
        // ],
        // broken: [unclosed
        'empty' => null,
        // a comment in an empty section
    ],

    // 'when@dev' => [
    //     'app' => [
    //         // misaligned text in commented-out configuration
    //         'debug' => true,
    //     ],
    // ],
]);

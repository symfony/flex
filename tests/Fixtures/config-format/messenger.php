<?php

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

return App::config([
    'messenger' => [
        // Uncomment this (and the failed transport below) to send failed messages to this transport for later handling.
        // 'failure_transport' => 'failed',

        'transports' => [
            // https://symfony.com/doc/current/messenger.html#transport-configuration
            // 'async' => '%env(MESSENGER_TRANSPORT_DSN)%',
            // 'failed' => [
            //     'dsn' => 'doctrine://default?queue_name=failed',
            //     'sign' => true,
            // ],
            'sync' => 'sync://',
        ],

        'routing' => null,
        // Route your messages to the transports
        // 'App\Message\YourMessage' => 'async',
    ],

    // 'when@test' => [
    //     'messenger' => [
    //         'transports' => [
    //             // replace with your transport name here (e.g., my_transport: 'in-memory://')
    //             // For more Messenger testing tools, see https://github.com/zenstruck/messenger-test
    //             'async' => 'in-memory://',
    //         ],
    //     ],
    // ],
]);

<?php

// Synthetic file covering common route options

namespace Symfony\Component\Routing\Loader\Configurator;

return Routes::config([
    'index' => [
        'path' => '/',
        'controller' => 'App\Controller\Home::index',
        'methods' => ['GET', 'HEAD'],
        'defaults' => [
            'page' => 1,
        ],
        'requirements' => [
            'page' => '\d+',
        ],
    ],

    'when@dev' => [
        'debug' => [
            'path' => '/debug',
            'condition' => 'request.headers.get(\'X\') matches \'/foo/i\'',
        ],
    ],
]);

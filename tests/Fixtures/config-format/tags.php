<?php

// Synthetic file covering the YAML tags supported by the converter

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

return App::config([
    'parameters' => [
        'max' => \PHP_INT_MAX,
        'level' => \Monolog\Level::Debug,
        'suit' => \App\Suit::Hearts,
        'suit_value' => \App\Suit::Hearts->value,
        'suits' => \App\Suit::cases(),
        'multiline' => "first line\nsecond line with \$dollar and \"quotes\"\n",
    ],
    'services' => [
        '_defaults' => [
            'autowire' => false,
            'autoconfigure' => false,
        ],
        'App\Handler\Chain' => [
            'arguments' => [
                tagged_iterator('app.handler'),
                tagged_locator('app.handler', indexAttribute: 'key', exclude: ['App\Handler\Other'], excludeSelf: false),
                iterator([
                    service('app.first'),
                    service('app.second')->ignoreOnInvalid(),
                ]),
                service_locator([
                    'first' => service('app.first'),
                    'lazy' => service_closure('app.lazy'),
                ]),
                service_closure('app.uninitialized')->ignoreOnUninitialized(),
                abstract_arg('defined in a compiler pass'),
                '@app.plain',
            ],
        ],
    ],
]);

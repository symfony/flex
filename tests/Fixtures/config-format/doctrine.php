<?php

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

return App::config([
    'doctrine' => [
        'dbal' => [
            'url' => '%env(resolve:DATABASE_URL)%',

            // IMPORTANT: You MUST configure your server version,
            // either here or in the DATABASE_URL env var (see .env file)
            // 'server_version' => '16',

            'profiling_collect_backtrace' => '%kernel.debug%',
        ],
        'orm' => [
            'validate_xml_mapping' => true,
            'naming_strategy' => 'doctrine.orm.naming_strategy.underscore',
            'identity_generation_preferences' => [
                'Doctrine\DBAL\Platforms\PostgreSQLPlatform' => 'identity',
            ],
            'auto_mapping' => true,
            'mappings' => [
                'App' => [
                    'dir' => '%kernel.project_dir%/src/Entity',
                    'prefix' => 'App\Entity',
                ],
            ],
        ],
    ],

    'when@test' => [
        'doctrine' => [
            'dbal' => [
                // "TEST_TOKEN" is typically set by ParaTest
                'dbname_suffix' => '_test%env(default::TEST_TOKEN)%',
            ],
        ],
    ],

    'when@prod' => [
        'doctrine' => [
            'orm' => [
                'query_cache_driver' => [
                    'pool' => 'doctrine.system_cache_pool',
                ],
                'result_cache_driver' => [
                    'pool' => 'doctrine.result_cache_pool',
                ],
            ],
        ],

        'cache' => [
            'pools' => [
                'doctrine.result_cache_pool' => null,
                'doctrine.system_cache_pool' => [
                    'adapter' => 'cache.system',
                ],
            ],
        ],
    ],
]);

<?php

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

return App::config([
    'security' => [
        // https://symfony.com/doc/current/security.html#registering-the-user-hashing-passwords
        'password_hashers' => [
            'Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface' => 'auto',
        ],

        // https://symfony.com/doc/current/security.html#loading-the-user-the-user-provider
        'providers' => [
            'users_in_memory' => [
                'memory' => null,
            ],
        ],

        'firewalls' => [
            'dev' => [
                // Ensure dev tools and static assets are always allowed
                'pattern' => '^/(_profiler(/|$)|(_wdt|assets|build)/)',
                'security' => false,
            ],
            'main' => [
                'lazy' => true,
                'provider' => 'users_in_memory',
                'user_checker_on_refresh' => true,

                // Activate different ways to authenticate:
                // https://symfony.com/doc/current/security.html#the-firewall

                // https://symfony.com/doc/current/security/impersonating_user.html
                // 'switch_user' => true,
            ],
        ],

        // Note: Only the *first* matching rule is applied
        'access_control' => null,
        // [
        //     'path' => '^/admin',
        //     'roles' => 'ROLE_ADMIN',
        // ],
        // [
        //     'path' => '^/profile',
        //     'roles' => 'ROLE_USER',
        // ],
    ],
]);

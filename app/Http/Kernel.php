<?php

namespace App\Http;

use Illuminate\Foundation\Http\Kernel as HttpKernel;

class Kernel extends HttpKernel
{
    protected $middleware = [
        \Fruitcake\Cors\HandleCors::class,
    ];

    protected $middlewareGroups = [
        'api' => [
            // Límite general POR USUARIO (token JWT), no por IP. Ver RouteServiceProvider.
            'throttle:api',
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
        ],
    ];

    protected $routeMiddleware = [
        'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
        'jwt'      => \App\Modules\Auth\Middleware\JwtMiddleware::class,
        'role'     => \App\Modules\Auth\Middleware\RoleMiddleware::class,
        'hermes.service' => \App\Modules\Auth\Middleware\HermesServiceMiddleware::class,
    ];
}

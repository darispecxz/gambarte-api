<?php

return [
    'secret'  => env('JWT_SECRET', ''),

    // Access token: vigencia corta (30 min) pensada para operaciones de caja.
    'ttl'     => (int) env('JWT_TTL', 1800),        // segundos (30 min)

    // Refresh token: vigencia máxima del cookie. Coincide con el tope absoluto
    // de sesión; una rotación NO extiende el vencimiento más allá de este tope.
    'refresh_ttl' => (int) env('JWT_REFRESH_TTL', 28800), // 8 horas

    // Tope absoluto de sesión (login + este valor), aunque exista actividad
    // continua. Por defecto igual a refresh_ttl.
    'absolute_ttl' => (int) env('JWT_ABSOLUTE_TTL', (int) env('JWT_REFRESH_TTL', 28800)),

    // Inactividad: si no hay actividad (renovación) en esta ventana, el refresh
    // se rechaza y la sesión queda bloqueada. 30 min.
    'idle_ttl' => (int) env('JWT_IDLE_TTL', 1800),

    'algo'    => env('JWT_ALGO', 'HS256'),
    'issuer'  => env('JWT_ISSUER', 'cgrapi'),

    // Cookie HttpOnly que transporta el refresh token (nunca va a localStorage).
    'cookie' => [
        'name'      => env('JWT_COOKIE_NAME', 'pos_refresh'),
        'path'      => env('JWT_COOKIE_PATH', '/api/auth'),
        'domain'    => env('JWT_COOKIE_DOMAIN', null),
        'secure'    => filter_var(env('JWT_COOKIE_SECURE', true), FILTER_VALIDATE_BOOL),
        // 'lax' funciona porque POS y API comparten dominio registrable (owl-tech.net).
        // Usar 'none' (requiere secure) si alguna vez quedan en dominios distintos.
        'same_site' => env('JWT_COOKIE_SAMESITE', 'lax'),
    ],
];

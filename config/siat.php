<?php

return [
    /*
     * This value is read while Laravel builds its configuration cache. Do not
     * read SIAT_BASE_URL directly with env() from application code: .env is
     * intentionally not loaded once that cache exists.
     */
    'base_url' => env('SIAT_BASE_URL', 'http://localhost:8080/api'),

    // 1=produccion, 2=pruebas/piloto.
    'codigo_ambiente' => (int) env('SIAT_CODIGO_AMBIENTE', 1),
];

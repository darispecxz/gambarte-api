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

    /*
     * Dominio base del consultor de QR de SIAT. Debe seguir el mismo ambiente
     * que la facturacion: produccion (1) usa el sitio real, pruebas (2) el
     * piloto. De lo contrario el QR de una factura real apunta al piloto.
     */
    'qr_base_url' => ((int) env('SIAT_CODIGO_AMBIENTE', 1)) === 2
        ? 'https://piloto.siat.impuestos.gob.bo'
        : 'https://siat.impuestos.gob.bo',
];

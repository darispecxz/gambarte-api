<?php

return [
    // Hermes -> CGR: only HermesHub uses these to retrieve private PDFs/reports.
    'service_key' => env('HERMES_SERVICE_KEY', ''),
    'jwt_secret'  => env('HERMES_JWT_SECRET', ''),
    'jwt_issuer'  => env('HERMES_JWT_ISSUER', 'hermes-hub'),

    // POS integration -> Hermes: used server-to-server by CGR API. Never send to Angular.
    'hub_base_url' => env('HERMES_HUB_BASE_URL', ''),
    'pos_to_hermes_service_key' => env('POS_TO_HERMES_SERVICE_KEY', ''),
    'pos_to_hermes_jwt_secret' => env('POS_TO_HERMES_JWT_SECRET', ''),
    'account_code' => env('HERMES_ACCOUNT_CODE', 'gambarte-documentos'),
];

<?php

namespace App\Modules\Cajero\Controllers;

use App\Modules\Cajero\Services\CajeroCambioService;
use App\Modules\Cajero\Services\CajeroRemesaService;
use App\Modules\Cajero\Services\CajeroGiroService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class HermesDocumentController
{
    private $cambio;
    private $remesa;
    private $giro;

    public function __construct(CajeroCambioService $cambio, CajeroRemesaService $remesa, CajeroGiroService $giro)
    {
        $this->cambio = $cambio;
        $this->remesa = $remesa;
        $this->giro = $giro;
    }

    public function show(Request $request, string $type, int $id)
    {
        $documents = [
            'change-invoice' => function () use ($id) { return $this->cambio->facturaPdf($id); },
            'remittance-receipt' => function () use ($id) { return $this->remesa->comprobantePdf($id); },
            'remittance-invoice' => function () use ($id) { return $this->remesa->facturaPdf($id); },
            'remittance-payment-receipt' => function () use ($id) { return $this->remesa->comprobantePagoPdf($id); },
            'national-transfer-receipt' => function () use ($id) { return $this->giro->comprobantePdf($id); },
            'national-transfer-payment-receipt' => function () use ($id) { return $this->giro->comprobantePagoPdf($id); },
        ];
        if (!isset($documents[$type])) abort(404);

        $result = $documents[$type]();
        $correlationId = (string) $request->header('X-Correlation-Id', '');
        Log::channel(config('logging.default'))->info('Hermes document delivered to service', [
            'document_type' => $type, 'document_id' => $id, 'correlation_id' => $correlationId ?: null,
            'service_sub' => $request->attributes->get('hermes_claims')['sub'] ?? null, 'ip' => $request->ip(),
        ]);

        return response($result['binary'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$result['filename']}\"",
            'Content-Length' => strlen($result['binary']),
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
        ]);
    }
}

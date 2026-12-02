<?php

namespace App\Modules\Cajero\Controllers;

use App\Modules\Cajero\Services\HermesDeliveryService;
use App\Modules\Shared\Http\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CajeroHermesController extends ApiController
{
    public function __construct(private HermesDeliveryService $service) {}

    public function enviarDocumento(Request $request): JsonResponse
    {
        $claims = $request->attributes->get('jwt_claims', []);
        $recipient = preg_replace('/\s+/', '', (string) $request->input('recipient', ''));
        $key = trim((string) $request->input('idempotency_key', ''));
        if (!preg_match('/^\+?[1-9]\d{7,14}$/', $recipient) || !preg_match('/^[A-Za-z0-9._:-]{12,160}$/', $key)) {
            return $this->error('Destinatario o clave de idempotencia inválidos.', 422);
        }
        $variables = (array) $request->input('template_variables', []);
        if (count($variables) > 20 || array_filter($variables, fn ($v) => !is_scalar($v) || mb_strlen((string) $v) > 300)) {
            return $this->error('Variables de plantilla inválidas.', 422);
        }
        $result = $this->service->request([
            'recipient' => $recipient,
            'document_type' => $request->input('document_type'),
            'document_id' => $request->input('document_id'),
            'filename' => $request->input('filename'),
            'idempotency_key' => $key,
            'template_variables' => $variables,
        ], (int) ($claims['user']['cod_usuario'] ?? 0), (int) ($claims['agencia']['id_agencia'] ?? 0));
        return $result['success'] ? $this->ok($result['data'], $result['message']) : $this->error($result['message'], 422);
    }
}

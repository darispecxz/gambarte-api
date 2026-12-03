<?php

namespace App\Modules\Cajero\Services;

use App\Modules\Shared\Database\RawConnection as DB;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;

/** Sends document jobs to HermesHub with a service-only credential. */
class HermesDeliveryService
{
    private const TYPES = [
        'CHANGE_INVOICE', 'REMITTANCE_RECEIPT', 'REMITTANCE_INVOICE',
        'REMITTANCE_PAYMENT_RECEIPT', 'NATIONAL_TRANSFER_RECEIPT',
        'NATIONAL_TRANSFER_PAYMENT_RECEIPT',
    ];

    public function request(array $input, int $codUsuario, int $idAgencia): array
    {
        $type = (string) ($input['document_type'] ?? '');
        $id = (int) ($input['document_id'] ?? 0);
        if (!in_array($type, self::TYPES, true) || $id <= 0) {
            return ['success' => false, 'message' => 'Documento solicitado inválido.'];
        }
        if (!$this->maySendDocument($type, $id, $codUsuario, $idAgencia)) {
            return ['success' => false, 'message' => 'No autorizado para enviar este documento.'];
        }

        $base = rtrim((string) config('hermes.hub_base_url'), '/');
        $key = (string) config('hermes.pos_to_hermes_service_key');
        $secret = (string) config('hermes.pos_to_hermes_jwt_secret');
        if (!$base || !$key || !$secret) {
            return ['success' => false, 'message' => 'La integración Hermes no está configurada.'];
        }

        $now = time();
        $token = JWT::encode([
            'iss' => 'cgrapi', 'aud' => 'hermes-hub', 'sub' => 'cgrapi-document-service',
            'scope' => ['document-deliveries:write'], 'iat' => $now, 'exp' => $now + 60,
            'jti' => $this->uuid(),
        ], $secret, 'HS256');

        $body = [
            'applicationCode' => 'gambarte',
            'accountCode' => (string) config('hermes.account_code'),
            'recipient' => (string) $input['recipient'],
            'documentType' => $type,
            'documentId' => (string) $id,
            'filename' => $this->safeFilename((string) ($input['filename'] ?? 'comprobante.pdf')),
            'idempotencyKey' => (string) $input['idempotency_key'],
            // An empty PHP array serializes as JSON []; HermesHub expects a JSON object.
            'templateVariables' => (object) ($input['template_variables'] ?? []),
        ];

        try {
            $response = Http::timeout(15)->acceptJson()->withHeaders([
                'Authorization' => 'Bearer ' . $token,
                'X-CGR-Service-Key' => $key,
            ])->post($base . '/api/v1/document-deliveries', $body);
        } catch (\Throwable $e) {
            report($e);
            return ['success' => false, 'message' => 'Hermes no respondió. El documento no fue enviado.'];
        }
        if (!$response->successful()) {
            return ['success' => false, 'message' => 'Hermes rechazó la solicitud de envío.'];
        }
        return ['success' => true, 'data' => $response->json(), 'message' => 'Solicitud de envío registrada.'];
    }

    /** Authorize against authoritative CGR records, never against a browser-provided agency. */
    private function maySendDocument(string $type, int $id, int $user, int $agency): bool
    {
        $sql = match ($type) {
            'CHANGE_INVOICE' => 'SELECT 1 FROM cambio WHERE id_cambio = :id AND id_agencia = :agency AND cod_usuario = :user LIMIT 1',
            'REMITTANCE_RECEIPT', 'REMITTANCE_INVOICE' => 'SELECT 1 FROM remesa WHERE id_remesa = :id AND id_agencia = :agency AND cod_usuario = :user LIMIT 1',
            'REMITTANCE_PAYMENT_RECEIPT' => 'SELECT 1 FROM pago p JOIN remesa r ON r.codigo = p.codigo WHERE p.id_pago = :id AND r.id_agencia = :agency LIMIT 1',
            'NATIONAL_TRANSFER_RECEIPT' => 'SELECT 1 FROM giro WHERE id_giro = :id AND id_agencia_origen = :agency AND cod_usuario = :user LIMIT 1',
            'NATIONAL_TRANSFER_PAYMENT_RECEIPT' => 'SELECT 1 FROM pago p JOIN giro g ON g.codigo = p.codigo WHERE p.id_pago = :id AND g.id_agencia_destino = :agency LIMIT 1',
            default => null,
        };
        return $sql !== null && DB::selectOne($sql, [':id' => $id, ':agency' => $agency, ':user' => $user]) !== null;
    }

    private function safeFilename(string $filename): string
    {
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($filename)) ?: 'comprobante.pdf';
        return substr($name, 0, 120);
    }

    private function uuid(): string
    {
        $b = random_bytes(16); $b[6] = chr((ord($b[6]) & 0x0f) | 0x40); $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}

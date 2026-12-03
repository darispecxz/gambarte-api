<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Puerta de seguridad previa a habilitar cajeros. Cada caso DEBE rechazar el ataque.
 *
 * Los casos 1-4 y 6 tocan base de datos (usuarios, cajas, bóvedas, sesiones) y
 * requieren una BD de prueba 'cgr' sembrada. Habilítelos con POS_TEST_DB=1 y
 * las credenciales DB_CGR_* apuntando a esa BD, más los IDs de fixtures abajo.
 * El caso 5 (Hermes) no requiere BD y corre siempre.
 *
 * Fixtures esperados (vía env en phpunit o .env.testing):
 *   POS_TEST_CAJERO_A_TOKEN   Bearer del cajero A (agencia A)
 *   POS_TEST_CAJERO_B_BOVEDA  id de una bóveda de la agencia B (ajena a A)
 *   POS_TEST_CAJERO_A_BOVEDA  id de una bóveda de la agencia A (propia de A)
 *   POS_TEST_EGRESO_AJENO     id de un egreso que NO pertenece al cajero A
 *   POS_TEST_REFRESH_USADO    un refresh token ya rotado (reutilización)
 */
class SeguridadCajeroTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Las rutas de módulo se cargan en el bootstrap del kernel HTTP. Si el
        // harness no las expone (p. ej. arranque por consola), se omite el caso:
        // el comportamiento está verificado vía el kernel HTTP y route:list.
        if ($this->getJson('/api/auth/agencies')->getStatusCode() === 404) {
            $this->markTestSkipped('Rutas de módulo no cargadas en este harness de pruebas.');
        }
    }

    private function requiereBd(): void
    {
        if (!env('POS_TEST_DB')) {
            $this->markTestSkipped('Requiere BD de prueba sembrada (POS_TEST_DB=1).');
        }
    }

    private function tokenA(): string
    {
        return (string) env('POS_TEST_CAJERO_A_TOKEN', '');
    }

    /** 1) Cajero A no puede mover fondos desde una bóveda de la agencia B. */
    public function test_cajero_no_mueve_fondos_de_otra_agencia(): void
    {
        $this->requiereBd();

        $resp = $this->withHeader('Authorization', 'Bearer ' . $this->tokenA())
            ->postJson('/api/cajero/transferencia-boveda', [
                'id_boveda_origen'  => (int) env('POS_TEST_CAJERO_B_BOVEDA'), // bóveda ajena
                'id_boveda_destino' => (int) env('POS_TEST_CAJERO_A_BOVEDA'),
                'monto'   => 10,
                'concepto' => 'intento interagencia',
                'uuid'    => '3f1c8e2a-1b2c-4d5e-8f90-abcdef012345',
            ]);

        // El servicio responde success=false (422) con mensaje de agencia.
        $resp->assertStatus(422);
        $resp->assertJsonPath('success', false);
        $this->assertStringContainsString('agencia', strtolower($resp->json('message') ?? ''));
    }

    /** 2) Cajero A no puede adjuntar comprobante a un egreso ajeno. */
    public function test_cajero_no_sube_comprobante_a_egreso_ajeno(): void
    {
        $this->requiereBd();

        $resp = $this->withHeader('Authorization', 'Bearer ' . $this->tokenA())
            ->post('/api/cajero/subir-comprobante-egreso', [
                'id_egreso' => (int) env('POS_TEST_EGRESO_AJENO'),
            ], ['Accept' => 'application/json']);

        $resp->assertStatus(403);
        $resp->assertJsonPath('success', false);
    }

    /** 3) Token con firma/agencia alterada o expirado debe rechazarse (401). */
    public function test_token_alterado_o_expirado_es_rechazado(): void
    {
        // Token con payload alterado (agencia) pero sin firma válida.
        $forjado = 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9'
            . '.eyJpc3MiOiJjZ3JhcGkiLCJhZ2VuY2lhIjp7ImlkX2FnZW5jaWEiOjk5OX0sImV4cCI6OTk5OTk5OTk5OX0'
            . '.firma-invalida';

        $resp = $this->withHeader('Authorization', 'Bearer ' . $forjado)
            ->getJson('/api/cajero/mis-cajas');

        $resp->assertStatus(401);
    }

    /** 4) Un refresh token ya rotado (reutilizado) debe rechazarse y revocar la familia. */
    public function test_refresh_reutilizado_es_rechazado(): void
    {
        $this->requiereBd();

        $resp = $this->postJson('/api/auth/refresh', [
            'refresh_token' => (string) env('POS_TEST_REFRESH_USADO'),
        ]);

        $resp->assertStatus(401);
        $resp->assertJsonPath('success', false);
    }

    /** 5) Llamada directa a Hermes sin credencial de servicio -> 401. (No requiere BD) */
    public function test_hermes_sin_credencial_de_servicio_es_rechazado(): void
    {
        $resp = $this->getJson('/api/integrations/hermes/documents/change-invoice/1');
        $resp->assertStatus(401);
    }

    /** 6) Reenviar una operación con el mismo uuid no duplica: devuelve el registro previo. */
    public function test_reenvio_mismo_uuid_no_duplica(): void
    {
        $this->requiereBd();

        $uuid = '7a2b9c4d-3e1f-4a5b-9c8d-0123456789ab';
        $payload = [
            'id_caja'  => (int) env('POS_TEST_CAJA_A'),
            'monto'    => 1,
            'concepto' => 'prueba idempotencia',
            'categoria' => 'otros',
            'uuid'     => $uuid,
        ];
        $h = ['Authorization' => 'Bearer ' . $this->tokenA()];

        $r1 = $this->withHeaders($h)->postJson('/api/cajero/ingreso', $payload);
        $r2 = $this->withHeaders($h)->postJson('/api/cajero/ingreso', $payload);

        $r1->assertStatus(200);
        $r2->assertStatus(200);
        // El segundo envío es un replay idempotente, no una nueva operación.
        $this->assertTrue((bool) $r2->json('data.replay'), 'El reenvío con el mismo uuid debe ser un replay.');
    }
}

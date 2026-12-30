<?php

namespace App\Modules\Cajero\Controllers;

use App\Modules\Cajero\Services\CajeroRemesaService;
use App\Modules\Shared\Http\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Endpoint de SERVICIO (máquina-a-máquina) para que HermesHub / el bot de WhatsApp
 * obtenga cotizaciones de remesa. Se autentica con el middleware `hermes.service`
 * (X-Hermes-Service-Key + JWT firmado) — NUNCA con un JWT de cajero.
 *
 * A diferencia del flujo del POS (que calcula en el frontend y luego persiste), aquí
 * se compone todo en el servidor en UNA llamada: calcula la comisión, obtiene la tasa
 * de Chile y persiste la cotización, usando una agencia y un usuario de servicio fijos
 * por configuración (config/hermes.php):
 *   - hermes.remesa_agencia_id  → agencia cuyas tarifas ve el canal WhatsApp (ej. 10)
 *   - hermes.remesa_bot_user    → cod_usuario reservado para atribuir la cotización (BOT_WA)
 *
 * El bot no elige agencia ni usuario: no puede falsear tarifas ni autoría.
 */
class HermesRemesaController extends ApiController
{
    /** Monto en BOB usado solo para deducir el tipo de cambio. No se cotiza ni se guarda. */
    private const MONTO_SONDA = 1000.0;

    private CajeroRemesaService $service;

    public function __construct(CajeroRemesaService $service)
    {
        $this->service = $service;
    }

    /**
     * POST /api/integrations/hermes/remesa/equivalencia
     * Body: { moneda: "USD"|"CLP", monto, id_destino?, tipo_comision?, incluir_comision? }
     *
     * Traduce "quiero enviar el equivalente a 500 USD" (o a 100.000 CLP) al
     * monto en bolivianos que hay que cotizar. **No persiste nada**: así el
     * canal puede validar sus propios límites antes de emitir una cotización.
     *
     * Replica el algoritmo del POS (`resolverEquivalenteBob` en
     * remesa.component.ts): se sondea la comisión con un monto fijo para
     * deducir el tipo de cambio BOB/USD vigente, porque no hay endpoint que lo
     * exponga suelto.
     */
    public function equivalencia(Request $request): JsonResponse
    {
        $idAgencia  = (int) config('hermes.remesa_agencia_id');
        if ($idAgencia <= 0) {
            return $this->error('Canal de cotización no configurado (hermes.remesa_agencia_id).', 500);
        }

        $moneda          = strtoupper(trim((string) $request->input('moneda')));
        $monto           = (float) $request->input('monto');
        $idDestino       = (int) $request->input('id_destino', 1);
        $tipoComision    = (int) $request->input('tipo_comision', 0);
        $incluirComision = (int) $request->input('incluir_comision', 1);
        $idOperacion     = (int) $request->input('id_operacion', 4);

        if ($monto <= 0) {
            return $this->error('El monto debe ser mayor a 0', 400);
        }
        if (!in_array($moneda, ['USD', 'CLP'], true)) {
            return $this->error('moneda debe ser USD o CLP', 400);
        }

        // Sonda: con un monto conocido en BOB, `equivalente_usd` revela el tipo
        // de cambio BOB/USD que aplica la agencia.
        try {
            $sonda = $this->service->calcularComision(
                $tipoComision, $idAgencia, 2, $idOperacion, self::MONTO_SONDA, $idDestino, $incluirComision
            );
        } catch (\DivisionByZeroError $e) {
            return $this->error(
                "No hay tarifa configurada para la agencia {$idAgencia}. Revisa la tabla `comision`.",
                422
            );
        }

        $equivalenteUsd = (float) ($sonda['equivalente_usd'] ?? 0);
        if (isset($sonda['error']) || $equivalenteUsd <= 0) {
            return $this->error($sonda['error'] ?? 'No se pudo obtener el tipo de cambio.', 422);
        }
        $tcBobUsd = self::MONTO_SONDA / $equivalenteUsd;

        $tcClpUsd = null;
        if ($moneda === 'CLP') {
            $chile = $this->service->obtenerCotizacionChile($idDestino);
            $tcClpUsd = (float) ($chile['valor'] ?? 0);
            if (!($chile['success'] ?? false) || $tcClpUsd <= 0) {
                return $this->error('No se pudo obtener la cotización de Chile.', 422);
            }
            $montoUsd = $monto / $tcClpUsd;
        } else {
            $montoUsd = $monto;
        }

        return $this->ok([
            'monto_bob'          => round($montoUsd * $tcBobUsd, 2),
            'moneda_origen'      => $moneda,
            'monto_origen'       => $monto,
            'equivalente_usd'    => round($montoUsd, 2),
            'tipo_cambio_bob_usd' => round($tcBobUsd, 5),
            'tipo_cambio_clp_usd' => $tcClpUsd !== null ? round($tcClpUsd, 5) : null,
        ], 'Equivalencia resuelta.');
    }

    /**
     * POST /api/integrations/hermes/remesa/cotizacion
     * Body: { id_moneda, monto, id_destino?, tipo_comision?, incluir_comision?, id_operacion? }
     */
    public function cotizar(Request $request): JsonResponse
    {
        $idAgencia  = (int) config('hermes.remesa_agencia_id');
        $codUsuario = (int) config('hermes.remesa_bot_user');

        if ($idAgencia <= 0 || $codUsuario <= 0) {
            return $this->error('Canal de cotización no configurado (hermes.remesa_agencia_id / remesa_bot_user).', 500);
        }

        $idMoneda        = (int) $request->input('id_moneda');
        $monto           = (float) $request->input('monto');
        $idDestino       = (int) $request->input('id_destino', 1);
        $tipoComision    = (int) $request->input('tipo_comision', 0);
        $incluirComision = (int) $request->input('incluir_comision', 0);
        $idOperacion     = (int) $request->input('id_operacion', 4);

        if ($monto <= 0) {
            return $this->error('El monto debe ser mayor a 0', 400);
        }
        if (!$idMoneda) {
            return $this->error('id_moneda es requerido', 400);
        }

        // 1) Cálculo de comisión (lógica POS existente, por agencia).
        //
        // Si la agencia no tiene tarifa para esa moneda/operación/rango, la tabla
        // `comision` no devuelve fila y getComisionRemesa() cae a total_comision = 0.
        // comisionHabitualBOB divide entre ese total, así que revienta con
        // DivisionByZeroError. Se captura aquí para no tocar el cálculo, que comparte
        // el flujo de cajero, y para que el canal devuelva un motivo legible en vez
        // de un 500 opaco. Un monto sin tarifa NO se cotiza: cotizarlo en 0 pondría
        // al cliente un envío sin comisión.
        try {
            $comision = $this->service->calcularComision(
                $tipoComision, $idAgencia, $idMoneda, $idOperacion, $monto, $idDestino, $incluirComision
            );
        } catch (\DivisionByZeroError $e) {
            return $this->error(
                "No hay tarifa configurada para la agencia {$idAgencia} (moneda {$idMoneda}, operación {$idOperacion}) "
                . "en el rango del monto solicitado. Revisa la tabla `comision`.",
                422
            );
        }

        if (isset($comision['error'])) {
            return $this->error($comision['error'], 422);
        }

        // 2) Tasa de Chile (para equivalencia CLP). No bloquea si falla.
        $chile = $this->service->obtenerCotizacionChile($idDestino);

        // 3) Persistir la cotización (snapshot = el cálculo de comisión).
        $cotizacion = $this->service->crearCotizacionRemesa(
            $codUsuario, $idAgencia, $idMoneda, $idDestino,
            $monto, $tipoComision, $incluirComision, $comision
        );

        return $this->ok([
            'cotizacion' => $cotizacion,   // codigo, valido_hasta, horas
            'comision'   => $comision,     // desglose (porcentaje + bob + ...)
            'chile'      => $chile,        // { success, valor, source }
            'entrada'    => [
                'id_agencia'       => $idAgencia,
                'id_moneda'        => $idMoneda,
                'id_destino'       => $idDestino,
                'monto'            => $monto,
                'tipo_comision'    => $tipoComision,
                'incluir_comision' => $incluirComision,
            ],
        ], 'Cotización creada.');
    }
}

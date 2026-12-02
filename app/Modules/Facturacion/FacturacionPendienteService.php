<?php

namespace App\Modules\Facturacion;

use App\Modules\Shared\Database\RawConnection as DB;

/**
 * Conserva facturas que no se pueden construir todavía porque falta la
 * configuración fiscal (punto de venta, CUIS o CUFD). No sustituye a
 * fe_factura: ésta se crea al emitir realmente la factura.
 */
class FacturacionPendienteService
{
    public function encolarCambio(
        int $idCambio,
        int $idOperacion,
        int $idAgencia,
        string $loginUsuario,
        array $cambioData,
        array $clienteFacturacion,
        string $fechaOperacion,
        string $motivo
    ): void {
        DB::execute("INSERT INTO pos_facturacion_pendiente (
                tipo_referencia, id_referencia, id_tipo_operacion, id_agencia,
                login_usuario, cambio_json, cliente_json, fecha_operacion,
                estado, intentos, ultimo_error, created_at, updated_at
            ) VALUES (
                'cambio', :referencia, :tipo, :agencia,
                :usuario, :cambio, :cliente, :fecha,
                'PENDIENTE_CONFIGURACION', 0, :error, NOW(3), NOW(3)
            ) ON DUPLICATE KEY UPDATE
                estado = IF(estado = 'FACTURADA', estado, 'PENDIENTE_CONFIGURACION'),
                ultimo_error = IF(estado = 'FACTURADA', ultimo_error, VALUES(ultimo_error)),
                updated_at = NOW(3)", [
            ':referencia' => $idCambio,
            ':tipo'       => $idOperacion,
            ':agencia'    => $idAgencia,
            ':usuario'    => $loginUsuario,
            ':cambio'     => json_encode($cambioData, JSON_UNESCAPED_UNICODE),
            ':cliente'    => json_encode($clienteFacturacion, JSON_UNESCAPED_UNICODE),
            ':fecha'      => $fechaOperacion,
            ':error'      => mb_substr($motivo, 0, 1000),
        ]);
    }

    /** @return array{emitidas:int,pendientes:int} */
    public function procesarCambios(int $limite = 100): array
    {
        $limite = max(1, min($limite, 500));
        $pendientes = DB::select("SELECT * FROM pos_facturacion_pendiente
            WHERE tipo_referencia = 'cambio' AND estado = 'PENDIENTE_CONFIGURACION'
            ORDER BY created_at ASC LIMIT {$limite}");

        $emitidas = 0;
        $sinConfig = 0;
        foreach ($pendientes as $pendiente) {
            try {
                DB::transaction(function () use ($pendiente) {
                    (new FacturacionService())->facturarCambio(
                        (int) $pendiente['id_referencia'],
                        (int) $pendiente['id_tipo_operacion'],
                        (int) $pendiente['id_agencia'],
                        $pendiente['login_usuario'],
                        json_decode($pendiente['cambio_json'], true, 512, JSON_THROW_ON_ERROR),
                        json_decode($pendiente['cliente_json'], true, 512, JSON_THROW_ON_ERROR),
                        $pendiente['fecha_operacion']
                    );
                    DB::execute("UPDATE pos_facturacion_pendiente
                        SET estado = 'FACTURADA', intentos = intentos + 1,
                            ultimo_error = NULL, updated_at = NOW(3)
                        WHERE id = :id", [':id' => $pendiente['id']]);
                });
                $emitidas++;
            } catch (\RuntimeException $e) {
                DB::execute("UPDATE pos_facturacion_pendiente
                    SET intentos = intentos + 1, ultimo_error = :error, updated_at = NOW(3)
                    WHERE id = :id", [
                    ':id' => $pendiente['id'],
                    ':error' => mb_substr($e->getMessage(), 0, 1000),
                ]);
                $sinConfig++;
            }
        }

        return ['emitidas' => $emitidas, 'pendientes' => $sinConfig];
    }
}

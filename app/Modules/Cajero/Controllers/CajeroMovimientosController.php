<?php

namespace App\Modules\Cajero\Controllers;

use App\Modules\Cajero\Services\CajeroMovimientosService;
use App\Modules\Shared\Http\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CajeroMovimientosController extends ApiController
{
    private CajeroMovimientosService $service;

    public function __construct(CajeroMovimientosService $service)
    {
        $this->service = $service;
    }

    private function claims(Request $request): array
    {
        return $request->attributes->get('jwt_claims');
    }

    /** Idempotency-Key: UUID del cliente, estable entre reintentos. Error 400 si falta o es inválido. */
    private function requireUuid(Request $request)
    {
        $uuid = trim((string) $request->input('uuid', ''));
        if (!$uuid || !CajeroMovimientosService::esUuidValido($uuid)) {
            return $this->error('uuid válido es requerido (clave de idempotencia).', 400);
        }
        return $uuid;
    }

    public function solicitarFondos(Request $request): JsonResponse
    {
        $claims     = $this->claims($request);
        $codUsuario = $claims['user']['cod_usuario'];
        $idAgencia  = $claims['agencia']['id_agencia'];

        $idCaja   = (int) $request->input('id_caja');
        $monto    = (float) $request->input('monto');
        $concepto = trim($request->input('concepto', ''));

        if (!$idCaja) return $this->error('id_caja es requerido', 400);
        if ($monto <= 0) return $this->error('monto debe ser mayor a 0', 400);

        $result = $this->service->solicitarFondos($codUsuario, $idAgencia, $idCaja, $monto, $concepto, (array) $request->input('cortes', []), $request->ip());
        return $result['success'] ? $this->ok($result['data'], $result['message']) : $this->error($result['message'], 422);
    }

    public function traspasoBoveda(Request $request): JsonResponse
    {
        $claims     = $this->claims($request);
        $codUsuario = $claims['user']['cod_usuario'];
        $idAgencia  = $claims['agencia']['id_agencia'];

        $idCaja   = (int) $request->input('id_caja');
        $monto    = (float) $request->input('monto');
        $concepto = trim($request->input('concepto', ''));

        if (!$idCaja) return $this->error('id_caja es requerido', 400);
        if ($monto <= 0) return $this->error('monto debe ser mayor a 0', 400);
        $uuid = $this->requireUuid($request);
        if ($uuid instanceof JsonResponse) return $uuid;

        $result = $this->service->traspasoBoveda($codUsuario, $idAgencia, $idCaja, $monto, $concepto, (array) $request->input('cortes', []), $request->ip(), $uuid);
        return $result['success'] ? $this->ok($result['data'], $result['message']) : $this->error($result['message'], 422);
    }

    public function traspasoCajero(Request $request): JsonResponse
    {
        $claims     = $this->claims($request);
        $codUsuario = $claims['user']['cod_usuario'];
        $idAgencia  = $claims['agencia']['id_agencia'];

        $idCajaOrigen  = (int) $request->input('id_caja_origen');
        $idCajaDestino = (int) $request->input('id_caja_destino');
        $monto         = (float) $request->input('monto');
        $concepto      = trim($request->input('concepto', ''));

        if (!$idCajaOrigen) return $this->error('id_caja_origen es requerido', 400);
        if (!$idCajaDestino) return $this->error('id_caja_destino es requerido', 400);
        if ($monto <= 0) return $this->error('monto debe ser mayor a 0', 400);
        $uuid = $this->requireUuid($request);
        if ($uuid instanceof JsonResponse) return $uuid;

        $result = $this->service->traspasoCajero($codUsuario, $idAgencia, $idCajaOrigen, $idCajaDestino, $monto, $concepto, (array) $request->input('cortes', []), $request->ip(), $uuid);
        return $result['success'] ? $this->ok($result['data'], $result['message']) : $this->error($result['message'], 422);
    }

    public function transferenciaBoveda(Request $request): JsonResponse
    {
        $claims     = $this->claims($request);
        $codUsuario = $claims['user']['cod_usuario'];
        $idAgencia  = $claims['agencia']['id_agencia'];

        $idBovedaOrigen  = (int) $request->input('id_boveda_origen');
        $idBovedaDestino = (int) $request->input('id_boveda_destino');
        $monto           = (float) $request->input('monto');
        $concepto        = trim($request->input('concepto', ''));

        if (!$idBovedaOrigen) return $this->error('id_boveda_origen es requerido', 400);
        if (!$idBovedaDestino) return $this->error('id_boveda_destino es requerido', 400);
        if ($monto <= 0) return $this->error('monto debe ser mayor a 0', 400);
        $uuid = $this->requireUuid($request);
        if ($uuid instanceof JsonResponse) return $uuid;

        $result = $this->service->transferenciaBoveda($codUsuario, $idAgencia, $idBovedaOrigen, $idBovedaDestino, $monto, $concepto, (array) $request->input('cortes', []), $request->ip(), $uuid);
        return $result['success'] ? $this->ok($result['data'], $result['message']) : $this->error($result['message'], 422);
    }

    /** Transferencia de una caja a la bóveda de una agencia (la propia u otra). */
    public function transferenciaCajaAgencia(Request $request): JsonResponse
    {
        $claims     = $this->claims($request);
        $codUsuario = $claims['user']['cod_usuario'];
        $idAgencia  = $claims['agencia']['id_agencia'];

        $idCaja           = (int) $request->input('id_caja');
        $idAgenciaDestino = (int) $request->input('id_agencia_destino');
        $idBovedaDestino  = $request->filled('id_boveda_destino') ? (int) $request->input('id_boveda_destino') : null;
        $monto            = (float) $request->input('monto');
        $concepto         = trim($request->input('concepto', ''));

        if (!$idCaja) return $this->error('id_caja es requerido', 400);
        if (!$idAgenciaDestino) return $this->error('id_agencia_destino es requerido', 400);
        if ($monto <= 0) return $this->error('monto debe ser mayor a 0', 400);
        $uuid = $this->requireUuid($request);
        if ($uuid instanceof JsonResponse) return $uuid;

        $result = $this->service->transferenciaCajaAgencia(
            $codUsuario, $idAgencia, $idCaja, $idAgenciaDestino, $monto, $concepto,
            (array) $request->input('cortes', []), $request->ip(), $idBovedaDestino, $uuid
        );
        return $result['success'] ? $this->ok($result['data'], $result['message']) : $this->error($result['message'], 422);
    }

    public function egreso(Request $request): JsonResponse
    {
        $claims     = $this->claims($request);
        $codUsuario = $claims['user']['cod_usuario'];
        $idAgencia  = $claims['agencia']['id_agencia'];

        $idCaja       = (int) $request->input('id_caja');
        $monto        = (float) $request->input('monto');
        $concepto     = trim($request->input('concepto', ''));
        $origen       = trim($request->input('origen', 'caja'));
        $beneficiario = trim($request->input('beneficiario', ''));
        $categoria    = trim($request->input('categoria', 'otros'));

        if (!$idCaja) return $this->error('id_caja es requerido', 400);
        if ($monto <= 0) return $this->error('monto debe ser mayor a 0', 400);
        if (!$concepto) return $this->error('concepto es requerido', 400);
        if (!in_array($origen, ['caja', 'banca'])) return $this->error('origen debe ser caja o banca', 400);
        $uuid = $this->requireUuid($request);
        if ($uuid instanceof JsonResponse) return $uuid;

        $result = $this->service->egreso($codUsuario, $idAgencia, $idCaja, $monto, $concepto, $request->ip(), $origen, $beneficiario, $categoria, $uuid);
        return $result['success'] ? $this->ok($result['data'], $result['message']) : $this->error($result['message'], 422);
    }

    /** Extensiones por MIME real permitido en comprobantes. */
    private const COMPROBANTE_MIME = [
        'application/pdf' => 'pdf',
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
    ];

    /**
     * Valida el archivo por su MIME REAL (finfo), le asigna un nombre aleatorio no
     * predecible y lo guarda fuera de `public` (storage/app). Devuelve
     * ['path','abs'] o ['error'] si el tipo real no está permitido.
     */
    private function guardarArchivoComprobante($file, string $subdir): array
    {
        if (!$file || !$file->isValid()) {
            return ['error' => 'Archivo de comprobante es requerido'];
        }
        if ($file->getSize() > 5 * 1024 * 1024) {
            return ['error' => 'El archivo no debe superar 5MB'];
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime  = (string) $finfo->file($file->getRealPath());
        if (!isset(self::COMPROBANTE_MIME[$mime])) {
            return ['error' => 'Formato no permitido. Use PDF, JPG o PNG.'];
        }
        $ext = self::COMPROBANTE_MIME[$mime];

        $directory = storage_path('app/comprobantes/' . $subdir);
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            return ['error' => 'No se pudo preparar el almacenamiento del comprobante'];
        }

        $storedName = bin2hex(random_bytes(16)) . '.' . $ext; // aleatorio, no predecible
        $file->move($directory, $storedName);

        return [
            'path' => 'comprobantes/' . $subdir . '/' . $storedName,
            'abs'  => $directory . DIRECTORY_SEPARATOR . $storedName,
        ];
    }

    public function subirComprobanteEgreso(Request $request): JsonResponse
    {
        $claims     = $this->claims($request);
        $codUsuario = (int) $claims['user']['cod_usuario'];
        $idAgencia  = (int) $claims['agencia']['id_agencia'];
        $idEgreso   = (int) $request->input('id_egreso');

        if (!$idEgreso) return $this->error('id_egreso es requerido', 400);

        $rol = (int) ($claims['rol']['id_rol'] ?? 0);
        $esCajero = in_array($rol, [1, 4, 6], true);

        // 1) Ownership ANTES de tocar el disco.
        $perm = $this->service->validarEgresoParaComprobante($idEgreso, $codUsuario, $idAgencia, $esCajero);
        if (!$perm['success']) return $this->error($perm['message'], 403);

        // 2) Validar MIME real + guardar con nombre aleatorio fuera de public.
        $stored = $this->guardarArchivoComprobante($request->file('comprobante'), 'egresos');
        if (isset($stored['error'])) return $this->error($stored['error'], 400);

        // 3) Persistir. El nombre original solo se guarda como metadato (se escapa al mostrarse).
        $fileName = (string) $request->file('comprobante')->getClientOriginalName();
        $result = $this->service->subirComprobanteEgreso($idEgreso, $stored['path'], $fileName, $codUsuario, $esCajero ? 'cajero' : 'contador');
        if (!$result['success']) {
            if (is_file($stored['abs'])) unlink($stored['abs']);
            return $this->error($result['message'], 422);
        }
        return $this->ok(['path' => $stored['path']], $result['message']);
    }

    public function subirComprobanteIngreso(Request $request): JsonResponse
    {
        $claims = $this->claims($request);
        $codUsuario = (int) $claims['user']['cod_usuario'];
        $idAgencia = (int) $claims['agencia']['id_agencia'];
        $uuid = trim((string) $request->input('uuid'));
        if (!$uuid) return $this->error('uuid es requerido', 400);

        // 1) Ownership ANTES de tocar el disco.
        if (!$this->service->operacionPertenece($uuid, 'ingreso', $codUsuario, $idAgencia)) {
            return $this->error('El ingreso no existe o no le pertenece', 403);
        }

        // 2) Validar MIME real + guardar con nombre aleatorio fuera de public.
        $stored = $this->guardarArchivoComprobante($request->file('comprobante'), 'ingresos');
        if (isset($stored['error'])) return $this->error($stored['error'], 400);

        $fileName = (string) $request->file('comprobante')->getClientOriginalName();
        $result = $this->service->subirComprobanteIngreso($uuid, $stored['path'], $fileName, $codUsuario, $idAgencia);
        if (!$result['success']) {
            if (is_file($stored['abs'])) unlink($stored['abs']);
            return $this->error($result['message'], 422);
        }
        return $this->ok(['path' => $stored['path']], $result['message']);
    }

    public function subirComprobanteTransaccionBancaria(Request $request): JsonResponse
    {
        $claims = $this->claims($request);
        $codUsuario = (int) $claims['user']['cod_usuario'];
        $idAgencia = (int) $claims['agencia']['id_agencia'];
        $uuid = trim((string) $request->input('uuid'));
        if (!$uuid) return $this->error('uuid es requerido', 400);

        // 1) Ownership ANTES de tocar el disco.
        if (!$this->service->operacionPertenece($uuid, 'transaccion_bancaria', $codUsuario, $idAgencia)) {
            return $this->error('La transacción no existe o no le pertenece', 403);
        }

        // 2) Validar MIME real + guardar con nombre aleatorio fuera de public.
        $stored = $this->guardarArchivoComprobante($request->file('comprobante'), 'transacciones-bancarias');
        if (isset($stored['error'])) return $this->error($stored['error'], 400);

        $fileName = (string) $request->file('comprobante')->getClientOriginalName();
        $result = $this->service->subirComprobanteTransaccionBancaria($uuid, $stored['path'], $fileName, $codUsuario, $idAgencia);
        if (!$result['success']) {
            if (is_file($stored['abs'])) unlink($stored['abs']);
            return $this->error($result['message'], 422);
        }
        return $this->ok(['path' => $stored['path']], $result['message']);
    }

    /** Descarga autorizada del comprobante de un egreso (stream desde storage, no público). */
    public function descargarComprobanteEgreso(Request $request, int $id)
    {
        $claims    = $this->claims($request);
        $idAgencia = (int) $claims['agencia']['id_agencia'];
        $tipo      = $request->query('tipo') === 'aprobacion' ? 'aprobacion' : 'cajero';

        $comp = $this->service->comprobanteEgresoArchivo($id, $idAgencia, $tipo);
        if (!$comp) return $this->error('Comprobante no disponible', 404);

        $abs = storage_path('app/' . $comp['path']);
        if (!is_file($abs)) return $this->error('Archivo no encontrado', 404);

        // El nombre original se escapa para la cabecera (evita inyección en Content-Disposition).
        $nombre = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($comp['nombre'] ?: basename($abs)));
        return response()->file($abs, ['Content-Disposition' => 'inline; filename="' . $nombre . '"']);
    }

    public function egresosPendientes(Request $request): JsonResponse
    {
        $claims    = $this->claims($request);
        $idAgencia = $claims['agencia']['id_agencia'];
        $desde     = $this->optionalFecha($request, 'desde');
        $hasta     = $this->optionalFecha($request, 'hasta');

        return $this->ok($this->service->egresosPendientes($idAgencia, $desde, $hasta));
    }

    public function movimientosCaja(Request $request): JsonResponse
    {
        $claims = $this->claims($request);
        $idCaja = (int) $request->query('id_caja');
        if (!$idCaja) return $this->error('id_caja es requerido', 400);
        $desde = $this->optionalFecha($request, 'desde') ?: date('Y-m-01');
        $hasta = $this->optionalFecha($request, 'hasta') ?: date('Y-m-d');
        if ($desde > $hasta) return $this->error('La fecha desde no puede ser posterior a hasta', 422);

        $result = $this->service->movimientosCaja(
            $idCaja,
            (int) $claims['user']['cod_usuario'],
            (int) $claims['agencia']['id_agencia'],
            $desde,
            $hasta
        );
        return $result['success'] ? $this->ok($result['data']) : $this->error($result['message'], 403);
    }

    public function aprobarEgreso(Request $request): JsonResponse
    {
        $claims     = $this->claims($request);
        $codUsuario = $claims['user']['cod_usuario'];
        $idAgencia  = $claims['agencia']['id_agencia'];
        $idEgreso   = (int) $request->input('id_egreso');
        $obs        = trim($request->input('observaciones', ''));

        if (!$idEgreso) return $this->error('id_egreso es requerido', 400);

        $result = $this->service->aprobarEgreso($idEgreso, $codUsuario, $idAgencia, $obs, $request->ip());
        return $result['success'] ? $this->ok($result['data'], $result['message']) : $this->error($result['message'], 422);
    }

    public function rechazarEgreso(Request $request): JsonResponse
    {
        $claims     = $this->claims($request);
        $codUsuario = $claims['user']['cod_usuario'];
        $idAgencia  = $claims['agencia']['id_agencia'];
        $idEgreso   = (int) $request->input('id_egreso');
        $obs        = trim($request->input('observaciones', ''));

        if (!$idEgreso) return $this->error('id_egreso es requerido', 400);
        if (!$obs) return $this->error('Debe indicar el motivo del rechazo', 400);

        $result = $this->service->rechazarEgreso($idEgreso, $codUsuario, $idAgencia, $obs, $request->ip());
        return $result['success'] ? $this->ok($result['data'], $result['message']) : $this->error($result['message'], 422);
    }

    public function ingreso(Request $request): JsonResponse
    {
        $claims     = $this->claims($request);
        $codUsuario = $claims['user']['cod_usuario'];
        $idAgencia  = $claims['agencia']['id_agencia'];

        $idCaja   = (int) $request->input('id_caja');
        $monto    = (float) $request->input('monto');
        $concepto = trim($request->input('concepto', ''));
        $origen   = trim((string) $request->input('origen_ingreso', 'efectivo'));
        $entregadoPor = trim((string) $request->input('entregado_por', ''));
        $categoria = trim((string) $request->input('categoria', 'otros'));

        if (!$idCaja) return $this->error('id_caja es requerido', 400);
        if ($monto <= 0) return $this->error('monto debe ser mayor a 0', 400);
        if (!$concepto) return $this->error('concepto es requerido', 400);
        if (!in_array($origen, ['efectivo', 'transferencia', 'deposito', 'devolucion', 'otros'], true)) {
            return $this->error('origen_ingreso no es válido', 400);
        }
        if (!in_array($categoria, ['ventas', 'servicios', 'transferencias', 'devoluciones', 'otros'], true)) {
            return $this->error('categoria no es válida', 400);
        }
        if (mb_strlen($entregadoPor) > 200) return $this->error('entregado_por no debe superar 200 caracteres', 400);
        $uuid = $this->requireUuid($request);
        if ($uuid instanceof JsonResponse) return $uuid;

        $result = $this->service->ingreso($codUsuario, $idAgencia, $idCaja, $monto, $concepto, $request->ip(), $origen, $entregadoPor, $categoria, $uuid);
        return $result['success'] ? $this->ok($result['data'], $result['message']) : $this->error($result['message'], 422);
    }

    public function transaccionBancaria(Request $request): JsonResponse
    {
        $claims     = $this->claims($request);
        $codUsuario = $claims['user']['cod_usuario'];
        $idAgencia  = $claims['agencia']['id_agencia'];

        $idCaja     = (int) $request->input('id_caja');
        $tipo       = trim($request->input('tipo', ''));
        $monto      = (float) $request->input('monto');
        $referencia = trim($request->input('referencia', ''));
        $concepto   = trim($request->input('concepto', ''));

        if (!$idCaja) return $this->error('id_caja es requerido', 400);
        if (!$tipo) return $this->error('tipo es requerido', 400);
        if ($monto <= 0) return $this->error('monto debe ser mayor a 0', 400);
        if (mb_strlen($concepto) < 3) return $this->error('concepto debe tener al menos 3 caracteres', 400);

        $result = $this->service->transaccionBancaria($codUsuario, $idAgencia, $idCaja, $tipo, $monto, $referencia, $concepto, $request->ip());
        return $result['success'] ? $this->ok($result['data'], $result['message']) : $this->error($result['message'], 422);
    }

    public function buscarAsientoAutorizado(Request $request): JsonResponse
    {
        $tipo   = strtoupper(trim($request->query('tipo', '')));
        $numero = (int) $request->query('numero');

        if (!in_array($tipo, ['E', 'I'])) return $this->error('tipo debe ser E o I', 400);
        if ($numero <= 0) return $this->error('numero es requerido', 400);

        $result = $this->service->buscarAsientoAutorizado($tipo, $numero);
        return $result['success'] ? $this->ok($result['data']) : $this->error($result['message'], 422);
    }

    public function completarEgresoAutorizado(Request $request): JsonResponse
    {
        $claims     = $this->claims($request);
        $codUsuario = $claims['user']['cod_usuario'];
        $idAgencia  = $claims['agencia']['id_agencia'];

        $idCaja   = (int) $request->input('id_caja');
        $numero   = (int) $request->input('numero');
        $glosa    = trim($request->input('glosa', ''));
        $monto    = (float) $request->input('monto');
        $idMoneda = (int) $request->input('id_moneda');

        if (!$idCaja) return $this->error('id_caja es requerido', 400);
        if (!$numero) return $this->error('numero es requerido', 400);
        if ($monto <= 0) return $this->error('monto debe ser mayor a 0', 400);
        if (!$idMoneda) return $this->error('id_moneda es requerido', 400);

        $result = $this->service->completarEgresoAutorizado($codUsuario, $idAgencia, $idCaja, $numero, $glosa, $monto, $idMoneda, $request->ip());
        return $result['success'] ? $this->ok($result['data'], $result['message']) : $this->error($result['message'], 422);
    }

    public function completarIngresoAutorizado(Request $request): JsonResponse
    {
        $claims     = $this->claims($request);
        $codUsuario = $claims['user']['cod_usuario'];
        $idAgencia  = $claims['agencia']['id_agencia'];

        $idCaja   = (int) $request->input('id_caja');
        $numero   = (int) $request->input('numero');
        $glosa    = trim($request->input('glosa', ''));
        $monto    = (float) $request->input('monto');
        $idMoneda = (int) $request->input('id_moneda');

        if (!$idCaja) return $this->error('id_caja es requerido', 400);
        if (!$numero) return $this->error('numero es requerido', 400);
        if ($monto <= 0) return $this->error('monto debe ser mayor a 0', 400);
        if (!$idMoneda) return $this->error('id_moneda es requerido', 400);

        $result = $this->service->completarIngresoAutorizado($codUsuario, $idAgencia, $idCaja, $numero, $glosa, $monto, $idMoneda, $request->ip());
        return $result['success'] ? $this->ok($result['data'], $result['message']) : $this->error($result['message'], 422);
    }

    public function cajasDestino(Request $request): JsonResponse
    {
        $claims     = $this->claims($request);
        $codUsuario = $claims['user']['cod_usuario'];
        $idAgencia  = $claims['agencia']['id_agencia'];
        $idMoneda   = (int) $request->query('id_moneda');

        if (!$idMoneda) return $this->error('id_moneda es requerido', 400);

        return $this->ok($this->service->cajasDestinoTraspaso($codUsuario, $idAgencia, $idMoneda));
    }

    public function bovedasDisponibles(Request $request): JsonResponse
    {
        $claims    = $this->claims($request);
        $idAgencia = $claims['agencia']['id_agencia'];

        return $this->ok($this->service->bovedasDisponibles($idAgencia));
    }

    /** Bóvedas abiertas hoy (cualquier agencia) para elegir destino de transferencia. */
    public function bovedasAbiertas(Request $request): JsonResponse
    {
        $idMoneda  = (int) $request->query('id_moneda');
        $excluir   = (int) $request->query('excluir', 0);
        if (!$idMoneda) return $this->error('id_moneda es requerido', 400);

        return $this->ok($this->service->bovedasAbiertas($idMoneda, $excluir));
    }

    public function cuentasBancariasCobro(Request $request): JsonResponse
    {
        $claims    = $this->claims($request);
        $idAgencia = $claims['agencia']['id_agencia'];

        return $this->ok($this->service->cuentasBancariasCobro($idAgencia));
    }
}

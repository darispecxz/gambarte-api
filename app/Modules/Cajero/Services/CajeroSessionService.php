<?php

namespace App\Modules\Cajero\Services;

use App\Modules\Shared\Database\RawConnection as DB;

class CajeroSessionService
{
    private CajeroQueryService $query;
    private CajeroBalanceService $balance;
    private CajeroIncidenciaService $incidencias;

    public function __construct(CajeroQueryService $query, CajeroBalanceService $balance, CajeroIncidenciaService $incidencias)
    {
        $this->query = $query;
        $this->balance = $balance;
        $this->incidencias = $incidencias;
    }

    public function apertura(int $codUsuario, int $idAgencia, int $idCaja, array $montos, string $ip, ?string $uuid = null): array
    {
        if ($uuid && ($r = $this->replay($uuid))) return $r;
        $fecha = date('Y-m-d');

        $caja = DB::selectOne(
            "SELECT * FROM caja WHERE id_caja = :id AND cod_usuario = :u AND estado = 'A' AND id_tipo_unidad = 2",
            [':id' => $idCaja, ':u' => $codUsuario]
        );
        if (!$caja) {
            return ['success' => false, 'message' => 'Caja no encontrada o no pertenece al usuario'];
        }

        $yaAbierta = DB::selectOne(
            "SELECT 1 FROM saldo_caja WHERE id_caja = :id AND conciliacion = 'A' AND DATE(fec_crea_saldo) = :f LIMIT 1",
            [':id' => $idCaja, ':f' => $fecha]
        );
        if ($yaAbierta) {
            return ['success' => false, 'message' => 'La caja ya fue abierta hoy'];
        }

        $saldoApertura = $this->calcularTotalMontos($montos);

        if ($saldoApertura > (float) $caja['maximo']) {
            return ['success' => false, 'message' => "El monto de apertura ($saldoApertura) excede el máximo permitido ({$caja['maximo']})"];
        }
        if ($saldoApertura > 0 && $saldoApertura < (float) $caja['minimo']) {
            return ['success' => false, 'message' => "El monto de apertura ($saldoApertura) es menor al mínimo permitido ({$caja['minimo']})"];
        }

        $uuid = $uuid ?: $this->uuid();

        return DB::transaction(function () use ($idCaja, $caja, $saldoApertura, $montos, $fecha, $idAgencia, $codUsuario, $ip, $uuid) {
            // Bloqueamos la bóveda durante la lectura y el descuento para que
            // dos cajeros no puedan consumir el mismo saldo disponible.
            $boveda = DB::selectOne(
                "SELECT * FROM boveda WHERE id_agencia = :ag AND id_moneda = :mon FOR UPDATE",
                [':ag' => $caja['id_agencia'], ':mon' => $caja['id_moneda']]
            );

            if ($saldoApertura > 0 && !$boveda) {
                return [
                    'success' => false,
                    'message' => 'No existe una bóveda activa para la moneda de esta caja',
                ];
            }

            if ($boveda && $saldoApertura > 0) {
                $saldoBoveda = $this->balance->saldoBoveda((int) $boveda['id_boveda'], $fecha);
                $disponibleBoveda = max(0, $saldoBoveda - (float) $boveda['minimo']);
                if ($saldoApertura > $disponibleBoveda + 0.0001) {
                    return [
                        'success' => false,
                        'message' => sprintf(
                            'Fondos insuficientes en bóveda. Disponible: %.2f %s; solicitado: %.2f %s',
                            $disponibleBoveda,
                            $caja['moneda'] ?? '',
                            $saldoApertura,
                            $caja['moneda'] ?? ''
                        ),
                    ];
                }
            }

            DB::execute(
                "INSERT INTO saldo_caja (id_caja, saldo, fec_crea_saldo, conciliacion)
                 VALUES (:id, :saldo, NOW(), 'A')",
                [':id' => $idCaja, ':saldo' => $saldoApertura]
            );

            if ($boveda && $saldoApertura > 0) {
                DB::execute(
                    "INSERT INTO saldo_boveda (id_boveda, saldo, fec_crea_saldo, conciliacion)
                     VALUES (:id, :saldo, NOW(), :conc)",
                    [':id' => $boveda['id_boveda'], ':saldo' => -$saldoApertura, ':conc' => "SAC-{$idCaja}"]
                );
            }

            $this->insertarArqueo($montos, $idAgencia, $caja['num_caja'], 1);

            $this->insertarSesionCaja($idCaja, $codUsuario, $idAgencia, (int) $caja['id_moneda'], $fecha, $saldoApertura, $ip);

            $this->registrarLog($uuid, 'apertura_caja', $idCaja, null, $codUsuario, $idAgencia, (int) $caja['id_moneda'], $saldoApertura, $ip);

            return [
                'success' => true,
                'message' => 'Caja abierta correctamente',
                'data'    => [
                    'id_caja'        => $idCaja,
                    'saldo_apertura' => $saldoApertura,
                    'fecha'          => $fecha,
                    'uuid'           => $uuid,
                ],
            ];
        });
    }

    public function cierre(int $codUsuario, int $idAgencia, int $idCaja, array $montos, string $ip, string $justificacion = '', ?string $uuid = null): array
    {
        if ($uuid && ($r = $this->replay($uuid))) return $r;
        $fecha = date('Y-m-d');

        $caja = DB::selectOne(
            "SELECT * FROM caja WHERE id_caja = :id AND cod_usuario = :u AND estado = 'A' AND id_tipo_unidad = 2",
            [':id' => $idCaja, ':u' => $codUsuario]
        );
        if (!$caja) {
            return ['success' => false, 'message' => 'Caja no encontrada o no pertenece al usuario'];
        }

        $apertura = DB::selectOne(
            "SELECT 1 FROM saldo_caja WHERE id_caja = :id AND conciliacion = 'A' AND DATE(fec_crea_saldo) = :f LIMIT 1",
            [':id' => $idCaja, ':f' => $fecha]
        );
        if (!$apertura) {
            return ['success' => false, 'message' => 'La caja no fue abierta hoy'];
        }

        $yaCerrada = DB::selectOne(
            "SELECT 1 FROM saldo_caja WHERE id_caja = :id AND conciliacion = 'C' AND DATE(fec_crea_saldo) = :f LIMIT 1",
            [':id' => $idCaja, ':f' => $fecha]
        );
        if ($yaCerrada) {
            return ['success' => false, 'message' => 'La caja ya fue cerrada hoy'];
        }

        $saldoCierre = $this->calcularTotalMontos($montos);

        $saldoEsperado = $this->query->saldoActual($idCaja, $fecha);
        $diferencia = round($saldoCierre - $saldoEsperado, 4);
        try { $this->incidencias->registrar($idCaja, $idAgencia, $codUsuario, $diferencia, $justificacion); }
        catch (\RuntimeException $e) { return ['success'=>false,'message'=>$e->getMessage()]; }

        $boveda = DB::selectOne(
            "SELECT * FROM boveda WHERE id_agencia = :ag AND id_moneda = :mon",
            [':ag' => $caja['id_agencia'], ':mon' => $caja['id_moneda']]
        );

        $uuid = $uuid ?: $this->uuid();

        return DB::transaction(function () use ($idCaja, $caja, $boveda, $saldoCierre, $saldoEsperado, $diferencia, $montos, $fecha, $idAgencia, $codUsuario, $ip, $uuid) {
            DB::execute(
                "INSERT INTO saldo_caja (id_caja, saldo, fec_crea_saldo, conciliacion)
                 VALUES (:id, :saldo, NOW(), 'C')",
                [':id' => $idCaja, ':saldo' => $saldoCierre]
            );

            if ($boveda && $saldoCierre > 0) {
                DB::execute(
                    "INSERT INTO saldo_boveda (id_boveda, saldo, fec_crea_saldo, conciliacion)
                     VALUES (:id, :saldo, NOW(), :conc)",
                    [':id' => $boveda['id_boveda'], ':saldo' => $saldoCierre, ':conc' => "ECC-{$idCaja}"]
                );
            }

            $this->insertarArqueo($montos, $idAgencia, $caja['num_caja'], 2);

            $this->cerrarSesionCaja($idCaja, $fecha, $saldoCierre, $saldoEsperado, $diferencia, $ip);

            $this->registrarLog($uuid, 'cierre_caja', $idCaja, null, $codUsuario, $idAgencia, (int) $caja['id_moneda'], $saldoCierre, $ip);

            return [
                'success' => true,
                'message' => 'Caja cerrada correctamente',
                'data'    => [
                    'id_caja'        => $idCaja,
                    'saldo_cierre'   => $saldoCierre,
                    'saldo_esperado' => $saldoEsperado,
                    'diferencia'     => $diferencia,
                    'fecha'          => $fecha,
                    'uuid'           => $uuid,
                ],
            ];
        });
    }

    public function cierreConApertura(int $codUsuario, int $idAgencia, int $idCaja, array $montos, string $ip, ?string $uuid = null): array
    {
        if ($uuid && ($r = $this->replay($uuid))) return $r;
        $fecha = date('Y-m-d');

        $caja = DB::selectOne(
            "SELECT * FROM caja WHERE id_caja = :id AND cod_usuario = :u AND estado = 'A' AND id_tipo_unidad = 2",
            [':id' => $idCaja, ':u' => $codUsuario]
        );
        if (!$caja) {
            return ['success' => false, 'message' => 'Caja no encontrada o no pertenece al usuario'];
        }

        $yaAbierta = DB::selectOne(
            "SELECT 1 FROM saldo_caja WHERE id_caja = :id AND conciliacion = 'A' AND DATE(fec_crea_saldo) = :f LIMIT 1",
            [':id' => $idCaja, ':f' => $fecha]
        );
        if ($yaAbierta) {
            return ['success' => false, 'message' => 'La caja ya fue abierta hoy — use cierre normal'];
        }

        $saldoCierre = $this->calcularTotalMontos($montos);

        $boveda = DB::selectOne(
            "SELECT * FROM boveda WHERE id_agencia = :ag AND id_moneda = :mon",
            [':ag' => $caja['id_agencia'], ':mon' => $caja['id_moneda']]
        );

        $uuid = $uuid ?: $this->uuid();

        return DB::transaction(function () use ($idCaja, $caja, $boveda, $saldoCierre, $montos, $fecha, $idAgencia, $codUsuario, $ip, $uuid) {
            DB::execute(
                "INSERT INTO saldo_caja (id_caja, saldo, fec_crea_saldo, conciliacion) VALUES (:id, 0, NOW(), 'A')",
                [':id' => $idCaja]
            );

            $this->insertarSesionCaja($idCaja, $codUsuario, $idAgencia, (int) $caja['id_moneda'], $fecha, 0, $ip);
            $this->registrarLog($uuid, 'apertura_caja', $idCaja, null, $codUsuario, $idAgencia, (int) $caja['id_moneda'], 0, $ip);

            DB::execute(
                "INSERT INTO saldo_caja (id_caja, saldo, fec_crea_saldo, conciliacion) VALUES (:id, :saldo, NOW(), 'C')",
                [':id' => $idCaja, ':saldo' => $saldoCierre]
            );

            if ($boveda && $saldoCierre > 0) {
                DB::execute(
                    "INSERT INTO saldo_boveda (id_boveda, saldo, fec_crea_saldo, conciliacion) VALUES (:id, :saldo, NOW(), :conc)",
                    [':id' => $boveda['id_boveda'], ':saldo' => $saldoCierre, ':conc' => "ECC-{$idCaja}"]
                );
            }

            if (!empty($montos)) {
                $this->insertarArqueo($montos, $idAgencia, $caja['num_caja'], 2);
            }

            // El saldo esperado es 0 porque la caja se abre con 0 y `saldoCierre`
            // es el arqueo contado. Por eso `diferencia == saldoCierre`.
            $this->cerrarSesionCaja($idCaja, $fecha, $saldoCierre, 0, $saldoCierre, $ip);

            $uuidCierre = $this->uuid();
            $this->registrarLog($uuidCierre, 'cierre_caja', $idCaja, null, $codUsuario, $idAgencia, (int) $caja['id_moneda'], $saldoCierre, $ip);

            return [
                'success' => true,
                'message' => 'Caja abierta y cerrada correctamente',
                'data'    => [
                    'id_caja'        => $idCaja,
                    'saldo_apertura' => 0,
                    'saldo_cierre'   => $saldoCierre,
                    'diferencia'     => $saldoCierre,
                    'fecha'          => $fecha,
                    'uuid'           => $uuid,
                ],
            ];
        });
    }

    /**
     * Apertura ATÓMICA de todas las monedas de una caja física.
     *
     * Abre todas las monedas (`$operaciones`) dentro de UNA SOLA transacción:
     * si una sola falla (fondos de bóveda, caja ya abierta, error de BD, etc.)
     * se lanza una excepción y se revierte TODO — no queda ninguna moneda
     * abierta a medias. Devuelve un mensaje claro indicando el motivo.
     *
     * @param array $operaciones [['id_caja'=>int, 'montos'=>array], ...]
     */
    public function aperturaLote(int $codUsuario, int $idAgencia, array $operaciones, string $ip, ?string $uuid = null): array
    {
        $operaciones = array_values(array_filter($operaciones, fn($o) => (int) ($o['id_caja'] ?? 0) > 0));
        if (empty($operaciones)) {
            return ['success' => false, 'message' => 'No se recibió ninguna caja para abrir'];
        }

        // TODAS las monedas de la caja física se abren con 'A'. El formulario solo
        // envía las monedas disponibles en bóveda (con arqueo); aquí agregamos el
        // resto de monedas de la(s) misma(s) caja(s) física(s) para abrirlas en 0.
        // Así cada moneda queda con apertura y se evita el desbalance "se abren
        // menos monedas de las que se cierran".
        $fecha = date('Y-m-d');
        $operaciones = $this->completarMonedasFaltantes(
            $codUsuario, $idAgencia, $operaciones, $fecha, 'apertura'
        );

        $uuidBase = $uuid ?: $this->uuid();

        try {
            $resultados = DB::transaction(function () use ($codUsuario, $idAgencia, $operaciones, $ip, $uuidBase) {
                $acc = [];
                foreach ($operaciones as $op) {
                    $idCaja = (int) $op['id_caja'];
                    $montos = is_array($op['montos'] ?? null) ? $op['montos'] : [];

                    // uuid determinístico por caja: un reintento (p.ej. tras 401)
                    // con el mismo lote reproduce el mismo uuid y aplica replay
                    // en vez de fallar con "ya abierta".
                    $r = $this->apertura($codUsuario, $idAgencia, $idCaja, $montos, $ip, $this->uuidLote($uuidBase, $idCaja));

                    if (!($r['success'] ?? false)) {
                        // Rompe la transacción completa → rollback de todo el lote.
                        throw new \RuntimeException($r['message'] ?? 'Error desconocido al abrir la caja');
                    }
                    $acc[] = $r['data'];
                }
                return $acc;
            });
        } catch (\RuntimeException $e) {
            return [
                'success' => false,
                'message' => 'No se abrió ninguna caja. La operación fue revertida: ' . $e->getMessage(),
            ];
        }

        return [
            'success' => true,
            'message' => 'Todas las monedas se abrieron correctamente',
            'data'    => ['uuid' => $uuidBase, 'cajas' => $resultados],
        ];
    }

    /**
     * Cierre ATÓMICO de todas las monedas de una caja física.
     *
     * Cada operación puede ser un cierre normal o un cierre-con-apertura
     * (moneda extra recibida durante la jornada: `es_extra => true`). Todo se
     * ejecuta en UNA transacción: si una falla, se revierte el lote completo.
     *
     * @param array $operaciones [['id_caja'=>int, 'montos'=>array, 'es_extra'=>bool], ...]
     */
    public function cierreLote(int $codUsuario, int $idAgencia, array $operaciones, string $ip, string $justificacion = '', ?string $uuid = null): array
    {
        $operaciones = array_values(array_filter($operaciones, fn($o) => (int) ($o['id_caja'] ?? 0) > 0));
        if (empty($operaciones)) {
            return ['success' => false, 'message' => 'No se recibió ninguna caja para cerrar'];
        }

        // Se cierran TODAS las monedas abiertas de la caja física. El formulario
        // solo envía las monedas con saldo != 0 (o BOB si todo está en 0); aquí
        // agregamos el resto de monedas abiertas hoy (con 'A' y sin 'C') para
        // cerrarlas en 0. Así nunca queda una moneda abierta sin cerrar.
        $fecha = date('Y-m-d');
        $operaciones = $this->completarMonedasFaltantes(
            $codUsuario, $idAgencia, $operaciones, $fecha, 'cierre'
        );

        $uuidBase = $uuid ?: $this->uuid();

        try {
            $resultados = DB::transaction(function () use ($codUsuario, $idAgencia, $operaciones, $ip, $justificacion, $uuidBase) {
                $acc = [];
                foreach ($operaciones as $op) {
                    $idCaja = (int) $op['id_caja'];
                    $montos = is_array($op['montos'] ?? null) ? $op['montos'] : [];
                    $esExtra = (bool) ($op['es_extra'] ?? false);
                    $cajaUuid = $this->uuidLote($uuidBase, $idCaja);

                    $r = $esExtra
                        ? $this->cierreConApertura($codUsuario, $idAgencia, $idCaja, $montos, $ip, $cajaUuid)
                        : $this->cierre($codUsuario, $idAgencia, $idCaja, $montos, $ip, $justificacion, $cajaUuid);

                    if (!($r['success'] ?? false)) {
                        throw new \RuntimeException($r['message'] ?? 'Error desconocido al cerrar la caja');
                    }
                    $acc[] = $r['data'];
                }
                return $acc;
            });
        } catch (\RuntimeException $e) {
            return [
                'success' => false,
                'message' => 'No se cerró ninguna caja. La operación fue revertida: ' . $e->getMessage(),
            ];
        }

        return [
            'success' => true,
            'message' => 'Todas las monedas se cerraron correctamente',
            'data'    => ['uuid' => $uuidBase, 'cajas' => $resultados],
        ];
    }

    /** uuid determinístico por caja derivado del uuid del lote (idempotencia en reintentos). */
    private function uuidLote(string $base, int $idCaja): string
    {
        $h = md5($base . ':' . $idCaja);
        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($h, 0, 8), substr($h, 8, 4), substr($h, 12, 4), substr($h, 16, 4), substr($h, 20, 12)
        );
    }

    /**
     * Agrega al lote las monedas de la(s) caja(s) física(s) que faltan, para que
     * TODAS queden con 'A' (apertura) o 'C' (cierre), aunque el formulario solo
     * haya enviado algunas.
     *
     * - modo 'apertura': agrega las monedas de la misma caja física que NO vienen
     *   en el lote y que NO tienen aún apertura hoy, con montos vacíos (abren en 0).
     * - modo 'cierre': agrega las monedas abiertas hoy (con 'A' y sin 'C') que NO
     *   vienen en el lote, con montos vacíos (cierran en 0) y es_extra=false.
     *
     * La caja física se identifica por `num_caja` + agencia + usuario; se incluyen
     * todas sus monedas (filas de `caja`). Es idempotente: no reabre/recierra las
     * que ya tienen su arqueo.
     *
     * @param array  $operaciones lote original
     * @param string $modo        'apertura' | 'cierre'
     * @return array lote expandido
     */
    private function completarMonedasFaltantes(int $codUsuario, int $idAgencia, array $operaciones, string $fecha, string $modo): array
    {
        $providedIds = array_values(array_unique(array_map(fn($o) => (int) $o['id_caja'], $operaciones)));
        if (!$providedIds) {
            return $operaciones;
        }

        $todas = $this->monedasDeCajasFisicas($codUsuario, $idAgencia, $providedIds);
        if (!$todas) {
            return $operaciones;
        }

        $conApertura = $this->cajasConArqueoHoy($todas, $fecha, 'A');
        $conCierre   = $this->cajasConArqueoHoy($todas, $fecha, 'C');
        $providedSet = array_flip($providedIds);

        foreach ($todas as $idc) {
            if (isset($providedSet[$idc])) {
                continue; // ya viene en el lote (con su arqueo)
            }
            if ($modo === 'apertura') {
                if (in_array($idc, $conApertura, true)) {
                    continue; // ya abierta hoy
                }
                $operaciones[] = ['id_caja' => $idc, 'montos' => []];
            } else { // cierre
                if (!in_array($idc, $conApertura, true)) {
                    continue; // sin apertura hoy → nada que cerrar
                }
                if (in_array($idc, $conCierre, true)) {
                    continue; // ya cerrada hoy
                }
                $operaciones[] = ['id_caja' => $idc, 'montos' => [], 'es_extra' => false];
            }
        }

        return $operaciones;
    }

    /**
     * IDs de todas las monedas (filas de `caja`) de las cajas físicas (num_caja)
     * a las que pertenecen las id_caja dadas, para el usuario/agencia.
     *
     * @param int[] $idCajas
     * @return int[]
     */
    private function monedasDeCajasFisicas(int $codUsuario, int $idAgencia, array $idCajas): array
    {
        [$in, $params] = $this->inPlaceholders($idCajas);
        $params[':u']  = $codUsuario;
        $params[':ag'] = $idAgencia;

        $rows = DB::select(
            "SELECT id_caja
               FROM caja
              WHERE num_caja IN (
                        SELECT num_caja FROM caja
                         WHERE id_caja IN ({$in})
                           AND cod_usuario = :u AND id_agencia = :ag AND id_tipo_unidad = 2
                    )
                AND cod_usuario = :u AND id_agencia = :ag
                AND estado = 'A' AND id_tipo_unidad = 2",
            $params
        );

        return array_map(static fn($r) => (int) $r['id_caja'], $rows);
    }

    /**
     * De una lista de cajas, cuáles tienen hoy un arqueo del tipo indicado
     * ('A' apertura o 'C' cierre) en `saldo_caja`.
     *
     * @param int[] $ids
     * @return int[]
     */
    private function cajasConArqueoHoy(array $ids, string $fecha, string $tipo): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) {
            return [];
        }
        [$in, $params] = $this->inPlaceholders($ids);
        $params[':f']    = $fecha;
        $params[':tipo'] = $tipo;

        $rows = DB::select(
            "SELECT DISTINCT id_caja FROM saldo_caja
              WHERE id_caja IN ({$in})
                AND conciliacion = :tipo
                AND DATE(fec_crea_saldo) = :f",
            $params
        );

        return array_map(static fn($r) => (int) $r['id_caja'], $rows);
    }

    /**
     * Placeholders `:id0, :id1, ...` para un IN y su mapa de parámetros.
     *
     * @param int[] $ids
     * @return array{0:string,1:array<string,int>}
     */
    private function inPlaceholders(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $ph = [];
        $params = [];
        foreach ($ids as $i => $v) {
            $k = ":id{$i}";
            $ph[] = $k;
            $params[$k] = $v;
        }
        return [implode(', ', $ph), $params];
    }

    private function calcularTotalMontos(array $montos): float
    {
        $total = 0.0;
        foreach ($montos as $item) {
            $cantidad = (int) ($item['cantidad'] ?? 0);
            $valor = (float) ($item['valor'] ?? 0);
            $multiplicador = (int) ($item['multiplicador'] ?? 1);
            $total += $valor * $multiplicador * $cantidad;
        }
        return round($total, 4);
    }

    private function insertarArqueo(array $montos, int $idAgencia, $numCaja, int $tipoArqueo): void
    {
        foreach ($montos as $item) {
            $cantidad = (int) ($item['cantidad'] ?? 0);
            if ($cantidad <= 0) continue;

            DB::execute(
                "INSERT INTO arqueo_caja (id_corte, id_agrupacion, id_tipo_corte, id_agencia, num_caja, fecha, cantidad, id_tipo_arqueo, fec_crea_arqueo_caja)
                 VALUES (:corte, :agrup, :tipo_corte, :ag, :nc, NOW(), :cant, :tipo, NOW())",
                [
                    ':corte'      => $item['id_corte'],
                    ':agrup'      => $item['id_agrupacion'],
                    ':tipo_corte' => $item['id_tipo_corte'],
                    ':ag'         => $idAgencia,
                    ':nc'         => $numCaja,
                    ':cant'       => $cantidad,
                    ':tipo'       => $tipoArqueo,
                ]
            );
        }
    }

    private function insertarSesionCaja(int $idCaja, int $codUsuario, int $idAgencia, int $idMoneda, string $fecha, float $saldoApertura, string $ip): void
    {
        DB::execute(
            "INSERT INTO pos_sesion_caja (id_caja, cod_usuario, id_agencia, id_moneda, fecha, estado, saldo_apertura, hora_apertura, ip_apertura)
             VALUES (:caja, :usr, :ag, :mon, :f, 'abierta', :saldo, NOW(), :ip)",
            [':caja' => $idCaja, ':usr' => $codUsuario, ':ag' => $idAgencia, ':mon' => $idMoneda, ':f' => $fecha, ':saldo' => $saldoApertura, ':ip' => $ip]
        );
    }

    private function cerrarSesionCaja(int $idCaja, string $fecha, float $saldoCierre, float $saldoEsperado, float $diferencia, string $ip): void
    {
        DB::execute(
            "UPDATE pos_sesion_caja
             SET estado = 'cerrada', saldo_cierre = :cierre, saldo_esperado = :esperado, diferencia = :dif, hora_cierre = NOW(), ip_cierre = :ip
             WHERE id_caja = :caja AND fecha = :f AND estado = 'abierta'",
            [':cierre' => $saldoCierre, ':esperado' => $saldoEsperado, ':dif' => $diferencia, ':ip' => $ip, ':caja' => $idCaja, ':f' => $fecha]
        );
    }

    private function registrarLog(string $uuid, string $tipo, ?int $idCaja, ?int $idBoveda, int $codUsuario, int $idAgencia, ?int $idMoneda, ?float $monto, string $ip): void
    {
        DB::execute(
            "INSERT INTO pos_operacion_log (uuid, tipo_operacion, id_caja, id_boveda, cod_usuario, id_agencia, id_moneda, monto_total, ip_origen)
             VALUES (:uuid, :tipo, :caja, :bov, :usr, :ag, :mon, :monto, :ip)",
            [':uuid' => $uuid, ':tipo' => $tipo, ':caja' => $idCaja, ':bov' => $idBoveda, ':usr' => $codUsuario, ':ag' => $idAgencia, ':mon' => $idMoneda, ':monto' => $monto, ':ip' => $ip]
        );
    }

    /** Replay idempotente de apertura/cierre: si el uuid ya existe, no se re-ejecuta. */
    private function replay(string $uuid): ?array
    {
        if ($uuid === '') return null;
        $row = DB::selectOne(
            "SELECT uuid, tipo_operacion, monto_total, estado, created_at
             FROM pos_operacion_log WHERE uuid = :u LIMIT 1",
            [':u' => $uuid]
        );
        if (!$row) return null;
        return [
            'success' => true,
            'message' => 'Operación ya procesada (reintento).',
            'data'    => [
                'uuid'   => $row['uuid'],
                'tipo'   => $row['tipo_operacion'],
                'monto'  => (float) $row['monto_total'],
                'estado' => $row['estado'],
                'fecha'  => $row['created_at'],
                'replay' => true,
            ],
        ];
    }

    public static function esUuidValido(string $uuid): bool
    {
        return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $uuid);
    }

    private function uuid(): string
    {
        return sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xffff), mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000,
            mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
        );
    }
}

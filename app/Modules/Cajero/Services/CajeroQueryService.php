<?php

namespace App\Modules\Cajero\Services;

use App\Modules\Shared\Database\RawConnection as DB;

class CajeroQueryService
{
    private CajeroBalanceService $balance;

    public function __construct(CajeroBalanceService $balance)
    {
        $this->balance = $balance;
    }

    public function misCajas(int $codUsuario, int $idAgencia): array
    {
        $sql = "
            SELECT
                c.id_caja, c.num_caja, c.id_moneda, c.id_agencia,
                c.maximo, c.minimo, c.estado,
                m.abreviatura AS moneda, m.descripcion AS moneda_desc,
                a.descripcion AS agencia, a.abreviatura AS agencia_abr
            FROM caja c
            JOIN moneda m ON m.id_moneda = c.id_moneda
            JOIN agencia a ON a.id_agencia = c.id_agencia
            WHERE c.cod_usuario = :cod_usuario
              AND c.id_agencia = :id_agencia
              AND c.estado = 'A'
              AND c.id_tipo_unidad = 2
            ORDER BY c.id_moneda
        ";

        $cajas = DB::select($sql, [':cod_usuario' => $codUsuario, ':id_agencia' => $idAgencia]);
        $hoy = date('Y-m-d');

        if (!$cajas) {
            return $cajas;
        }

        $bovedaAbierta = $this->isBovedaAbierta($idAgencia);

        // Carga en lote (número constante de consultas, sin N+1):
        $ids      = array_map(static fn ($c) => (int) $c['id_caja'], $cajas);
        // El estado del día (sin_abrir/abierta/cerrada) se deriva de los arqueos
        // 'A'/'C' de `saldo_caja`, NO de `pos_sesion_caja`: esa tabla es un espejo
        // que puede desincronizarse (cajas que figuran sin apertura aunque tengan
        // 'A', provocando "compra y cierre sin apertura"). `saldo_caja` es la
        // fuente real que escribe la apertura ('A') y el cierre ('C').
        $arqueos  = $this->arqueosHoyLote($ids, $hoy);            // 'A'/'C' del día por caja
        $saldos   = $this->balance->saldoCajaLote($ids, $hoy);    // saldo disponible por caja

        // Bóveda por moneda. Se carga SIEMPRE (no solo cuando hay apertura hoy)
        // porque el saldo de bóveda se usa para ocultar al cajero las monedas
        // que la agencia no maneja (saldo 0). `boveda_disponible` sigue
        // calculándose solo con la bóveda abierta (es lo que habilita la apertura).
        $bovedaPorMoneda   = []; // id_moneda => ['id_boveda' => int, 'minimo' => float]
        $saldoBovedaPorId  = []; // id_boveda => float
        $monedas = array_values(array_unique(array_map(static fn ($c) => (int) $c['id_moneda'], $cajas)));
        if ($monedas) {
            $ph = [];
            $params = [':ag' => $idAgencia];
            foreach ($monedas as $i => $m) {
                $k = ":m{$i}";
                $ph[] = $k;
                $params[$k] = $m;
            }
            $bovedas = DB::select(
                "SELECT id_boveda, id_moneda, minimo
                   FROM boveda
                  WHERE id_agencia = :ag AND id_moneda IN (" . implode(', ', $ph) . ")",
                $params
            );
            foreach ($bovedas as $b) {
                $m = (int) $b['id_moneda'];
                // Primera bóveda por moneda (equivale al selectOne unitario).
                if (!isset($bovedaPorMoneda[$m])) {
                    $bovedaPorMoneda[$m] = ['id_boveda' => (int) $b['id_boveda'], 'minimo' => (float) $b['minimo']];
                }
            }
            $bovIds = array_map(static fn ($x) => $x['id_boveda'], array_values($bovedaPorMoneda));
            $saldoBovedaPorId = $this->balance->saldoBovedaLote($bovIds, $hoy);
        }

        foreach ($cajas as &$caja) {
            $idc = (int) $caja['id_caja'];

            $caja['saldo_actual'] = $saldos[$idc] ?? 0.0;
            $caja['sesion_hoy']   = $this->sesionDesdeArqueo($arqueos[$idc] ?? null);

            $m = (int) $caja['id_moneda'];
            $bovedaSaldo      = null;
            $bovedaDisponible = null;
            if (isset($bovedaPorMoneda[$m])) {
                $bovedaSaldo = $saldoBovedaPorId[$bovedaPorMoneda[$m]['id_boveda']] ?? 0.0;
                if ($bovedaAbierta) {
                    $bovedaDisponible = max(0, $bovedaSaldo - $bovedaPorMoneda[$m]['minimo']);
                }
            }
            $caja['boveda_saldo']      = $bovedaSaldo;
            $caja['boveda_disponible'] = $bovedaDisponible;
            $caja['boveda_abierta']    = $bovedaAbierta;
        }
        unset($caja);

        // Solo monedas que la agencia realmente maneja: saldo de bóveda != 0.
        // Se conservan las que ya tienen sesión hoy (abierta/cerrada) para no
        // ocultarle al cajero una caja que todavía debe cerrar o reimprimir.
        $cajas = array_values(array_filter($cajas, static function ($c) {
            $tieneSaldo = $c['boveda_saldo'] !== null && abs((float) $c['boveda_saldo']) > 0.00001;
            $enUsoHoy   = in_array($c['sesion_hoy']['estado'] ?? null, ['abierta', 'cerrada'], true);
            return $tieneSaldo || $enUsoHoy;
        }));

        return $cajas;
    }

    /**
     * Arqueos de apertura ('A') y cierre ('C') del día para varias cajas en una
     * sola consulta. Devuelve [id_caja => ['A' => fila|ausente, 'C' => fila]],
     * donde cada fila trae `saldo` y `fec_crea_saldo`. Si hay más de una fila por
     * tipo (no debería), gana la más reciente, como el `LIMIT 1` unitario.
     *
     * @param int[] $ids
     */
    private function sesionesHoyLote(array $ids, string $fecha): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) {
            return [];
        }

        $ph = [];
        $params = [':fecha' => $fecha];
        foreach ($ids as $i => $v) {
            $k = ":id{$i}";
            $ph[] = $k;
            $params[$k] = $v;
        }

        $rows = DB::select(
            "SELECT id_caja, estado, saldo_apertura, hora_apertura, saldo_cierre, hora_cierre
               FROM pos_sesion_caja
              WHERE id_caja IN (" . implode(', ', $ph) . ")
                AND fecha = :fecha
              ORDER BY id ASC",
            $params
        );

        $out = [];
        foreach ($rows as $r) {
            // ASC + sobrescritura → gana la sesión más reciente por caja.
            $out[(int) $r['id_caja']] = $r;
        }
        return $out;
    }

    /**
     * Construye el estado de sesión del día a partir de la fila de
     * `pos_sesion_caja`. El cierre actualiza esa fila a estado 'cerrada'.
     */
    private function sesionDesdePos(?array $sesion): array
    {
        if (!$sesion) {
            return ['estado' => 'sin_abrir'];
        }

        if ($sesion['estado'] === 'cerrada') {
            return [
                'estado'         => 'cerrada',
                'saldo_apertura' => (float) $sesion['saldo_apertura'],
                'hora_apertura'  => $sesion['hora_apertura'],
                'saldo_cierre'   => (float) $sesion['saldo_cierre'],
                'hora_cierre'    => $sesion['hora_cierre'],
            ];
        }

        return [
            'estado'         => 'abierta',
            'saldo_apertura' => (float) $sesion['saldo_apertura'],
            'hora_apertura'  => $sesion['hora_apertura'],
        ];
    }

    /**
     * Arqueos de apertura ('A') y cierre ('C') del día por caja, leídos de
     * `saldo_caja` (fuente real), en una sola consulta.
     *
     * Devuelve [id_caja => ['A' => ['saldo'=>float,'fec'=>string], 'C' => [...]]].
     * Si hubiera más de una fila por tipo (no debería), gana la más reciente.
     *
     * @param int[] $ids
     */
    private function arqueosHoyLote(array $ids, string $fecha): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) {
            return [];
        }

        $ph = [];
        $params = [':fecha' => $fecha];
        foreach ($ids as $i => $v) {
            $k = ":id{$i}";
            $ph[] = $k;
            $params[$k] = $v;
        }

        $rows = DB::select(
            "SELECT id_caja, conciliacion, saldo, fec_crea_saldo
               FROM saldo_caja
              WHERE id_caja IN (" . implode(', ', $ph) . ")
                AND DATE(fec_crea_saldo) = :fecha
                AND conciliacion IN ('A', 'C')
              ORDER BY fec_crea_saldo ASC",
            $params
        );

        $out = [];
        foreach ($rows as $r) {
            // ASC + sobrescritura → gana el arqueo más reciente por tipo y caja.
            $out[(int) $r['id_caja']][$r['conciliacion']] = [
                'saldo' => (float) $r['saldo'],
                'fec'   => $r['fec_crea_saldo'],
            ];
        }
        return $out;
    }

    /**
     * Construye el estado del día a partir de los arqueos 'A'/'C' de `saldo_caja`.
     *   · con 'C' → cerrada     · con 'A' sin 'C' → abierta     · sin 'A' → sin_abrir
     */
    private function sesionDesdeArqueo(?array $arq): array
    {
        if (!$arq || !isset($arq['A'])) {
            return ['estado' => 'sin_abrir'];
        }

        if (isset($arq['C'])) {
            return [
                'estado'         => 'cerrada',
                'saldo_apertura' => $arq['A']['saldo'],
                'hora_apertura'  => $arq['A']['fec'],
                'saldo_cierre'   => $arq['C']['saldo'],
                'hora_cierre'    => $arq['C']['fec'],
            ];
        }

        return [
            'estado'         => 'abierta',
            'saldo_apertura' => $arq['A']['saldo'],
            'hora_apertura'  => $arq['A']['fec'],
        ];
    }

    public function denominaciones(?int $idMoneda): array
    {
        $where = '';
        $params = [];
        if ($idMoneda) {
            $where = 'AND co.id_moneda = :id_moneda';
            $params[':id_moneda'] = $idMoneda;
        }

        $sql = "
            SELECT
                co.id_corte, co.valor, co.id_moneda,
                m.abreviatura AS moneda,
                atc.id_tipo_corte, tc.descripcion AS tipo_corte,
                atc.id_agrupacion, atc.cantidad AS multiplicador,
                ag.descripcion AS agrupacion
            FROM corte co
            JOIN moneda m ON m.id_moneda = co.id_moneda
            JOIN agrupacion_tipo_corte atc ON atc.id_tipo_corte = co.id_tipo_corte
            JOIN tipo_corte tc ON tc.id_tipo_corte = atc.id_tipo_corte
            JOIN agrupacion ag ON ag.id_agrupacion = atc.id_agrupacion
            WHERE 1=1 $where
            ORDER BY co.id_moneda, co.valor DESC, atc.id_agrupacion
        ";

        return DB::select($sql, $params);
    }

    public function disponibilidad(int $codUsuario, int $idCaja, string $fecha): array
    {
        $caja = DB::selectOne(
            "SELECT c.*, m.abreviatura AS moneda
             FROM caja c
             JOIN moneda m ON m.id_moneda = c.id_moneda
             WHERE c.id_caja = :id_caja AND c.cod_usuario = :cod_usuario",
            [':id_caja' => $idCaja, ':cod_usuario' => $codUsuario]
        );

        if (!$caja) {
            return ['error' => 'Caja no encontrada o no pertenece al usuario'];
        }

        $saldoActual   = $this->saldoActual($idCaja, $fecha);
        $sesion        = $this->sesionHoy($idCaja, $fecha);
        $movimientos   = $this->contarMovimientos($idCaja, $fecha);

        $boveda = DB::selectOne(
            "SELECT b.id_boveda, b.num_boveda, b.maximo, b.minimo
             FROM boveda b
             WHERE b.id_agencia = :ag AND b.id_moneda = :mon",
            [':ag' => $caja['id_agencia'], ':mon' => $caja['id_moneda']]
        );

        $saldoBoveda = null;
        if ($boveda) {
            $saldoBoveda = $this->balance->saldoBoveda((int) $boveda['id_boveda'], $fecha);
        }

        return [
            'caja'           => $caja,
            'saldo_actual'   => $saldoActual,
            'sesion'         => $sesion,
            'movimientos'    => $movimientos,
            'boveda_saldo'   => $saldoBoveda,
            'boveda_minimo'  => $boveda ? (float) $boveda['minimo'] : null,
            'boveda_maximo'  => $boveda ? (float) $boveda['maximo'] : null,
        ];
    }

    /**
     * Saldo disponible de una caja para una fecha.
     *
     * OJO: no es `SUM(saldo)`. `saldo_caja` mezcla filas de control ('A' apertura,
     * 'C' cierre) cuyo `saldo` es absoluto, con filas de movimiento cuyo `saldo`
     * es un delta. Ver `CajeroBalanceService`.
     */
    public function saldoActual(int $idCaja, string $fecha): float
    {
        return $this->balance->saldoCaja($idCaja, $fecha);
    }

    private function sesionHoy(int $idCaja, string $fecha): ?array
    {
        $sesion = DB::selectOne(
            "SELECT estado, saldo_apertura, hora_apertura, saldo_cierre, hora_cierre
             FROM pos_sesion_caja
             WHERE id_caja = :id AND fecha = :fecha
             ORDER BY id DESC
             LIMIT 1",
            [':id' => $idCaja, ':fecha' => $fecha]
        );

        return $this->sesionDesdePos($sesion);
    }

    private function isBovedaAbierta(int $idAgencia): bool
    {
        $count = (int) DB::scalar(
            "SELECT COUNT(*) FROM saldo_boveda
             WHERE id_boveda IN (SELECT id_boveda FROM boveda WHERE id_agencia = :ag)
               AND DATE(fec_crea_saldo) = CURDATE() AND conciliacion = 'A'",
            [':ag' => $idAgencia]
        );
        return $count > 0;
    }

    /**
     * Saldo de la bóveda de una agencia/moneda a una fecha.
     *
     * Se calcula como apertura del día + movimientos del día (ver
     * `CajeroBalanceService`); no es `SUM(saldo)`.
     */
    private function bovedaDisponible(int $idAgencia, int $idMoneda, string $fecha): ?float
    {
        $boveda = DB::selectOne(
            "SELECT b.id_boveda, b.minimo FROM boveda b WHERE b.id_agencia = :ag AND b.id_moneda = :mon",
            [':ag' => $idAgencia, ':mon' => $idMoneda]
        );
        if (!$boveda) {
            return null;
        }

        $saldoBoveda = $this->balance->saldoBoveda((int) $boveda['id_boveda'], $fecha);
        return max(0, $saldoBoveda - (float) $boveda['minimo']);
    }

    private function contarMovimientos(int $idCaja, string $fecha): int
    {
        return (int) DB::scalar(
            "SELECT COUNT(*) FROM saldo_caja
             WHERE id_caja = :id AND DATE(fec_crea_saldo) = :fecha
               AND conciliacion NOT IN ('A', 'C')",
            [':id' => $idCaja, ':fecha' => $fecha]
        );
    }
}

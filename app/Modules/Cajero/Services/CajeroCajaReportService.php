<?php

namespace App\Modules\Cajero\Services;

use App\Modules\Shared\Database\RawConnection as DB;
use Dompdf\Dompdf;
use Dompdf\Options;

/** Reporte formal de arqueo, construido exclusivamente con datos persistidos. */
class CajeroCajaReportService
{
    public function pdf(int $idCaja, int $usuario, int $agencia, string $tipo): array
    {
        $tipoArqueo = $tipo === 'cierre' ? 2 : 1;
        $sesion = DB::selectOne("SELECT s.*, c.num_caja, m.abreviatura moneda, a.descripcion agencia, u.login_usu usuario_login,
                TRIM(CONCAT(COALESCE(t.nom_trab, ''), ' ', COALESCE(t.ape_pat_trab, ''), ' ', COALESCE(t.ape_mat_trab, ''))) cajero_nombre
            FROM pos_sesion_caja s JOIN caja c ON c.id_caja=s.id_caja JOIN moneda m ON m.id_moneda=s.id_moneda
            JOIN agencia a ON a.id_agencia=s.id_agencia
            LEFT JOIN usuario u ON u.cod_usuario=s.cod_usuario LEFT JOIN trabajador t ON t.cod_trab=u.cod_trab
            WHERE s.id_caja=:c AND s.cod_usuario=:u AND s.id_agencia=:a AND s.fecha=CURDATE() LIMIT 1",
            [':c'=>$idCaja, ':u'=>$usuario, ':a'=>$agencia]);
        // Las cajas abiertas antes de incorporar pos_sesion_caja aún tienen el
        // arqueo de apertura en saldo_caja. El panel las reconoce como abiertas,
        // por lo que el reporte también debe poder respaldarlas.
        $sesionLegacy = false;
        if (!$sesion && $tipo === 'apertura') {
            $sesion = DB::selectOne("SELECT c.id_caja, c.num_caja, c.id_moneda, c.id_agencia,
                    :usuario AS cod_usuario, DATE(sc.fec_crea_saldo) AS fecha, 'abierta' AS estado,
                    sc.saldo AS saldo_apertura, NULL AS saldo_cierre, NULL AS saldo_esperado,
                    NULL AS diferencia, sc.fec_crea_saldo AS hora_apertura, NULL AS hora_cierre,
                    m.abreviatura moneda, a.descripcion agencia, u.login_usu usuario_login,
                    TRIM(CONCAT(COALESCE(t.nom_trab, ''), ' ', COALESCE(t.ape_pat_trab, ''), ' ', COALESCE(t.ape_mat_trab, ''))) cajero_nombre
                FROM saldo_caja sc
                JOIN caja c ON c.id_caja=sc.id_caja
                JOIN moneda m ON m.id_moneda=c.id_moneda
                JOIN agencia a ON a.id_agencia=c.id_agencia
                LEFT JOIN usuario u ON u.cod_usuario=:u
                LEFT JOIN trabajador t ON t.cod_trab=u.cod_trab
                WHERE sc.id_caja=:c AND c.id_agencia=:a
                  AND sc.conciliacion='A' AND DATE(sc.fec_crea_saldo)=CURDATE()
                ORDER BY sc.fec_crea_saldo DESC LIMIT 1",
                [':c'=>$idCaja, ':u'=>$usuario, ':usuario'=>$usuario, ':a'=>$agencia]);
            $sesionLegacy = (bool) $sesion;
        }
        if (!$sesion) throw new \RuntimeException('No existe una sesión de caja para la fecha actual.');
        if ($tipo === 'cierre' && $sesion['estado'] !== 'cerrada') throw new \RuntimeException('La caja aún no fue cerrada.');

        // Monedas que operó la caja (orden estable por abreviatura).
        $sesionesMoneda = $sesionLegacy
            ? DB::select("SELECT m.id_moneda, m.abreviatura moneda, m.descripcion moneda_desc,
                    sc.saldo AS saldo_apertura, NULL AS saldo_cierre, NULL AS saldo_esperado, NULL AS diferencia
                FROM saldo_caja sc
                JOIN caja c ON c.id_caja=sc.id_caja
                JOIN moneda m ON m.id_moneda=c.id_moneda
                WHERE c.num_caja=:n AND c.cod_usuario=:u AND c.id_agencia=:a
                  AND sc.conciliacion='A' AND DATE(sc.fec_crea_saldo)=CURDATE()
                ORDER BY m.abreviatura", [':n'=>$sesion['num_caja'], ':u'=>$usuario, ':a'=>$agencia])
            : DB::select("SELECT m.id_moneda, m.abreviatura moneda, m.descripcion moneda_desc,
                    s.saldo_apertura, s.saldo_cierre, s.saldo_esperado, s.diferencia
                FROM pos_sesion_caja s JOIN caja c ON c.id_caja=s.id_caja JOIN moneda m ON m.id_moneda=s.id_moneda
                WHERE c.num_caja=:n AND s.cod_usuario=:u AND s.id_agencia=:a AND s.fecha=CURDATE()
                ORDER BY m.abreviatura", [':n'=>$sesion['num_caja'], ':u'=>$usuario, ':a'=>$agencia]);

        // Monedas únicas en el orden en que se mostrarán.
        $monedasInfo = [];
        foreach ($sesionesMoneda as $sm) {
            $idm = (int) $sm['id_moneda'];
            if (!isset($monedasInfo[$idm])) {
                $monedasInfo[$idm] = ['id_moneda'=>$idm, 'moneda'=>$sm['moneda'], 'moneda_desc'=>$sm['moneda_desc']];
            }
        }

        // Marbetes contados: se consolidan por (moneda, corte) separando FAJO (agrupación
        // no-unidad) y UND (unidad), igual que la vista de arqueo del cajero.
        $rows = DB::select("SELECT m.id_moneda, co.id_corte, co.valor, ag.descripcion agrupacion, ar.cantidad,
            (co.valor * atc.cantidad * ar.cantidad) subtotal
            FROM arqueo_caja ar JOIN corte co ON co.id_corte=ar.id_corte
            JOIN moneda m ON m.id_moneda=co.id_moneda
            JOIN agrupacion_tipo_corte atc ON atc.id_tipo_corte=ar.id_tipo_corte AND atc.id_agrupacion=ar.id_agrupacion
            JOIN tipo_corte tc ON tc.id_tipo_corte=ar.id_tipo_corte JOIN agrupacion ag ON ag.id_agrupacion=ar.id_agrupacion
            WHERE ar.id_agencia=:a AND ar.num_caja=:n AND DATE(ar.fecha)=CURDATE() AND ar.id_tipo_arqueo=:t
            ORDER BY co.valor DESC", [':a'=>$agencia, ':n'=>$sesion['num_caja'], ':t'=>$tipoArqueo]);

        $conteo = [];          // [id_moneda][id_corte] => ['fajo','und','total']
        $totalesArqueo = [];   // [id_moneda] => total
        foreach ($rows as $r) {
            $idm = (int) $r['id_moneda'];
            $ic  = (int) $r['id_corte'];
            if (!isset($conteo[$idm][$ic])) $conteo[$idm][$ic] = ['fajo'=>0, 'und'=>0, 'total'=>0.0];
            if (strtoupper(trim((string) $r['agrupacion'])) === 'UNIDAD') {
                $conteo[$idm][$ic]['und'] += (int) $r['cantidad'];
            } else {
                $conteo[$idm][$ic]['fajo'] += (int) $r['cantidad'];
            }
            $conteo[$idm][$ic]['total'] += (float) $r['subtotal'];
            $totalesArqueo[$idm] = ($totalesArqueo[$idm] ?? 0.0) + (float) $r['subtotal'];
        }

        // Catálogo completo de cortes por moneda, para listar también las
        // denominaciones con cantidad 0 (como el acta impresa).
        $cortesPorMoneda = [];
        $idMonedas = array_keys($monedasInfo);
        if ($idMonedas) {
            $ph = []; $params = [];
            foreach ($idMonedas as $i => $idm) { $k=":k{$i}"; $ph[]=$k; $params[$k]=$idm; }
            $cat = DB::select("SELECT DISTINCT co.id_moneda, co.id_corte, co.valor
                FROM corte co WHERE co.id_moneda IN (".implode(',', $ph).")
                ORDER BY co.id_moneda, co.valor DESC", $params);
            foreach ($cat as $c) $cortesPorMoneda[(int) $c['id_moneda']][] = $c;
        }

        // Tarjetas de moneda en una grilla de 3 columnas (una sola hoja).
        $cards = [];
        foreach ($monedasInfo as $mi) {
            $idm = $mi['id_moneda'];
            // Las monedas con total de arqueo 0 no se muestran en el acta.
            if (abs($totalesArqueo[$idm] ?? 0.0) < 0.005) continue;
            $abrev = htmlspecialchars($mi['moneda']);
            $desc  = htmlspecialchars($mi['moneda_desc'] ?: $mi['moneda']);
            $filas = '';
            foreach ($cortesPorMoneda[$idm] ?? [] as $c) {
                $ic = (int) $c['id_corte'];
                $cc = $conteo[$idm][$ic] ?? ['fajo'=>0, 'und'=>0, 'total'=>0.0];
                $filas .= "<tr><td class='c-left'>".$this->fmt($c['valor'])."</td><td>{$cc['fajo']}</td><td>{$cc['und']}</td><td class='c-right'>".$this->fmt($cc['total'])."</td></tr>";
            }
            if ($filas === '') $filas = "<tr><td colspan='4' class='empty'>Sin cortes</td></tr>";
            $totM = $this->fmt($totalesArqueo[$idm] ?? 0.0);
            $cards[] = "<table class='grid'>"
                ."<thead><tr><th colspan='4' class='card-title'>$desc</th></tr>"
                ."<tr><th class='c-left'>CORTE</th><th>FAJO</th><th>UND</th><th class='c-right'>TOTAL</th></tr></thead>"
                ."<tbody>$filas<tr class='tot'><td colspan='3' class='c-left'>TOTAL $abrev</td><td class='c-right'>$totM</td></tr></tbody></table>";
        }

        // Disposición en filas de 3 celdas.
        $cols = 3;
        $gridHtml = '';
        if ($cards) {
            $gridHtml = "<table class='layout'>";
            for ($i = 0; $i < count($cards); $i += $cols) {
                $gridHtml .= '<tr>';
                for ($j = 0; $j < $cols; $j++) {
                    $card = $cards[$i + $j] ?? '';
                    $gridHtml .= "<td class='cell'>$card</td>";
                }
                $gridHtml .= '</tr>';
            }
            $gridHtml .= '</table>';
        } else {
            $gridHtml = "<p class='empty'>Sin marbetes registrados.</p>";
        }


        // --- Cabecera / certificación / firma ---
        $logoPath = public_path('images/gmbsrl.png');
        $logo = is_file($logoPath) ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($logoPath)) : '';
        $logoHtml = $logo ? "<img src=\"$logo\" class=\"logo\" alt=\"Gambarte S.R.L.\">" : '<span class="logo-txt">GAMBARTE</span>';

        $firma = (new PosUsuarioPreferenciaService())->firmaDataUri($usuario);
        $firmaHtml = $firma ? "<img src=\"$firma\" class=\"firma-img\" alt=\"Firma del cajero\">" : '';

        $cajero = trim((string) $sesion['cajero_nombre']) ?: ('Código '.$sesion['cod_usuario']);
        $cajeroUpper = htmlspecialchars(strtoupper($cajero));
        $usuarioLogin = htmlspecialchars((string) ($sesion['usuario_login'] ?: ('cod '.$sesion['cod_usuario'])));
        $agenciaHead = htmlspecialchars('AGENCIA '.strtoupper((string) $sesion['agencia']));
        $actaTitulo = $tipo === 'cierre' ? 'Acta de Cierre de Caja' : 'Acta de Apertura de Caja';
        $cajaNum = htmlspecialchars((string) $sesion['num_caja']);

        $fechaHora = $tipo === 'cierre' ? $sesion['hora_cierre'] : $sesion['hora_apertura'];
        $horaOp = $fechaHora ? date('H:i:s', strtotime($fechaHora)) : '—';
        $fechaLarga = $this->fechaLarga($fechaHora ?: $sesion['fecha']);
        $fechaImpresion = date('d/m/Y - H:i:s');
        $accion = $tipo === 'cierre' ? 'el cierre y arqueo' : 'la apertura y arqueo';

        $titulo = $tipo === 'cierre' ? 'ACTA DE CIERRE DE CAJA' : 'ACTA DE APERTURA DE CAJA';

        // Segunda hoja (solo cierre): Reporte de Movimientos en Caja + Cuadre de Caja.
        $cuadrePage = $tipo === 'cierre'
            ? $this->cuadreHtml($agencia, (int) $sesion['num_caja'], (int) $sesion['cod_usuario'], $sesion['fecha'], $monedasInfo, $sesion['hora_apertura'] ?? null, $sesion['hora_cierre'] ?? null, $agenciaHead, $cajaNum, $cajeroUpper, $usuarioLogin, $logoHtml, $fechaImpresion, $firmaHtml)
            : '';

        $html = <<<HTML
<html><head><style>
@page { margin: 10mm 10mm 14mm; }
body { font: 9px DejaVu Sans; color: #1f2937; }
.head { width: 100%; border-collapse: collapse; }
.head td { vertical-align: top; padding: 0; }
.logo { height: 40px; }
.logo-txt { font-size: 18px; font-weight: bold; color: #b91c1c; }
.center { text-align: center; }
.center .ag { font-size: 11px; font-weight: bold; letter-spacing: .3px; }
.center .acta { font-size: 13px; font-weight: bold; margin: 2px 0; }
.center .caja { font-size: 10px; font-weight: bold; }
.right { text-align: right; font-size: 8.5px; color: #374151; }
.right b { color: #111827; }
.rule { border-bottom: 2px solid #9ca3af; margin: 6px 0 8px; }
.cert { text-align: justify; font-size: 9px; line-height: 1.45; margin: 0 0 10px; }
.layout { border-collapse: collapse; }
.layout td.cell { vertical-align: top; padding: 8px 16px 16px 0; }
.control { width: 100%; border-collapse: collapse; }
.grid { width: auto; border-collapse: collapse; border: 1px solid #94a3b8; }
.grid th, .grid td { border: 1px solid #cbd5e1; padding: 3px 12px; font-size: 8.5px; text-align: center; white-space: nowrap; }
.grid .card-title { background: #e5e7eb; color: #111827; font-weight: bold; font-size: 9px; letter-spacing: .3px; }
.grid thead th { background: #f1f5f9; color: #334155; }
.grid .c-left { text-align: left; }
.grid .c-right { text-align: right; }
.grid .tot td { background: #f3f4f6; font-weight: bold; }
.grid .empty { color: #6b7280; font-style: italic; }
.control { margin-top: 4px; border: 1px solid #94a3b8; }
.control th, .control td { border: 1px solid #cbd5e1; padding: 3px 6px; font-size: 8.5px; }
.control .card-title { background: #e5e7eb; text-align: center; }
.control .c-left { text-align: left; }
.control .c-right { text-align: right; }
.sign { margin-top: 90px; text-align: center; }
.sign2 { margin-top: 90px; }
.firma-img { height: 58px; max-width: 240px; display: block; margin: 0 auto -8px; }
.sign .line { border-top: 1px solid #111827; width: 270px; margin: 0 auto; }
.sign .nombre { font-weight: bold; font-size: 10px; margin-top: 2px; }
.sign .rol, .sign .emp { font-size: 9px; }
.sign .cap { font-size: 9px; margin-top: 4px; color: #374151; }
.foot { position: fixed; bottom: -9mm; font-size: 7.5px; color: #6b7280; width: 100%; text-align: center; }
.pagebreak { page-break-before: always; }
.p2head { width: 100%; border-collapse: collapse; margin-bottom: 6px; }
.p2head td { vertical-align: middle; padding: 0; }
.p2head .ag { font-size: 12px; font-weight: bold; }
.p2head .ti { font-size: 11px; font-weight: bold; }
.p2head .cj { font-size: 10px; font-weight: bold; }
.sec { font-size: 9px; font-weight: bold; margin: 8px 0 3px; color: #111827; }
.datoap { font-size: 9px; margin: 2px 0 4px; }
.mov { width: 100%; border-collapse: collapse; margin-bottom: 6px; }
.mov th { background: #eef2f7; border: 0.5px solid #333; padding: 3px 5px; font-size: 8px; font-weight: bold; text-align: center; }
.mov td { border: 0.5px solid #333; padding: 2px 5px; font-size: 8px; }
.mov .c { text-align: center; }
.mov .r { text-align: right; }
.mov .l { text-align: left; }
.mov .cnt { text-align: left; font-weight: bold; border-right: 0; }
.mov .amt { text-align: right; border-left: 0; }
.mov .eq { font-weight: bold; }
</style></head><body>
<table class="head"><tr>
  <td style="width:28%">$logoHtml</td>
  <td class="center" style="width:44%">
    <div class="ag">$agenciaHead</div>
    <div class="acta">$actaTitulo</div>
    <div class="caja">[$cajaNum] $cajeroUpper</div>
  </td>
  <td class="right" style="width:28%">
    <div><b>Usuario:</b> $usuarioLogin</div>
    <div><b>Fecha y Hora de<br>impresión:</b></div>
    <div>$fechaImpresion</div>
  </td>
</tr></table>
<div class="rule"></div>
<p class="cert">A horas <b>$horaOp</b> del día <b>$fechaLarga</b>, se procedió a realizar $accion de la CAJA [$cajaNum] en la $agenciaHead. Al efecto, <b>certifico para los fines consiguientes de Ley</b>, que los fondos recontados son todos los fondos en mi poder, de lo cual doy fe en mi calidad de cajero.</p>
$gridHtml
<div class="sign">
  $firmaHtml
  <div class="line"></div>
  <div class="nombre">$cajeroUpper</div>
  <div class="rol">CAJERO(A)</div>
  <div class="emp">GAMBARTE S.R.L.</div>
  <div class="cap">Firma y Sello Cajero</div>
</div>
$cuadrePage
<div class="foot">Gambarte S.R.L. &middot; $titulo &middot; Caja $cajaNum &middot; Emitido $fechaImpresion</div>
</body></html>
HTML;

        $opt = new Options();
        $opt->set('isRemoteEnabled', false);
        $pdf = new Dompdf($opt);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('letter', 'portrait');
        $pdf->render();
        return ['binary'=>$pdf->output(), 'filename'=>strtolower(str_replace(' ', '_', $titulo))."_caja_{$sesion['num_caja']}.pdf"];
    }

    private function fmt($n): string
    {
        return number_format((float) $n, 2, ',', '.');
    }

    private function fechaLarga(?string $dt): string
    {
        if (!$dt) return '—';
        $ts = strtotime($dt);
        if (!$ts) return '—';
        $dias  = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];
        $meses = ['', 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
        return $dias[(int) date('w', $ts)].' '.date('d', $ts).' de '.$meses[(int) date('n', $ts)].' de '.date('Y', $ts);
    }

    private function fechaHoraLarga(?string $dt): string
    {
        if (!$dt) return '—';
        $ts = strtotime($dt);
        if (!$ts) return '—';
        return $this->fechaLarga($dt).' - '.date('H:i:s', $ts);
    }

    /** SUMA de saldo_caja por código de conciliación (con signo) para la caja/moneda/fecha. */
    private function sumOp(int $idMoneda, int $idAgencia, $numCaja, string $op, string $fecha): float
    {
        return (float) DB::scalar(
            "SELECT COALESCE(SUM(s.saldo), 0)
               FROM caja b JOIN saldo_caja s ON s.id_caja = b.id_caja
              WHERE b.id_agencia = :a AND b.num_caja = :n AND b.id_moneda = :m
                AND DATE(s.fec_crea_saldo) = :f AND s.conciliacion = :op",
            [':a' => $idAgencia, ':n' => $numCaja, ':m' => $idMoneda, ':f' => $fecha, ':op' => $op]
        );
    }

    /** CONTEO de operaciones por código de conciliación. */
    private function countOp(int $idMoneda, int $idAgencia, $numCaja, string $op, string $fecha): int
    {
        return (int) DB::scalar(
            "SELECT COUNT(*)
               FROM caja b JOIN saldo_caja s ON s.id_caja = b.id_caja
              WHERE b.id_agencia = :a AND b.num_caja = :n AND b.id_moneda = :m
                AND DATE(s.fec_crea_saldo) = :f AND s.conciliacion = :op",
            [':a' => $idAgencia, ':n' => $numCaja, ':m' => $idMoneda, ':f' => $fecha, ':op' => $op]
        );
    }

    /** Nº de movimientos (todo lo que no es control 'A'/'C') de una moneda en la caja. */
    private function countMovimientos(int $idMoneda, int $idAgencia, $numCaja, string $fecha): int
    {
        return (int) DB::scalar(
            "SELECT COUNT(*)
               FROM caja b JOIN saldo_caja s ON s.id_caja = b.id_caja
              WHERE b.id_agencia = :a AND b.num_caja = :n AND b.id_moneda = :m
                AND DATE(s.fec_crea_saldo) = :f AND s.conciliacion NOT IN ('A', 'C')",
            [':a' => $idAgencia, ':n' => $numCaja, ':m' => $idMoneda, ':f' => $fecha]
        );
    }

    /** Etiqueta legible para cada código de conciliación de saldo_caja. */
    private function opLabel(string $cod): string
    {
        static $map = [
            'EC' => 'Compra de moneda', 'SC' => 'Venta de moneda', 'VC' => 'Vuelto de cambio', 'AC' => 'Anulación de cambio',
            'EG' => 'Envío de giro', 'SG' => 'Pago de giro', 'IG' => 'ITF de giro', 'OG' => 'Comisión de giro', 'DG' => 'Devolución de giro', 'AG' => 'Anulación de giro',
            'ER' => 'Envío de remesa', 'SR' => 'Pago de remesa', 'OR' => 'Comisión de remesa', 'IR' => 'ITF de remesa', 'LR' => 'Liquidación de remesa', 'DR' => 'Depósito de remesa', 'VR' => 'Devolución de remesa', 'AR' => 'Anulación de remesa',
            'ET' => 'Recibido de bóveda', 'ST' => 'Transferencia a bóveda', 'EO' => 'Recibido de otro cajero', 'SO' => 'Traspaso a otro cajero',
            'EE' => 'Ingreso de efectivo', 'SE' => 'Salida de efectivo / ITF', 'EA' => 'Egreso autorizado', 'IA' => 'Ingreso autorizado', 'RA' => 'Reversión de egreso',
            'DB' => 'Depósito bancario', 'RB' => 'Retiro bancario', 'SI' => 'Retención ITF cuenta', 'EX' => 'Traspaso de cuenta', 'SX' => 'Traspaso a cuenta', 'IC' => 'Cobro de cheque', 'AT' => 'Ajuste', 'CR' => 'Rectificación', 'CC' => 'Cancelación',
        ];
        return $map[$cod] ?? $cod;
    }

    /**
     * Segunda hoja del cierre: "Reporte de Movimientos en Caja" + "Cuadre de Caja".
     * Replica la lógica del legacy (muestra_arqueo_caja_dia_nuevo.php) leyendo los
     * códigos de conciliación de saldo_caja, que el POS nuevo ya emite igual.
     */
    private function cuadreHtml(int $idAgencia, $numCaja, int $codUsuario, string $fecha, array $monedasInfo, ?string $horaApertura, ?string $horaCierre, string $agenciaHead, string $cajaNum, string $cajeroUpper, string $usuarioLogin, string $logoHtml, string $fechaImpresion, string $firmaHtml = ''): string
    {
        // Ids de BOB/USD por abreviatura (la tabla ventanilla/remesa los distingue).
        $bob = (int) (DB::scalar("SELECT id_moneda FROM moneda WHERE abreviatura = 'BOB' LIMIT 1") ?? 2);
        $usd = (int) (DB::scalar("SELECT id_moneda FROM moneda WHERE abreviatura = 'USD' LIMIT 1") ?? 1);

        // === Tabla 1: movimientos por moneda (apertura, giros, cambios) ===
        $filasMov = '';
        foreach ($monedasInfo as $mi) {
            $m = (int) $mi['id_moneda'];
            $apertura = $this->sumOp($m, $idAgencia, $numCaja, 'A', $fecha);
            if ($this->countMovimientos($m, $idAgencia, $numCaja, $fecha) === 0 && abs($apertura) < 0.00001) continue;

            $entradaGiro = $this->sumOp($m, $idAgencia, $numCaja, 'EG', $fecha) + $this->sumOp($m, $idAgencia, $numCaja, 'IG', $fecha) + $this->sumOp($m, $idAgencia, $numCaja, 'OG', $fecha) - $this->sumOp($m, $idAgencia, $numCaja, 'AG', $fecha);
            $salidaGiro  = $this->sumOp($m, $idAgencia, $numCaja, 'SG', $fecha);
            $cEnvGiro = $this->countOp($m, $idAgencia, $numCaja, 'EG', $fecha);
            $cPagGiro = $this->countOp($m, $idAgencia, $numCaja, 'SG', $fecha);

            $entradaCambios = $this->sumOp($m, $idAgencia, $numCaja, 'EC', $fecha) + $this->sumOp($m, $idAgencia, $numCaja, 'VC', $fecha);
            $salidaCambios  = $this->sumOp($m, $idAgencia, $numCaja, 'SC', $fecha);
            $cEC = $this->countOp($m, $idAgencia, $numCaja, 'EC', $fecha);
            $cSC = $this->countOp($m, $idAgencia, $numCaja, 'SC', $fecha);

            if ($m === $bob) {
                // Para BOB las columnas se invierten (compra divisa = sale BOB).
                $compraCnt = $cSC; $compraMonto = $salidaCambios; $ventaCnt = $cEC; $ventaMonto = $entradaCambios;
            } else {
                $compraCnt = $cEC; $compraMonto = $entradaCambios; $ventaCnt = $cSC; $ventaMonto = $salidaCambios;
            }

            $filasMov .= "<tr>"
                ."<td class='c'>".htmlspecialchars($mi['moneda'])."</td>"
                ."<td class='r'>".$this->fmt($apertura)."</td>"
                ."<td class='cnt'>$cEnvGiro</td><td class='amt'>".$this->fmt($entradaGiro)."</td>"
                ."<td class='cnt'>$cPagGiro</td><td class='amt'>".$this->fmt($salidaGiro)."</td>"
                ."<td class='cnt'>$compraCnt</td><td class='amt'>".$this->fmt($compraMonto)."</td>"
                ."<td class='cnt'>$ventaCnt</td><td class='amt'>".$this->fmt($ventaMonto)."</td>"
                ."</tr>";
        }
        if ($filasMov === '') $filasMov = "<tr><td class='c' colspan='10'>Sin movimientos registrados</td></tr>";

        $tablaMov = "<table class='mov'><tr>"
            ."<th>MONEDA</th><th>APERTURA</th>"
            ."<th colspan='2'>GIROS ENVIADOS</th><th colspan='2'>GIROS PAGADOS</th>"
            ."<th colspan='2'>COMPRA MONEDA</th><th colspan='2'>VENTA MONEDA</th></tr>$filasMov</table>";

        // === Tabla 2: remesas / ventanilla / depósito bancario ===
        $entRemBob = $this->sumOp($bob, $idAgencia, $numCaja, 'OR', $fecha) + $this->sumOp($bob, $idAgencia, $numCaja, 'IR', $fecha);
        $salRemBob = $this->sumOp($bob, $idAgencia, $numCaja, 'SR', $fecha) + $this->sumOp($bob, $idAgencia, $numCaja, 'LR', $fecha);
        $salDepBob = $this->sumOp($bob, $idAgencia, $numCaja, 'DR', $fecha);
        $entRemUsd = $this->sumOp($usd, $idAgencia, $numCaja, 'ER', $fecha) + $this->sumOp($usd, $idAgencia, $numCaja, 'OR', $fecha) + $this->sumOp($usd, $idAgencia, $numCaja, 'IR', $fecha);
        $salRemUsd = $this->sumOp($usd, $idAgencia, $numCaja, 'SR', $fecha) + $this->sumOp($usd, $idAgencia, $numCaja, 'LR', $fecha);
        $salDepUsd = $this->sumOp($usd, $idAgencia, $numCaja, 'DR', $fecha);
        $cEnvRem = $this->countOp($usd, $idAgencia, $numCaja, 'ER', $fecha);
        $cPagRemBob = $this->countOp($bob, $idAgencia, $numCaja, 'SR', $fecha) + $this->countOp($bob, $idAgencia, $numCaja, 'LR', $fecha) + $this->countOp($bob, $idAgencia, $numCaja, 'VR', $fecha);
        $cPagRemUsd = $this->countOp($usd, $idAgencia, $numCaja, 'SR', $fecha) + $this->countOp($usd, $idAgencia, $numCaja, 'LR', $fecha) + $this->countOp($usd, $idAgencia, $numCaja, 'VR', $fecha);
        $cDepBob = $this->countOp($bob, $idAgencia, $numCaja, 'DR', $fecha);
        $cDepUsd = $this->countOp($usd, $idAgencia, $numCaja, 'DR', $fecha);

        $tablaRem = "<table class='mov'>"
            ."<tr><th>REMESA</th><th colspan='2'>VENTANILLA BOB</th><th colspan='2'>VENTANILLA USD</th><th colspan='2'>DEPÓSITO BANCARIO BOB</th><th colspan='2'>DEPÓSITO BANCARIO USD</th></tr>"
            ."<tr><td class='c'>ENVÍO</td>"
            ."<td class='r' colspan='2'>".$this->fmt($entRemBob)."</td>"
            ."<td class='cnt'>$cEnvRem</td><td class='amt'>".$this->fmt($entRemUsd)."</td>"
            ."<td class='c' colspan='2'>-</td><td class='c' colspan='2'>-</td></tr>"
            ."<tr><td class='c'>PAGO</td>"
            ."<td class='cnt'>$cPagRemBob</td><td class='amt'>".$this->fmt($salRemBob)."</td>"
            ."<td class='cnt'>$cPagRemUsd</td><td class='amt'>".$this->fmt($salRemUsd)."</td>"
            ."<td class='cnt'>$cDepBob</td><td class='amt'>".$this->fmt($salDepBob)."</td>"
            ."<td class='cnt'>$cDepUsd</td><td class='amt'>".$this->fmt($salDepUsd)."</td></tr></table>";

        // === Ingresos / Egresos (detalle desde saldo_caja) ===
        $movs = DB::select(
            "SELECT s.fec_crea_saldo AS fecha, m.abreviatura AS moneda, s.saldo, s.conciliacion
               FROM caja b JOIN saldo_caja s ON s.id_caja = b.id_caja JOIN moneda m ON m.id_moneda = b.id_moneda
              WHERE b.id_agencia = :a AND b.num_caja = :n AND DATE(s.fec_crea_saldo) = :f
                AND s.conciliacion NOT IN ('A', 'C')
              ORDER BY s.fec_crea_saldo",
            [':a' => $idAgencia, ':n' => $numCaja, ':f' => $fecha]
        );
        $filasIng = ''; $filasEgr = '';
        foreach ($movs as $mv) {
            $saldo = (float) $mv['saldo'];
            if (abs($saldo) < 0.00001) continue;
            $fila = "<tr><td class='c'>".date('H:i:s', strtotime($mv['fecha']))."</td>"
                ."<td class='c'>".htmlspecialchars($mv['moneda'])."</td>"
                ."<td class='r'>".$this->fmt(abs($saldo))."</td>"
                ."<td class='l'>".htmlspecialchars($this->opLabel($mv['conciliacion']))."</td>"
                ."<td class='l'>".htmlspecialchars($mv['conciliacion'])."</td></tr>";
            if ($saldo > 0) $filasIng .= $fila; else $filasEgr .= $fila;
        }
        $thIE = "<tr><th>HORA</th><th>MONEDA</th><th>MONTO</th><th>DETALLE</th><th>GLOSA</th></tr>";
        if ($filasIng === '') $filasIng = "<tr><td class='c' colspan='5'>No existen ingresos registrados para este día</td></tr>";
        if ($filasEgr === '') $filasEgr = "<tr><td class='c' colspan='5'>No existen egresos registrados para este día</td></tr>";
        $tablaIng = "<div class='sec'>INGRESOS DE MONEDA</div><table class='mov'>$thIE$filasIng</table>";
        $tablaEgr = "<div class='sec'>EGRESOS DE MONEDA</div><table class='mov'>$thIE$filasEgr</table>";

        // === Cuadre de caja por moneda ===
        $filasCuadre = '';
        foreach ($monedasInfo as $mi) {
            $m = (int) $mi['id_moneda'];
            $apertura = $this->sumOp($m, $idAgencia, $numCaja, 'A', $fecha);
            if ($this->countMovimientos($m, $idAgencia, $numCaja, $fecha) === 0 && abs($apertura) < 0.00001) continue;
            $cierre = $this->sumOp($m, $idAgencia, $numCaja, 'C', $fecha);

            $entradaCambios = $this->sumOp($m, $idAgencia, $numCaja, 'EC', $fecha) + $this->sumOp($m, $idAgencia, $numCaja, 'VC', $fecha);
            $salidaCambios  = $this->sumOp($m, $idAgencia, $numCaja, 'SC', $fecha);
            $entradaGiro = $this->sumOp($m, $idAgencia, $numCaja, 'EG', $fecha) + $this->sumOp($m, $idAgencia, $numCaja, 'IG', $fecha) + $this->sumOp($m, $idAgencia, $numCaja, 'OG', $fecha) - $this->sumOp($m, $idAgencia, $numCaja, 'AG', $fecha);
            $salidaGiro  = $this->sumOp($m, $idAgencia, $numCaja, 'SG', $fecha) + $this->sumOp($m, $idAgencia, $numCaja, 'DG', $fecha);

            $totalIngreso = $apertura + $entradaCambios + $entradaGiro
                + $this->sumOp($m, $idAgencia, $numCaja, 'ER', $fecha) + $this->sumOp($m, $idAgencia, $numCaja, 'IR', $fecha) + $this->sumOp($m, $idAgencia, $numCaja, 'OR', $fecha)
                + $this->sumOp($m, $idAgencia, $numCaja, 'ET', $fecha) + $this->sumOp($m, $idAgencia, $numCaja, 'EE', $fecha) + $this->sumOp($m, $idAgencia, $numCaja, 'RB', $fecha)
                + $this->sumOp($m, $idAgencia, $numCaja, 'IC', $fecha) + $this->sumOp($m, $idAgencia, $numCaja, 'EX', $fecha) + $this->sumOp($m, $idAgencia, $numCaja, 'EO', $fecha)
                + $this->sumOp($m, $idAgencia, $numCaja, 'IA', $fecha);
            $totalEgreso = $salidaCambios + $salidaGiro
                + $this->sumOp($m, $idAgencia, $numCaja, 'SR', $fecha) + $this->sumOp($m, $idAgencia, $numCaja, 'DR', $fecha) + $this->sumOp($m, $idAgencia, $numCaja, 'LR', $fecha)
                + $this->sumOp($m, $idAgencia, $numCaja, 'ST', $fecha) + $this->sumOp($m, $idAgencia, $numCaja, 'VR', $fecha) + $this->sumOp($m, $idAgencia, $numCaja, 'SE', $fecha)
                + $this->sumOp($m, $idAgencia, $numCaja, 'DB', $fecha) + $this->sumOp($m, $idAgencia, $numCaja, 'SI', $fecha) + $this->sumOp($m, $idAgencia, $numCaja, 'EA', $fecha)
                + $this->sumOp($m, $idAgencia, $numCaja, 'SX', $fecha) + $this->sumOp($m, $idAgencia, $numCaja, 'SO', $fecha) + $this->sumOp($m, $idAgencia, $numCaja, 'AT', $fecha);
            // La anulación de cambio (AC) entra o sale según la moneda.
            $ac = $this->sumOp($m, $idAgencia, $numCaja, 'AC', $fecha);
            if ($m !== $bob) $totalIngreso += $ac; else $totalEgreso += $ac;

            $totalSistema = $totalIngreso + $totalEgreso;
            $rectificacion = $this->sumOp($m, $idAgencia, $numCaja, 'CR', $fecha);
            $cancelacion   = $this->sumOp($m, $idAgencia, $numCaja, 'CC', $fecha);
            $diferencia = round($cierre, 2) - round($totalSistema, 2) - $rectificacion + $cancelacion;
            $marca = abs($diferencia) < 0.005 ? '=' : ($diferencia > 0 ? 'S' : 'F');

            $filasCuadre .= "<tr>"
                ."<td class='c'>".htmlspecialchars($mi['moneda'])."</td>"
                ."<td class='r'>".$this->fmt($totalIngreso)."</td>"
                ."<td class='r'>".$this->fmt($totalEgreso)."</td>"
                ."<td class='r'>".$this->fmt($totalSistema)."</td>"
                ."<td class='r'>".$this->fmt($cierre)."</td>"
                ."<td class='r'>".$this->fmt($rectificacion)."</td>"
                ."<td class='r'>".$this->fmt($cancelacion)."</td>"
                ."<td class='r eq'>".$this->fmt($diferencia)." ($marca)</td></tr>";
        }
        if ($filasCuadre === '') $filasCuadre = "<tr><td class='c' colspan='8'>Sin movimientos para cuadrar</td></tr>";
        $tablaCuadre = "<table class='mov'><tr>"
            ."<th>MONEDA</th><th>TOTAL INGRESO</th><th>TOTAL EGRESO</th><th>TOTAL SISTEMA</th>"
            ."<th>DECLARADO</th><th>RECTIFICADO<sup>1</sup></th><th>CANCELADO<sup>2</sup></th><th>DIFERENCIA</th></tr>$filasCuadre</table>";

        $fApertura = $this->fechaHoraLarga($horaApertura);
        $fCierre   = $this->fechaHoraLarga($horaCierre);

        return "<div class='pagebreak'></div>"
            ."<table class='p2head'><tr>"
            ."<td style='width:22%'>$logoHtml</td>"
            ."<td style='width:56%' class='center'><div class='ag'>$agenciaHead</div><div class='ti'>Reporte de Movimientos en Caja</div><div class='cj'>[$cajaNum] $cajeroUpper</div></td>"
            ."<td style='width:22%' class='right'><div><b>Usuario:</b> $usuarioLogin</div><div><b>Fecha y Hora de<br>impresión:</b></div><div>$fechaImpresion</div></td>"
            ."</tr></table><div class='rule'></div>"
            ."<div class='datoap'><b>Fecha y Hora de la Apertura:</b> $fApertura</div>"
            .$tablaMov
            .$tablaRem
            .$tablaIng
            .$tablaEgr
            ."<div class='sec'>CUADRE DE CAJA &mdash; Fecha y Hora del Cierre de Caja: $fCierre</div>"
            .$tablaCuadre
            ."<div style='font-size:8px; margin-top:4px'><b><sup>1</sup> Rectificación autorizada bajo informe de error cometido por el cajero.</b><br>"
            ."<b><sup>2</sup> Cancelación autorizada bajo informe de error cometido por el cajero.</b></div>"
            ."<div class='sign sign2'>$firmaHtml<div class='line'></div>"
            ."<div class='nombre'>$cajeroUpper</div><div class='rol'>CAJERO(A)</div>"
            ."<div class='emp'>GAMBARTE S.R.L.</div><div class='cap'>Firma y Sello Cajero</div></div>";
    }
}

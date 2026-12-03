<?php

namespace App\Modules\Cajero\Controllers;

use App\Modules\Shared\Http\ApiController;
use App\Modules\Uif\Services\UifExporter;

/**
 * Impresión en caja de los formularios regulatorios UIF generados por una
 * operación recién registrada (PCC-06, PCC-08, Formulario Complemento y
 * Resultado de Listas de Control). Reutiliza el generador del módulo UIF,
 * pero expuesto bajo el grupo `cajero` para que el rol de agencia pueda
 * imprimirlos desde el POS. Los documentos son idénticos al legacy.
 */
class CajeroFormularioUifController extends ApiController
{
    private UifExporter $exporter;

    public function __construct(UifExporter $exporter)
    {
        $this->exporter = $exporter;
        set_time_limit(120);
    }

    /** PCC-06 — operaciones de Cambio (compra/venta de moneda). */
    public function pcc06(int $id)
    {
        return $this->pdf($this->exporter->pcc06Pdf($id));
    }

    /** PCC-08 — Remesa (operacion 4) y Giro Nacional (operacion 3). */
    public function pcc08(int $operacion, int $id)
    {
        return $this->pdf($this->exporter->pcc08Pdf($operacion, $id));
    }

    /** Formulario Complemento (Registro/Actualización de datos del cliente). */
    public function complemento(int $operacion, int $id)
    {
        return $this->pdf($this->exporter->complementoPdf($operacion, $id));
    }

    /** Resultado de la consulta a listas de control. */
    public function control(int $operacion, int $id)
    {
        return $this->pdf($this->exporter->controlPdf($operacion, $id));
    }

    private function pdf(array $result)
    {
        return response($result['binary'], 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"{$result['filename']}\"",
            'Content-Length'      => strlen($result['binary']),
            'Cache-Control'       => 'no-store',
        ]);
    }
}

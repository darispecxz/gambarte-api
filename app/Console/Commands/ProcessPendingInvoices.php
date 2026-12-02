<?php

namespace App\Console\Commands;

use App\Modules\Facturacion\FacturacionPendienteService;
use Illuminate\Console\Command;

class ProcessPendingInvoices extends Command
{
    protected $signature = 'facturacion:procesar-pendientes {--limit=100}';
    protected $description = 'Emite cambios cuya factura quedó pendiente por falta de configuración';

    public function handle(FacturacionPendienteService $pendientes): int
    {
        $resultado = $pendientes->procesarCambios((int) $this->option('limit'));
        $this->info("Emitidas: {$resultado['emitidas']}; aún pendientes: {$resultado['pendientes']}.");
        return self::SUCCESS;
    }
}

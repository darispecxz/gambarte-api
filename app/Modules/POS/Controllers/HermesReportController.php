<?php

namespace App\Modules\POS\Controllers;

use App\Modules\POS\Services\PosAdminService;
use App\Modules\Shared\Http\ApiController;
use App\Modules\UtilidadCambiaria\Services\UtilidadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class HermesReportController extends ApiController
{
    public function __construct(private PosAdminService $pos, private UtilidadService $utilidad) {}

    public function cashClosures(Request $request): JsonResponse
    {
        $fecha = $this->requireFecha($request, 'fecha');
        $holgura = (float) $request->query('holgura', 1);
        $cierres = $this->pos->cierresCaja($fecha, null, $holgura);
        foreach ($this->pos->cajasSinCerrar($fecha) as $caja) $cierres[] = ['idCaja' => (int) $caja['id_caja'], 'numCaja' => (int) $caja['num_caja'], 'fecha' => $fecha,
            'agencia' => $caja['agencia'], 'agenciaAbr' => $caja['agencia_abr'], 'cajero' => $caja['cajero'], 'login' => $caja['login_usu'],
            'moneda' => $caja['moneda'], 'diferencia' => 0, 'tipo' => 'sin_diferencia', 'conciliado' => false, 'sinCerrar' => true, 'estadoFalla' => null, 'glosa' => null];
        return $this->respond($request, 'cash-closures', ['fecha' => $fecha, 'holgura' => $holgura, 'cierres' => $cierres]);
    }

    public function dailyProfit(Request $request): JsonResponse
    {
        $fecha = $this->requireFecha($request, 'fecha');
        return $this->respond($request, 'daily-profit', ['fecha' => $fecha] + $this->utilidad->agencia($fecha, $fecha, null, null));
    }

    public function cashierRanking(Request $request): JsonResponse
    {
        $fecha = $this->requireFecha($request, 'fecha');
        $result = $this->utilidad->ranking($fecha, $fecha, null, null);
        return $this->respond($request, 'cashier-ranking', ['fecha' => $fecha, 'ranking' => array_slice($result['ranking'], 0, 3), 'resumen' => $result['resumen']]);
    }

    public function redistribution(Request $request): JsonResponse
    {
        $ini = $this->requireFecha($request, 'ini');
        $fin = $this->requireFecha($request, 'fin');
        if ($ini > $fin) abort(422, 'El parámetro ini no puede ser posterior a fin.');
        return $this->respond($request, 'redistribution', ['ini' => $ini, 'fin' => $fin] + $this->utilidad->redistribucion($ini, $fin, null, null));
    }

    private function respond(Request $request, string $report, array $data): JsonResponse
    {
        Log::info('Hermes report delivered to service', [
            'report' => $report, 'correlation_id' => $request->header('X-Correlation-Id') ?: null,
            'service_sub' => $request->attributes->get('hermes_claims')['sub'] ?? null,
        ]);
        return $this->ok($data);
    }
}

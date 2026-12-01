<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DemandeCamion;
use App\Models\PassageEvent;
use App\Services\JournalIntegrityService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupervisionController extends Controller
{
    public function __construct(private readonly JournalIntegrityService $integrity)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'terminal' => ['sometimes', 'string', 'max:10'],
        ]);

        $date = CarbonImmutable::parse($validated['date'] ?? now()->toDateString());
        $terminal = isset($validated['terminal']) ? strtoupper((string) $validated['terminal']) : null;

        $camions = DemandeCamion::query()
            ->join('demandes_rdv', 'demandes_rdv.id', '=', 'demande_camions.demande_rdv_id')
            ->leftJoin('creneaux', 'creneaux.id', '=', 'demandes_rdv.creneau_id')
            ->where('demandes_rdv.status', 'validee')
            ->when($terminal, fn ($q) => $q->where('demandes_rdv.terminal', $terminal));

        $todayCamions = (clone $camions)->whereDate('creneaux.date', $date->toDateString());

        $statusCounts = (clone $todayCamions)
            ->select('demande_camions.passage_status', DB::raw('COUNT(*) as total'))
            ->groupBy('demande_camions.passage_status')
            ->pluck('total', 'demande_camions.passage_status');

        $countStatuses = function (array $statuses) use ($statusCounts): int {
            $total = 0;
            foreach ($statuses as $status) {
                $total += (int) $statusCounts->get($status, 0);
            }

            return $total;
        };

        $eventsToday = PassageEvent::query()
            ->whereDate('occurred_at', $date->toDateString())
            ->when($terminal, function ($q) use ($terminal) {
                $q->whereHas('demande', fn ($d) => $d->where('terminal', $terminal));
            });

        $avgProcessingMinutes = (clone $todayCamions)
            ->whereNotNull('demande_camions.entered_at')
            ->whereNotNull('demande_camions.exited_at')
            ->get(['demande_camions.entered_at', 'demande_camions.exited_at'])
            ->avg(fn ($row) => $row->entered_at?->diffInMinutes($row->exited_at));

        $kpis = [
            'date' => $date->toDateString(),
            'terminal' => $terminal,
            'total_expected' => $countStatuses([DemandeCamion::PASSAGE_EXPECTED, 'En attente']),
            'in_terminal' => $countStatuses([DemandeCamion::PASSAGE_IN_TERMINAL, 'Dans le terminal']),
            'in_yard' => $countStatuses([DemandeCamion::PASSAGE_IN_YARD, "Dans l'entrepôt"]),
            'exited' => $countStatuses([DemandeCamion::PASSAGE_EXITED, DemandeCamion::PASSAGE_CLOSED, 'Sorti du terminal', 'Clôturé']),
            'entries_today' => (clone $eventsToday)->where('type', PassageEvent::TYPE_ENTRY)->count(),
            'yard_today' => (clone $eventsToday)->where('type', PassageEvent::TYPE_YARD)->count(),
            'exits_today' => (clone $eventsToday)->where('type', PassageEvent::TYPE_EXIT)->count(),
            'derogations_today' => (clone $eventsToday)->where('is_derogation', true)->count(),
            'avg_processing_minutes' => $avgProcessingMinutes !== null ? round((float) $avgProcessingMinutes, 1) : null,
        ];

        $integrity = $this->integrity->verify();

        return response()->json([
            'data' => $kpis,
            'meta' => [
                'integrity' => $integrity,
            ],
        ]);
    }
}

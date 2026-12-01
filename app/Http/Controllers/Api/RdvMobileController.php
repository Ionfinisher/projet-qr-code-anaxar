<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DemandeCamion;
use App\Support\RdvId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RdvMobileController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'status' => ['sometimes', 'string', 'max:30'],
            'terminal' => ['sometimes', 'string', 'max:10'],
            'search' => ['sometimes', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = DemandeCamion::query()
            ->select('demande_camions.*')
            ->join('demandes_rdv', 'demandes_rdv.id', '=', 'demande_camions.demande_rdv_id')
            ->leftJoin('creneaux', 'creneaux.id', '=', 'demandes_rdv.creneau_id')
            ->with(['demande.creneau', 'currentTerminal'])
            ->where('demandes_rdv.status', 'validee');

        if (! empty($validated['date'])) {
            $query->whereDate('creneaux.date', $validated['date']);
        }

        if (! empty($validated['status'])) {
            $status = DemandeCamion::normalizePassageStatus((string) $validated['status']);
            $query->whereIn('demande_camions.passage_status', match ($status) {
                DemandeCamion::PASSAGE_EXPECTED => [DemandeCamion::PASSAGE_EXPECTED, 'En attente'],
                DemandeCamion::PASSAGE_IN_TERMINAL => [DemandeCamion::PASSAGE_IN_TERMINAL, 'Dans le terminal'],
                DemandeCamion::PASSAGE_IN_YARD => [DemandeCamion::PASSAGE_IN_YARD, "Dans l'entrepôt"],
                DemandeCamion::PASSAGE_EXITED, DemandeCamion::PASSAGE_CLOSED => [DemandeCamion::PASSAGE_EXITED, DemandeCamion::PASSAGE_CLOSED, 'Sorti du terminal', 'Clôturé'],
                default => [$status],
            });
        }

        if (! empty($validated['terminal'])) {
            $query->where('demandes_rdv.terminal', strtoupper((string) $validated['terminal']));
        }

        if (! empty($validated['search'])) {
            $search = trim((string) $validated['search']);
            $query->where(function ($q) use ($search) {
                $q->where('demandes_rdv.reference', 'like', "%{$search}%")
                    ->orWhere('demande_camions.rdv_hash', 'like', "%{$search}%")
                    ->orWhere('demande_camions.vehicle_tractor', 'like', "%{$search}%")
                    ->orWhere('demande_camions.driver_last', 'like', "%{$search}%");
            });
        }

        $countsQuery = clone $query;
        $expectedStatuses = [DemandeCamion::PASSAGE_EXPECTED, 'En attente'];
        $inTerminalStatuses = [DemandeCamion::PASSAGE_IN_TERMINAL, 'Dans le terminal'];
        $inYardStatuses = [DemandeCamion::PASSAGE_IN_YARD, "Dans l'entrepôt"];
        $exitedStatuses = [DemandeCamion::PASSAGE_EXITED, DemandeCamion::PASSAGE_CLOSED, 'Sorti du terminal', 'Clôturé'];

        $counts = [
            'total' => (clone $countsQuery)->count(),
            'expected' => (clone $countsQuery)->whereIn('demande_camions.passage_status', $expectedStatuses)->count(),
            'in_terminal' => (clone $countsQuery)->whereIn('demande_camions.passage_status', $inTerminalStatuses)->count(),
            'in_yard' => (clone $countsQuery)->whereIn('demande_camions.passage_status', $inYardStatuses)->count(),
            'exited' => (clone $countsQuery)->whereIn('demande_camions.passage_status', $exitedStatuses)->count(),
        ];

        $perPage = (int) ($validated['per_page'] ?? 20);
        $paginator = $query
            ->orderBy('creneaux.date')
            ->orderBy('creneaux.start')
            ->orderBy('demande_camions.position')
            ->paginate($perPage);

        $data = $paginator->getCollection()->map(function (DemandeCamion $camion) {
            $demande = $camion->demande;
            return [
                'id' => $camion->id,
                'rdv_id' => RdvId::for($camion, $demande),
                'reference' => $demande->reference,
                'status' => DemandeCamion::normalizePassageStatus($camion->passage_status),
                'operation' => $demande->operation,
                'terminal' => $demande->terminal,
                'slot' => [
                    'date' => $demande->creneau?->date?->format('Y-m-d'),
                    'start' => $demande->creneau?->start,
                    'end' => $demande->creneau?->end,
                ],
                'truck' => [
                    'position' => $camion->position,
                    'tractor' => $camion->vehicle_tractor,
                    'trailer' => $camion->vehicle_trailer,
                    'driver' => trim(($camion->driver_first ?? '').' '.($camion->driver_last ?? '')),
                ],
                'arrived_at' => $camion->arrived_at?->toIso8601String(),
                'entered_at' => $camion->entered_at?->toIso8601String(),
                'yard_at' => $camion->yard_at?->toIso8601String(),
                'exited_at' => $camion->exited_at?->toIso8601String(),
                'closed_at' => $camion->closed_at?->toIso8601String(),
            ];
        })->values();

        return response()->json([
            'data' => $data,
            'meta' => [
                'counts' => $counts,
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'last_page' => $paginator->lastPage(),
                ],
                'filters' => [
                    'date' => $validated['date'] ?? null,
                    'status' => $validated['status'] ?? null,
                    'terminal' => $validated['terminal'] ?? null,
                    'search' => $validated['search'] ?? null,
                ],
            ],
        ]);
    }
}

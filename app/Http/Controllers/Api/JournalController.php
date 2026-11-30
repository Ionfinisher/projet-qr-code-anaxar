<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PassageEvent;
use App\Services\JournalIntegrityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class JournalController extends Controller
{
    public function __construct(private readonly JournalIntegrityService $integrity)
    {
    }

    public function index(Request $request): JsonResponse|StreamedResponse
    {
        $validated = $request->validate([
            'cursor' => ['sometimes', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'format' => ['sometimes', 'string', 'in:json,csv'],
            'type' => ['sometimes', 'string', 'max:20'],
            'demande_camion_id' => ['sometimes', 'integer', 'min:1'],
            'terminal_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $format = $validated['format'] ?? 'json';
        $limit = (int) ($validated['limit'] ?? 50);

        $query = PassageEvent::query()
            ->with(['actor:id,name', 'terminal:id,code,label', 'camion:id,rdv_hash,demande_rdv_id,position', 'demande:id,reference'])
            ->orderBy('id');

        if (! empty($validated['cursor'])) {
            $query->where('id', '>', (int) $validated['cursor']);
        }
        if (! empty($validated['type'])) {
            $query->where('type', $validated['type']);
        }
        if (! empty($validated['demande_camion_id'])) {
            $query->where('demande_camion_id', (int) $validated['demande_camion_id']);
        }
        if (! empty($validated['terminal_id'])) {
            $query->where('terminal_id', (int) $validated['terminal_id']);
        }

        $events = $query->limit($limit + 1)->get();
        $hasMore = $events->count() > $limit;
        $events = $events->take($limit)->values();
        $nextCursor = $hasMore ? $events->last()?->id : null;

        $integrity = $this->integrity->verify();
        $rows = $events->map(fn (PassageEvent $event) => $this->present($event))->values()->all();

        if ($format === 'csv') {
            return $this->csvResponse($rows, $integrity);
        }

        return response()->json([
            'data' => $rows,
            'meta' => [
                'cursor' => [
                    'next' => $nextCursor,
                    'has_more' => $hasMore,
                ],
                'integrity' => $integrity,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(PassageEvent $event): array
    {
        $rdvId = null;
        if ($event->camion?->rdv_hash) {
            $rdvId = 'PF-'.strtoupper($event->camion->rdv_hash);
        }

        $integrityOk = hash_equals($event->hash, $this->integrity->computeHash($event, $event->prev_hash));

        return [
            'id' => $event->id,
            'demande_reference' => $event->demande?->reference,
            'demande_camion_id' => $event->demande_camion_id,
            'rdv_id' => $rdvId,
            'type' => $event->type,
            'from_status' => $event->from_status,
            'to_status' => $event->to_status,
            'occurred_at' => $event->occurred_at?->toIso8601String(),
            'is_derogation' => (bool) $event->is_derogation,
            'derogation_reason' => $event->derogation_reason,
            'actor' => $event->actor ? ['id' => $event->actor->id, 'name' => $event->actor->name] : null,
            'terminal' => $event->terminal ? ['id' => $event->terminal->id, 'code' => $event->terminal->code, 'label' => $event->terminal->label] : null,
            'hash' => $event->hash,
            'prev_hash' => $event->prev_hash,
            'integrity' => $integrityOk ? 'ok' : 'invalid',
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $integrity
     */
    private function csvResponse(array $rows, array $integrity): StreamedResponse
    {
        $filename = 'journal-passages-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($rows, $integrity): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['integrity_valid', 'integrity_checked', 'integrity_broken_at', 'integrity_message']);
            fputcsv($out, [
                $integrity['valid'] ? '1' : '0',
                $integrity['checked'],
                $integrity['broken_at'],
                $integrity['message'],
            ]);
            fputcsv($out, []);
            fputcsv($out, ['id', 'demande_reference', 'rdv_id', 'type', 'from_status', 'to_status', 'occurred_at', 'is_derogation', 'derogation_reason', 'actor', 'terminal', 'hash', 'prev_hash', 'integrity']);
            foreach ($rows as $row) {
                fputcsv($out, [
                    $row['id'],
                    $row['demande_reference'],
                    $row['rdv_id'],
                    $row['type'],
                    $row['from_status'],
                    $row['to_status'],
                    $row['occurred_at'],
                    $row['is_derogation'] ? '1' : '0',
                    $row['derogation_reason'],
                    $row['actor']['name'] ?? null,
                    $row['terminal']['code'] ?? null,
                    $row['hash'],
                    $row['prev_hash'],
                    $row['integrity'],
                ]);
            }
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}

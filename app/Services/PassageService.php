<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\DemandeCamion;
use App\Models\DemandeRdv;
use App\Models\PassageEvent;
use App\Models\Terminal;
use App\Models\User;
use App\Support\RdvId;
use App\Support\SlotTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PassageService
{
    private const TOLERANCE_MINUTES = 15;

    /**
     * @param  array{type: string, occurred_at?: string|null, motif_derogation?: string|null, terminal_id?: int|null, note?: string|null}  $data
     * @return array<string, mixed>
     */
    public function recordEvent(string $identifier, array $data, User $actor): array
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                return DB::transaction(function () use ($identifier, $data, $actor): array {
                    $camion = $this->resolveCamionForUpdate($identifier);
                    $demande = $camion->demande;
                    $type = (string) $data['type'];
                    $occurredAt = isset($data['occurred_at']) && $data['occurred_at']
                        ? CarbonImmutable::parse((string) $data['occurred_at'])
                        : CarbonImmutable::now();

                    // Un double appui, une nouvelle tentative réseau ou un
                    // second scan du même QR ne doit pas créer une seconde
                    // entrée ni une seconde orientation, ni changer le hash.
                    $replay = $this->replayExistingEvent($camion, $type);
                    if ($replay !== null) {
                        return $replay;
                    }

                    $this->assertCanTransition($camion, $demande, $type, $data, $occurredAt);

                    $fromStatus = DemandeCamion::normalizePassageStatus($camion->passage_status);
                    $toStatus = $this->targetStatus($type);
                    $terminal = $this->resolveTerminal($data, $demande);
                    $isDerogation = $this->isDerogation($demande, $type, $occurredAt, $data);
                    $meta = $this->buildMeta($demande, $camion, $data, $terminal, $isDerogation, $occurredAt);

                    $prevHash = PassageEvent::query()->lockForUpdate()->latest('id')->value('hash');
                    $hashPayload = $this->hashPayload($camion, $actor, $type, $fromStatus, $toStatus, $occurredAt, $isDerogation, $data['motif_derogation'] ?? null, $meta, $prevHash);

                    $event = PassageEvent::query()->create([
                        'demande_rdv_id' => $demande->id,
                        'demande_camion_id' => $camion->id,
                        'actor_id' => $actor->id,
                        'terminal_id' => $terminal?->id,
                        'type' => $type,
                        'from_status' => $fromStatus,
                        'to_status' => $toStatus,
                        'occurred_at' => $occurredAt,
                        'is_derogation' => $isDerogation,
                        'derogation_reason' => $isDerogation ? trim((string) ($data['motif_derogation'] ?? '')) : null,
                        'meta' => $meta,
                        'prev_hash' => $prevHash,
                        'hash' => hash('sha256', $hashPayload),
                    ]);

                    $camion->forceFill($this->camionStateUpdates($camion, $type, $occurredAt, $terminal, $event))->save();

                    $camion->loadMissing(['demande.creneau', 'currentTerminal']);
                    $event->loadMissing(['actor', 'terminal']);

                    return array_merge($this->presentPassage($camion, $event), ['replayed' => false]);
                }, 3);
            } catch (QueryException $exception) {
                if ($attempt < 2 && $this->isRetryableTransactionError($exception)) {
                    continue;
                }

                throw $exception;
            }
        }

        throw new \RuntimeException('Impossible d’enregistrer l’événement de passage.');
    }

    /**
     * Rejoue une entrée ou une orientation déjà enregistrée sans aucune écriture DB.
     *
     * @return array<string, mixed>|null
     */
    private function replayExistingEvent(DemandeCamion $camion, string $type): ?array
    {
        $targetStatus = match ($type) {
            PassageEvent::TYPE_ENTRY => DemandeCamion::PASSAGE_IN_TERMINAL,
            PassageEvent::TYPE_YARD => DemandeCamion::PASSAGE_IN_YARD,
            default => null,
        };

        if ($targetStatus === null) {
            return null;
        }

        $status = DemandeCamion::normalizePassageStatus($camion->passage_status);
        if ($status !== $targetStatus) {
            return null;
        }

        $lastEvent = $camion->lastPassageEvent;
        if (! $lastEvent instanceof PassageEvent || $lastEvent->type !== $type) {
            return null;
        }

        $camion->loadMissing(['demande.creneau', 'currentTerminal']);
        $lastEvent->loadMissing(['actor', 'terminal']);

        return array_merge($this->presentPassage($camion, $lastEvent), ['replayed' => true]);
    }

    public function resolveCamion(string $identifier): DemandeCamion
    {
        $camion = $this->resolveCamionQuery($identifier)->first();

        if (! $camion) {
            throw ValidationException::withMessages(['passage' => 'Passage introuvable.']);
        }

        return $camion;
    }

    private function resolveCamionForUpdate(string $identifier): DemandeCamion
    {
        $camion = $this->resolveCamionQuery($identifier)->lockForUpdate()->first();

        if (! $camion) {
            throw ValidationException::withMessages(['passage' => 'Passage introuvable.']);
        }

        return $camion;
    }

    private function resolveCamionQuery(string $identifier)
    {
        $query = DemandeCamion::query()->with(['demande.creneau', 'currentTerminal', 'lastPassageEvent']);

        $normalized = RdvId::normalize($identifier);
        if ($normalized !== null) {
            $hash = substr($normalized, strlen(RdvId::PREFIX));

            return $query->where('rdv_hash', $hash);
        }

        if (ctype_digit($identifier)) {
            return $query->whereKey((int) $identifier);
        }

        return $query->whereRaw('1 = 0');
    }

    private function resolveTerminal(array $data, DemandeRdv $demande): ?Terminal
    {
        if (isset($data['terminal_id']) && $data['terminal_id']) {
            return Terminal::query()->find((int) $data['terminal_id']);
        }

        $code = strtoupper((string) ($demande->terminal ?? ''));
        if ($code === '') {
            return null;
        }

        return Terminal::query()->where('code', $code)->orWhere('short', $code)->first();
    }

    /**
     * @param  array{motif_derogation?: string|null}  $data
     */
    private function assertCanTransition(DemandeCamion $camion, DemandeRdv $demande, string $type, array $data, CarbonImmutable $occurredAt): void
    {
        if (! $this->isValidatedForPassage($camion, $demande)) {
            throw ValidationException::withMessages(['passage' => 'Le rendez-vous doit être validé avant tout passage.']);
        }

        $status = DemandeCamion::normalizePassageStatus($camion->passage_status);
        $allowed = match ($status) {
            DemandeCamion::PASSAGE_EXPECTED => [PassageEvent::TYPE_ENTRY],
            DemandeCamion::PASSAGE_IN_TERMINAL => [PassageEvent::TYPE_YARD, PassageEvent::TYPE_EXIT],
            DemandeCamion::PASSAGE_IN_YARD => [PassageEvent::TYPE_EXIT],
            DemandeCamion::PASSAGE_EXITED, DemandeCamion::PASSAGE_CLOSED => [],
            default => [],
        };

        if (! in_array($type, $allowed, true)) {
            throw ValidationException::withMessages([
                'type' => "Transition invalide: {$type} depuis {$status}.",
            ]);
        }

        if ($this->isOutOfSlot($demande, $occurredAt) && $type === PassageEvent::TYPE_ENTRY) {
            $motif = trim((string) ($data['motif_derogation'] ?? ''));
            if ($motif === '') {
                throw ValidationException::withMessages([
                    'motif_derogation' => 'Le motif de dérogation est obligatoire hors créneau.',
                ]);
            }
        }
    }

    /**
     * Un camion d'une demande partiellement validée dispose de son propre
     * rendez-vous : dès qu'il est approuvé et que tous ses documents sont
     * validés, son QR autorise le passage sans attendre les autres camions.
     */
    private function isValidatedForPassage(DemandeCamion $camion, DemandeRdv $demande): bool
    {
        if ($demande->isApproved()) {
            return true;
        }

        return $demande->status === DemandeRdv::STATUS_PARTIALLY_APPROVED
            && $camion->isApproved()
            && $camion->hasAllDocumentsValidated();
    }

    private function isOutOfSlot(DemandeRdv $demande, CarbonImmutable $occurredAt): bool
    {
        $creneau = $demande->creneau;
        if (! $creneau) {
            return false;
        }

        $start = SlotTime::start($creneau)->subMinutes(self::TOLERANCE_MINUTES);
        $end = SlotTime::end($creneau)->addMinutes(self::TOLERANCE_MINUTES);

        return $occurredAt->lt($start) || $occurredAt->gt($end);
    }

    private function isDerogation(DemandeRdv $demande, string $type, CarbonImmutable $occurredAt, array $data): bool
    {
        return $type === PassageEvent::TYPE_ENTRY
            && $this->isOutOfSlot($demande, $occurredAt)
            && trim((string) ($data['motif_derogation'] ?? '')) !== '';
    }

    private function targetStatus(string $type): string
    {
        return match ($type) {
            PassageEvent::TYPE_ENTRY => DemandeCamion::PASSAGE_IN_TERMINAL,
            PassageEvent::TYPE_YARD => DemandeCamion::PASSAGE_IN_YARD,
            PassageEvent::TYPE_EXIT => DemandeCamion::PASSAGE_EXITED,
            default => DemandeCamion::PASSAGE_EXPECTED,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function camionStateUpdates(DemandeCamion $camion, string $type, CarbonImmutable $occurredAt, ?Terminal $terminal, PassageEvent $event): array
    {
        $updates = [
            'passage_status' => $this->targetStatus($type),
            'last_passage_event_id' => $event->id,
            'current_terminal_id' => $terminal?->id ?? $camion->current_terminal_id,
        ];

        if ($type === PassageEvent::TYPE_ENTRY) {
            $updates['arrived_at'] = $camion->arrived_at ?? $occurredAt;
            $updates['entered_at'] = $occurredAt;
        }

        if ($type === PassageEvent::TYPE_YARD) {
            $updates['yard_at'] = $occurredAt;
        }

        if ($type === PassageEvent::TYPE_EXIT) {
            $updates['exited_at'] = $occurredAt;
            $updates['closed_at'] = $occurredAt;
            $updates['passage_status'] = DemandeCamion::PASSAGE_CLOSED;
        }

        return $updates;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildMeta(DemandeRdv $demande, DemandeCamion $camion, array $data, ?Terminal $terminal, bool $isDerogation, CarbonImmutable $occurredAt): array
    {
        $creneau = $demande->creneau;
        $start = $creneau ? SlotTime::start($creneau) : null;
        $end = $creneau ? SlotTime::end($creneau) : null;

        return [
            'rdv_id' => RdvId::for($camion, $demande),
            'demande_reference' => $demande->reference,
            'slot_date' => $creneau?->date?->format('Y-m-d'),
            'slot_start' => $creneau?->start,
            'slot_end' => $creneau?->end,
            'terminal_code' => $demande->terminal,
            'terminal_id' => $terminal?->id,
            'out_of_slot' => $this->isOutOfSlot($demande, $occurredAt),
            'is_derogation' => $isDerogation,
            'slot_window_start' => $start?->copy()->subMinutes(self::TOLERANCE_MINUTES)->toIso8601String(),
            'slot_window_end' => $end?->copy()->addMinutes(self::TOLERANCE_MINUTES)->toIso8601String(),
            'note' => isset($data['note']) ? trim((string) $data['note']) : null,
        ];
    }

    private function hashPayload(DemandeCamion $camion, User $actor, string $type, string $fromStatus, string $toStatus, CarbonImmutable $occurredAt, bool $isDerogation, ?string $motif, array $meta, ?string $prevHash): string
    {
        return json_encode([
            'prev_hash' => $prevHash,
            'demande_camion_id' => $camion->id,
            'demande_rdv_id' => $camion->demande_rdv_id,
            'actor_id' => $actor->id,
            'type' => $type,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'occurred_at' => $occurredAt->toIso8601String(),
            'is_derogation' => $isDerogation,
            'derogation_reason' => $motif ? trim($motif) : null,
            'meta' => $meta,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array<string, mixed>
     */
    public function presentPassage(DemandeCamion $camion, ?PassageEvent $event = null): array
    {
        $demande = $camion->demande;
        $event = $event ?: $camion->lastPassageEvent;

        return [
            'id' => $camion->id,
            'rdv_id' => RdvId::for($camion, $demande),
            'demande_reference' => $demande->reference,
            'status' => $camion->exited_at ? DemandeCamion::PASSAGE_CLOSED : DemandeCamion::normalizePassageStatus($camion->passage_status),
            'arrived_at' => $camion->arrived_at?->toIso8601String(),
            'entered_at' => $camion->entered_at?->toIso8601String(),
            'yard_at' => $camion->yard_at?->toIso8601String(),
            'exited_at' => $camion->exited_at?->toIso8601String(),
            'closed_at' => $camion->closed_at?->toIso8601String(),
            'terminal' => $camion->currentTerminal ? [
                'id' => $camion->currentTerminal->id,
                'code' => $camion->currentTerminal->code,
                'label' => $camion->currentTerminal->label,
            ] : null,
            'last_event' => $event ? $this->presentEvent($event) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function presentEvent(PassageEvent $event): array
    {
        return [
            'id' => $event->id,
            'type' => $event->type,
            'from_status' => $event->from_status,
            'to_status' => $event->to_status,
            'occurred_at' => $event->occurred_at?->toIso8601String(),
            'is_derogation' => (bool) $event->is_derogation,
            'derogation_reason' => $event->derogation_reason,
            'actor' => $event->actor ? ['id' => $event->actor->id, 'name' => $event->actor->name] : null,
            'terminal' => $event->terminal ? ['id' => $event->terminal->id, 'code' => $event->terminal->code] : null,
            'hash' => $event->hash,
            'prev_hash' => $event->prev_hash,
        ];
    }

    private function isRetryableTransactionError(QueryException $exception): bool
    {
        return in_array($exception->getCode(), ['40001', '40P01'], true);
    }
}

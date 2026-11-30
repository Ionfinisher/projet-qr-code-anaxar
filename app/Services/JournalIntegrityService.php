<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\PassageEvent;

final class JournalIntegrityService
{
    /**
     * @return array{valid: bool, checked: int, broken_at: int|null, message: string}
     */
    public function verify(): array
    {
        $previousHash = null;
        $checked = 0;

        PassageEvent::query()
            ->orderBy('id')
            ->chunkById(200, function ($events) use (&$previousHash, &$checked): bool {
                foreach ($events as $event) {
                    $checked++;
                    $expected = $this->computeHash($event, $previousHash);
                    if (! hash_equals((string) $event->hash, $expected) || $event->prev_hash !== $previousHash) {
                        $previousHash = 'BROKEN:'.$event->id;
                        return false;
                    }
                    $previousHash = $event->hash;
                }

                return true;
            });

        if (is_string($previousHash) && str_starts_with($previousHash, 'BROKEN:')) {
            $brokenAt = (int) substr($previousHash, strlen('BROKEN:'));

            return [
                'valid' => false,
                'checked' => $checked,
                'broken_at' => $brokenAt,
                'message' => 'Intégrité du journal compromise.',
            ];
        }

        return [
            'valid' => true,
            'checked' => $checked,
            'broken_at' => null,
            'message' => 'Journal intègre.',
        ];
    }

    public function computeHash(PassageEvent $event, ?string $prevHash): string
    {
        $payload = json_encode([
            'prev_hash' => $prevHash,
            'demande_camion_id' => $event->demande_camion_id,
            'demande_rdv_id' => $event->demande_rdv_id,
            'actor_id' => $event->actor_id,
            'type' => $event->type,
            'from_status' => $event->from_status,
            'to_status' => $event->to_status,
            'occurred_at' => $event->occurred_at?->toIso8601String(),
            'is_derogation' => (bool) $event->is_derogation,
            'derogation_reason' => $event->derogation_reason,
            'meta' => $event->meta,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return hash('sha256', $payload);
    }
}

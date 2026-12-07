<?php

namespace Tests\Feature\Api;

use App\Models\Creneau;
use App\Models\DemandeCamion;
use App\Models\DemandeDocument;
use App\Models\DemandeRdv;
use App\Models\PassageEvent;
use App\Models\Terminal;
use App\Models\User;
use App\Support\RdvId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MobilePassageApiTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::factory()->create([
            'email' => 'admin@example.com',
            'password' => Hash::make('MotDePasse123!'),
            'statut' => User::STATUS_ACTIVE,
            'must_change_password' => false,
        ]);
        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin->assignRole($role);

        return $admin;
    }

    private function token(User $user): string
    {
        return $user->createToken('mobile', ['mobile.access'])->plainTextToken;
    }

    private function approvedCamion(array $demandeAttrs = [], array $camionAttrs = []): DemandeCamion
    {
        $terminal = Terminal::query()->firstOrCreate(
            ['code' => 'LCT'],
            ['label' => 'Lomé Container Terminal', 'short' => 'LCT', 'statut' => 'active']
        );

        $creneau = Creneau::factory()->create([
            'terminal_id' => $terminal->id,
            'date' => now()->toDateString(),
            'start' => '08:00',
            'end' => '10:00',
        ]);

        $demande = DemandeRdv::factory()->approved()->create(array_merge([
            'creneau_id' => $creneau->id,
            'terminal' => 'LCT',
        ], $demandeAttrs));

        $camion = DemandeCamion::factory()->forDemande($demande, 1)->create($camionAttrs);
        $camion->forceFill(['rdv_hash' => substr(RdvId::for($camion, $demande), strlen(RdvId::PREFIX))])->save();

        return $camion->fresh(['demande.creneau']);
    }

    /**
     * Demande partiellement validée : le camion 1 porte son propre rendez-vous,
     * le camion 2 reste en attente pour que le statut agrégé soit partiel.
     */
    private function partiallyApprovedCamion(bool $approveTruck = true): DemandeCamion
    {
        $terminal = Terminal::query()->firstOrCreate(
            ['code' => 'LCT'],
            ['label' => 'Lomé Container Terminal', 'short' => 'LCT', 'statut' => 'active']
        );

        $creneau = Creneau::factory()->create([
            'terminal_id' => $terminal->id,
            'date' => now()->toDateString(),
            'start' => '08:00',
            'end' => '10:00',
        ]);

        $demande = DemandeRdv::factory()->create([
            'creneau_id' => $creneau->id,
            'terminal' => 'LCT',
            'status' => DemandeRdv::STATUS_PARTIALLY_APPROVED,
            'trucks_count' => 2,
            'decided_at' => null,
        ]);

        $camion = DemandeCamion::factory()->forDemande($demande, 1)->create([
            'review_status' => $approveTruck ? DemandeCamion::REVIEW_APPROVED : DemandeCamion::REVIEW_PENDING,
            'decided_at' => $approveTruck ? now() : null,
        ]);

        DemandeCamion::factory()->forDemande($demande, 2)->create();

        foreach (DemandeRdv::DOC_TYPES as $type) {
            DemandeDocument::factory()->create([
                'demande_rdv_id' => $demande->id,
                'demande_camion_id' => $camion->id,
                'type' => $type,
                'statut' => DemandeDocument::STATUT_VALIDE,
                'validated_at' => now(),
            ]);
        }

        $camion->forceFill([
            'rdv_hash' => substr(RdvId::for($camion, $demande), strlen(RdvId::PREFIX)),
        ])->save();

        return $camion->fresh(['demande.creneau']);
    }

    public function test_entry_event_creates_passage_and_journal_hash(): void
    {
        $admin = $this->admin();
        $camion = $this->approvedCamion();
        $rdvId = RdvId::for($camion, $camion->demande);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->token($admin))
            ->postJson("/api/v1/passages/{$rdvId}/events", [
                'type' => 'entry',
                'occurred_at' => now()->setTime(8, 30)->toIso8601String(),
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', 'in_terminal')
            ->assertJsonPath('data.last_event.type', 'entry')
            ->assertJsonPath('data.last_event.is_derogation', false);

        $this->assertDatabaseHas('passage_events', [
            'demande_camion_id' => $camion->id,
            'type' => 'entry',
            'is_derogation' => false,
        ]);

        $event = PassageEvent::query()->first();
        $this->assertNotNull($event->hash);
        $this->assertNull($event->prev_hash);
    }

    public function test_entry_is_allowed_for_approved_truck_of_partially_validated_demande(): void
    {
        $admin = $this->admin();
        $camion = $this->partiallyApprovedCamion();
        $rdvId = RdvId::for($camion, $camion->demande);

        $this->withHeader('Authorization', 'Bearer '.$this->token($admin))
            ->postJson("/api/v1/passages/{$rdvId}/events", [
                'type' => 'entry',
                'occurred_at' => now()->setTime(8, 30)->toIso8601String(),
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'in_terminal')
            ->assertJsonPath('data.last_event.type', 'entry');
    }

    public function test_entry_is_rejected_for_unapproved_truck_of_partially_validated_demande(): void
    {
        $admin = $this->admin();
        $camion = $this->partiallyApprovedCamion(false);
        $rdvId = RdvId::for($camion, $camion->demande);

        $this->withHeader('Authorization', 'Bearer '.$this->token($admin))
            ->postJson("/api/v1/passages/{$rdvId}/events", [
                'type' => 'entry',
                'occurred_at' => now()->setTime(8, 30)->toIso8601String(),
            ])
            ->assertNotFound()
            ->assertJsonPath('message', 'Le rendez-vous doit être validé avant tout passage.');
    }

    public function test_entry_out_of_slot_requires_derogation_motif(): void
    {
        $admin = $this->admin();
        $camion = $this->approvedCamion();
        $rdvId = RdvId::for($camion, $camion->demande);

        $this->withHeader('Authorization', 'Bearer '.$this->token($admin))
            ->postJson("/api/v1/passages/{$rdvId}/events", [
                'type' => 'entry',
                'occurred_at' => now()->setTime(12, 0)->toIso8601String(),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('motif_derogation');
    }

    public function test_entry_out_of_slot_with_motif_sets_derogation(): void
    {
        $admin = $this->admin();
        $camion = $this->approvedCamion();
        $rdvId = RdvId::for($camion, $camion->demande);

        $this->withHeader('Authorization', 'Bearer '.$this->token($admin))
            ->postJson("/api/v1/passages/{$rdvId}/events", [
                'type' => 'entry',
                'occurred_at' => now()->setTime(12, 0)->toIso8601String(),
                'motif_derogation' => 'Retard exceptionnel validé par superviseur',
            ])
            ->assertCreated()
            ->assertJsonPath('data.last_event.is_derogation', true);

        $this->assertDatabaseHas('passage_events', [
            'demande_camion_id' => $camion->id,
            'type' => 'entry',
            'is_derogation' => true,
        ]);
    }

    public function test_invalid_transition_is_rejected(): void
    {
        $admin = $this->admin();
        $camion = $this->approvedCamion();
        $rdvId = RdvId::for($camion, $camion->demande);

        $this->withHeader('Authorization', 'Bearer '.$this->token($admin))
            ->postJson("/api/v1/passages/{$rdvId}/events", ['type' => 'exit'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');
    }

    public function test_full_passage_flow_entry_yard_exit(): void
    {
        $admin = $this->admin();
        $camion = $this->approvedCamion();
        $rdvId = RdvId::for($camion, $camion->demande);
        $auth = ['Authorization' => 'Bearer '.$this->token($admin)];

        $this->withHeaders($auth)->postJson("/api/v1/passages/{$rdvId}/events", ['type' => 'entry', 'occurred_at' => now()->setTime(8, 10)->toIso8601String()])->assertCreated();
        $this->withHeaders($auth)->postJson("/api/v1/passages/{$rdvId}/events", ['type' => 'yard', 'occurred_at' => now()->setTime(8, 30)->toIso8601String()])->assertCreated();
        $this->withHeaders($auth)->postJson("/api/v1/passages/{$rdvId}/events", ['type' => 'exit', 'occurred_at' => now()->setTime(9, 0)->toIso8601String()])
            ->assertCreated()
            ->assertJsonPath('data.status', 'closed');

        $camion->refresh();
        $this->assertNotNull($camion->entered_at);
        $this->assertNotNull($camion->yard_at);
        $this->assertNotNull($camion->exited_at);
        $this->assertSame('closed', $camion->passage_status);
        $this->assertDatabaseCount('passage_events', 3);
    }

    public function test_duplicate_yard_is_idempotent(): void
    {
        $admin = $this->admin();
        $camion = $this->approvedCamion();
        $rdvId = RdvId::for($camion, $camion->demande);
        $auth = ['Authorization' => 'Bearer '.$this->token($admin)];

        $this->withHeaders($auth)->postJson("/api/v1/passages/{$rdvId}/events", ['type' => 'entry', 'occurred_at' => now()->setTime(8, 10)->toIso8601String()])->assertCreated();
        $this->withHeaders($auth)->postJson("/api/v1/passages/{$rdvId}/events", ['type' => 'yard', 'occurred_at' => now()->setTime(8, 30)->toIso8601String()])
            ->assertCreated()
            ->assertJsonPath('data.status', 'in_yard')
            ->assertJsonPath('data.last_event.type', 'yard');

        $yardAt = $camion->fresh()->yard_at?->toIso8601String();

        $this->withHeaders($auth)->postJson("/api/v1/passages/{$rdvId}/events", ['type' => 'yard', 'occurred_at' => now()->setTime(8, 45)->toIso8601String()])
            ->assertOk()
            ->assertJsonPath('data.status', 'in_yard')
            ->assertJsonPath('data.last_event.type', 'yard')
            ->assertJsonPath('data.yard_at', $yardAt);

        $this->assertDatabaseCount('passage_events', 2);
        $this->assertSame('in_yard', $camion->fresh()->passage_status);
    }

    public function test_events_endpoint_requires_mobile_auth(): void
    {
        $camion = $this->approvedCamion();
        $rdvId = RdvId::for($camion, $camion->demande);

        $this->postJson("/api/v1/passages/{$rdvId}/events", ['type' => 'entry'])->assertStatus(401);
    }

    public function test_duplicate_entry_is_idempotent(): void
    {
        $admin = $this->admin();
        $camion = $this->approvedCamion();
        $rdvId = RdvId::for($camion, $camion->demande);
        $auth = ['Authorization' => 'Bearer '.$this->token($admin)];

        $first = $this->withHeaders($auth)->postJson("/api/v1/passages/{$rdvId}/events", [
            'type' => 'entry',
            'occurred_at' => now()->setTime(8, 30)->toIso8601String(),
        ])->assertCreated()->json('data');

        $this->withHeaders($auth)->postJson("/api/v1/passages/{$rdvId}/events", [
            'type' => 'entry',
            'occurred_at' => now()->setTime(9, 15)->toIso8601String(),
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'in_terminal')
            ->assertJsonPath('data.rdv_id', $first['rdv_id'])
            ->assertJsonPath('data.demande_reference', $first['demande_reference'])
            ->assertJsonPath('data.last_event.hash', $first['last_event']['hash']);

        $this->assertDatabaseCount('passage_events', 1);
        $this->assertSame($first['entered_at'], $camion->fresh()->entered_at?->toIso8601String());
    }

    public function test_duplicate_entry_out_of_slot_does_not_require_derogation_twice(): void
    {
        $admin = $this->admin();
        $camion = $this->approvedCamion();
        $rdvId = RdvId::for($camion, $camion->demande);
        $auth = ['Authorization' => 'Bearer '.$this->token($admin)];
        $occurredAt = now()->setTime(12, 0)->toIso8601String();

        $this->withHeaders($auth)->postJson("/api/v1/passages/{$rdvId}/events", [
            'type' => 'entry',
            'occurred_at' => $occurredAt,
            'motif_derogation' => 'Retard exceptionnel validé par superviseur',
        ])->assertCreated()->assertJsonPath('data.last_event.is_derogation', true);

        $this->withHeaders($auth)->postJson("/api/v1/passages/{$rdvId}/events", [
            'type' => 'entry',
            'occurred_at' => $occurredAt,
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'in_terminal')
            ->assertJsonPath('data.last_event.is_derogation', true);

        $this->assertDatabaseCount('passage_events', 1);
    }

    public function test_entry_after_yard_is_still_rejected(): void
    {
        $admin = $this->admin();
        $camion = $this->approvedCamion();
        $rdvId = RdvId::for($camion, $camion->demande);
        $auth = ['Authorization' => 'Bearer '.$this->token($admin)];

        $this->withHeaders($auth)->postJson("/api/v1/passages/{$rdvId}/events", ['type' => 'entry'])->assertCreated();
        $this->withHeaders($auth)->postJson("/api/v1/passages/{$rdvId}/events", ['type' => 'yard'])->assertCreated();

        $this->withHeaders($auth)->postJson("/api/v1/passages/{$rdvId}/events", ['type' => 'entry'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');

        $this->assertDatabaseCount('passage_events', 2);
    }
}

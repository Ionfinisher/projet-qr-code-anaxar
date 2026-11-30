<?php

namespace Tests\Feature\Api;

use App\Models\Creneau;
use App\Models\DemandeCamion;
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

    public function test_events_endpoint_requires_mobile_auth(): void
    {
        $camion = $this->approvedCamion();
        $rdvId = RdvId::for($camion, $camion->demande);

        $this->postJson("/api/v1/passages/{$rdvId}/events", ['type' => 'entry'])->assertStatus(401);
    }
}

<?php

namespace Tests\Feature\Api;

use App\Models\Creneau;
use App\Models\DemandeCamion;
use App\Models\DemandeRdv;
use App\Models\PassageEvent;
use App\Models\Terminal;
use App\Models\User;
use App\Services\PassageService;
use App\Support\RdvId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MobileRdvSupervisionJournalApiTest extends TestCase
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

    private function makeApprovedCamion(string $date = null, string $status = 'expected', string $terminalCode = 'LCT', string $start = '08:00', string $end = '10:00'): array
    {
        $terminal = Terminal::query()->firstOrCreate(
            ['code' => $terminalCode],
            ['label' => $terminalCode.' Terminal', 'short' => $terminalCode, 'statut' => 'active']
        );
        $date = $date ?? now()->addDays(random_int(2, 500))->toDateString();
        $creneau = Creneau::factory()->create([
            'terminal_id' => $terminal->id,
            'date' => $date,
            'start' => $start,
            'end' => $end,
        ]);
        $demande = DemandeRdv::factory()->approved()->create([
            'creneau_id' => $creneau->id,
            'terminal' => $terminalCode,
        ]);
        $camion = DemandeCamion::factory()->forDemande($demande, 1)->create();
        $camion->forceFill([
            'rdv_hash' => substr(RdvId::for($camion, $demande), strlen(RdvId::PREFIX)),
            'passage_status' => $status,
        ])->save();

        return [$demande, $camion->fresh(['demande.creneau'])];
    }

    public function test_rdv_endpoint_returns_list_filters_and_meta_counts(): void
    {
        $admin = $this->admin();
        $date = '2027-01-10';
        $this->makeApprovedCamion($date, DemandeCamion::PASSAGE_EXPECTED, 'LCT', '08:00', '10:00');
        $this->makeApprovedCamion($date, DemandeCamion::PASSAGE_IN_TERMINAL, 'LCT', '10:00', '12:00');
        $this->makeApprovedCamion('2027-01-11', DemandeCamion::PASSAGE_EXPECTED, 'LCT', '08:00', '10:00');

        $response = $this->withHeader('Authorization', 'Bearer '.$this->token($admin))
            ->getJson('/api/v1/rdv?date='.$date.'&terminal=LCT');

        $response->assertOk()
            ->assertJsonPath('meta.counts.total', 2)
            ->assertJsonPath('meta.counts.expected', 1)
            ->assertJsonPath('meta.counts.in_terminal', 1)
            ->assertJsonCount(2, 'data');
    }

    public function test_supervision_endpoint_returns_kpis_and_integrity(): void
    {
        $admin = $this->admin();
        $date = '2027-02-10';
        [$demande, $camion] = $this->makeApprovedCamion($date, DemandeCamion::PASSAGE_EXPECTED, 'LCT');
        $service = app(PassageService::class);
        $rdvId = RdvId::for($camion, $demande);
        $service->recordEvent($rdvId, ['type' => 'entry', 'occurred_at' => $date.'T08:10:00+00:00'], $admin);
        $service->recordEvent($rdvId, ['type' => 'exit', 'occurred_at' => $date.'T09:10:00+00:00'], $admin);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->token($admin))
            ->getJson('/api/v1/supervision?date='.$date);

        $response->assertOk()
            ->assertJsonPath('data.entries_today', 1)
            ->assertJsonPath('data.exits_today', 1)
            ->assertJsonPath('data.exited', 1)
            ->assertJsonPath('meta.integrity.valid', true);
    }

    public function test_journal_endpoint_returns_cursor_and_integrity(): void
    {
        $admin = $this->admin();
        [$demande, $camion] = $this->makeApprovedCamion('2027-03-10', DemandeCamion::PASSAGE_EXPECTED, 'LCT');
        $service = app(PassageService::class);
        $rdvId = RdvId::for($camion, $demande);
        $service->recordEvent($rdvId, ['type' => 'entry', 'occurred_at' => '2027-03-10T08:10:00+00:00'], $admin);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->token($admin))
            ->getJson('/api/v1/journal?limit=10');

        $response->assertOk()
            ->assertJsonPath('meta.integrity.valid', true)
            ->assertJsonPath('data.0.type', 'entry')
            ->assertJsonPath('data.0.integrity', 'ok');
    }

    public function test_journal_endpoint_can_export_csv(): void
    {
        $admin = $this->admin();
        [$demande, $camion] = $this->makeApprovedCamion('2027-03-11', DemandeCamion::PASSAGE_EXPECTED, 'LCT');
        $service = app(PassageService::class);
        $rdvId = RdvId::for($camion, $demande);
        $service->recordEvent($rdvId, ['type' => 'entry', 'occurred_at' => '2027-03-11T08:10:00+00:00'], $admin);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->token($admin))
            ->get('/api/v1/journal?format=csv');

        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('content-type'));
        $this->assertStringContainsString('integrity_valid', $response->streamedContent());
        $this->assertStringContainsString('entry', $response->streamedContent());
    }

    public function test_rdv_supervision_journal_require_mobile_auth(): void
    {
        $this->getJson('/api/v1/rdv')->assertStatus(401);
        $this->getJson('/api/v1/supervision')->assertStatus(401);
        $this->getJson('/api/v1/journal')->assertStatus(401);
    }
}

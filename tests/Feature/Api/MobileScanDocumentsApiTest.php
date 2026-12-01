<?php

namespace Tests\Feature\Api;

use App\Models\Creneau;
use App\Models\DemandeCamion;
use App\Models\DemandeDocument;
use App\Models\DemandeRdv;
use App\Models\Terminal;
use App\Models\User;
use App\Services\ScopedDocumentScanService;
use App\Support\DemandeRdvPresenter;
use App\Support\Poste;
use App\Support\RdvId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MobileScanDocumentsApiTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = ['alg' => 'ES256', 'kid' => 'pf-2026'];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    private function userWithRole(string $role, ?Terminal $terminal = null): User
    {
        $user = User::factory()->create(['terminal_id' => $terminal?->id]);
        $user->assignRole(Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']));

        return $user;
    }

    private function authenticate(User $user): string
    {
        $token = $user->createToken('mobile-test', ['mobile.access'])->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token);

        return $token;
    }

    private function terminal(string $code): Terminal
    {
        // LCT est créé par la migration des créneaux : ne pas le dupliquer.
        return Terminal::firstOrCreate(
            ['code' => $code],
            ['label' => "Terminal {$code}", 'short' => $code, 'statut' => 'active']
        );
    }

    private function slot(string $terminalCode = 'LCT'): Creneau
    {
        return Creneau::firstOrCreate(
            [
                'terminal_id' => $this->terminal($terminalCode)->id,
                'date' => now()->format('Y-m-d'),
                'start' => '08:00',
            ],
            [
                'end' => '10:00',
                'capacity' => 40,
            ]
        );
    }

    private function demande(string $reference, string $terminal = 'LCT'): DemandeRdv
    {
        return DemandeRdv::factory()
            ->forUser(User::factory()->transporteur()->create())
            ->forCreneau($this->slot($terminal))
            ->create([
                'reference' => $reference,
                'terminal' => $terminal,
                'status' => DemandeRdv::STATUS_APPROVED,
                'decided_at' => now(),
            ]);
    }

    private function truck(DemandeRdv $demande): DemandeCamion
    {
        $camion = DemandeCamion::factory()->forDemande($demande, 1)->create();
        $camion->forceFill([
            'rdv_hash' => substr(RdvId::for($camion, $demande), strlen(RdvId::PREFIX)),
        ])->save();

        return $camion;
    }

    private function createSixDocuments(DemandeCamion $camion): void
    {
        foreach (DemandeRdv::DOC_TYPES as $type) {
            $path = "rendez-vous/{$camion->demande_rdv_id}/{$camion->id}/{$type}.pdf";
            Storage::disk('local')->put($path, 'contenu-'.$type);

            DemandeDocument::factory()->create([
                'demande_rdv_id' => $camion->demande_rdv_id,
                'demande_camion_id' => $camion->id,
                'type' => $type,
                'original_name' => strtoupper($type).'.pdf',
                'path' => $path,
                'mime' => 'application/pdf',
                'size' => strlen('contenu-'.$type),
                'sha256' => hash('sha256', 'contenu-'.$type),
                'statut' => DemandeDocument::STATUT_VALIDE,
                'validated_at' => now(),
            ]);
        }
    }

    private function qr(DemandeRdv $demande, DemandeCamion $camion): string
    {
        $demande->load('camions.documents');
        $camion->loadMissing('documents');

        return DemandeRdvPresenter::generateToken($demande, $camion);
    }

    private function scan(array $payload)
    {
        return $this->postJson(route('api.v1.scan.documents'), $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function content(int $documentId, array $payload)
    {
        return $this->postJson(route('api.v1.scan.documents.content', ['document' => $documentId]), $payload);
    }

    private function documentId(DemandeCamion $camion, string $type): int
    {
        return (int) $camion->documents()->where('type', $type)->value('id');
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * @return array<string, mixed>
     */
    private function claims(string $token): array
    {
        [, $payload] = explode('.', $token);

        return json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  callable(array<string, mixed>): void  $mutate
     */
    private function resign(string $token, callable $mutate): string
    {
        $claims = $this->claims($token);
        $mutate($claims);

        $header = self::base64UrlEncode((string) json_encode(self::HEADER, JSON_UNESCAPED_SLASHES));
        $payload = self::base64UrlEncode((string) json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return "{$header}.{$payload}.".self::base64UrlEncode(hash_hmac('sha256', "{$header}.{$payload}", (string) config('app.key'), true));
    }

    public function test_admin_gets_all_documents_without_poste_or_with_sup(): void
    {
        $this->authenticate($this->userWithRole(ScopedDocumentScanService::ROLE_ADMIN));
        $demande = $this->demande('DR-SDOC01');
        $camion = $this->truck($demande);
        $this->createSixDocuments($camion);
        $token = $this->qr($demande, $camion);

        foreach ([[], ['poste' => Poste::SUP], ['poste' => 'SUP']] as $payload) {
            $this->scan(array_merge(['token' => $token], $payload))
                ->assertOk()
                ->assertJsonCount(6, 'documents')
                ->assertJsonCount(6, 'checks')
                ->assertJsonPath('rdv_id', RdvId::for($camion, $demande));
        }
    }

    public function test_admin_can_filter_by_poste_number_or_key(): void
    {
        $this->authenticate($this->userWithRole(ScopedDocumentScanService::ROLE_ADMIN));
        $demande = $this->demande('DR-SDOC02');
        $camion = $this->truck($demande);
        $this->createSixDocuments($camion);
        $token = $this->qr($demande, $camion);

        foreach ([Poste::POSTE_GP, 'gp', 'TA'] as $poste) {
            $this->scan(['token' => $token, 'poste' => $poste])
                ->assertOk()
                ->assertJsonCount(1, 'documents')
                ->assertJsonCount(1, 'checks')
                ->assertJsonPath('documents.0.type', is_int($poste) || $poste === 'gp' ? 'gp' : 'ta');
        }
    }

    public function test_admin_terminal_can_scan_its_own_terminal(): void
    {
        $terminal = $this->terminal('LCT');
        $this->authenticate($this->userWithRole(ScopedDocumentScanService::ROLE_ADMIN_TERMINAL, $terminal));
        $demande = $this->demande('DR-SDOC03');
        $camion = $this->truck($demande);
        $this->createSixDocuments($camion);

        $this->scan(['token' => $this->qr($demande, $camion)])
            ->assertOk()
            ->assertJsonCount(6, 'documents')
            ->assertJsonPath('demande.terminal', 'LCT');
    }

    public function test_admin_terminal_is_denied_on_another_terminal(): void
    {
        $this->terminal('TGT');
        $this->authenticate($this->userWithRole(ScopedDocumentScanService::ROLE_ADMIN_TERMINAL, $this->terminal('TGT')));
        $demande = $this->demande('DR-SDOC04', 'LCT');
        $camion = $this->truck($demande);
        $this->createSixDocuments($camion);

        $this->scan(['token' => $this->qr($demande, $camion)])
            ->assertStatus(403)
            ->assertJsonPath('message', 'Accès non autorisé à ce dossier.');
    }

    public function test_local_role_without_terminal_is_denied(): void
    {
        $this->authenticate($this->userWithRole(ScopedDocumentScanService::ROLE_ADMIN_TERMINAL));
        $demande = $this->demande('DR-SDOC05');
        $camion = $this->truck($demande);
        $this->createSixDocuments($camion);

        $this->scan(['token' => $this->qr($demande, $camion)])->assertStatus(403);
    }

    public function test_guerite_sees_only_the_document_of_its_poste(): void
    {
        $this->authenticate($this->userWithRole(
            ScopedDocumentScanService::ROLE_GUERITE,
            $this->terminal('LCT')
        ));
        $demande = $this->demande('DR-SDOC06');
        $camion = $this->truck($demande);
        $this->createSixDocuments($camion);
        $documents = $camion->documents()->get()->keyBy('type');
        $documents['gp']->forceFill(['check_result' => DemandeDocument::CHECK_PASSE])->save();

        $response = $this->scan(['token' => $this->qr($demande, $camion), 'poste' => Poste::POSTE_GP])
            ->assertOk()
            ->assertJsonCount(1, 'documents')
            ->assertJsonCount(1, 'checks')
            ->assertJsonPath('documents.0.poste', Poste::POSTE_GP)
            ->assertJsonPath('documents.0.type', 'gp')
            ->assertJsonPath('checks.gp.result', DemandeDocument::CHECK_PASSE)
            ->assertJsonPath('rdv_id', RdvId::for($camion, $demande));

        $this->assertArrayNotHasKey('bc', $response->json('checks'));
    }

    public function test_guerite_must_provide_a_poste(): void
    {
        $this->authenticate($this->userWithRole(
            ScopedDocumentScanService::ROLE_GUERITE,
            $this->terminal('LCT')
        ));
        $demande = $this->demande('DR-SDOC07');
        $camion = $this->truck($demande);
        $this->createSixDocuments($camion);

        $this->scan(['token' => $this->qr($demande, $camion)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('poste');
    }

    public function test_guerite_cannot_use_sup_without_supervision_permission(): void
    {
        $this->authenticate($this->userWithRole(
            ScopedDocumentScanService::ROLE_GUERITE,
            $this->terminal('LCT')
        ));
        $demande = $this->demande('DR-SDOC08');
        $camion = $this->truck($demande);
        $this->createSixDocuments($camion);

        $this->scan(['token' => $this->qr($demande, $camion), 'poste' => Poste::SUP])
            ->assertStatus(403)
            ->assertJsonPath('message', 'Accès non autorisé à ce poste.');
    }

    public function test_guerite_supervisor_can_read_all_documents(): void
    {
        $user = $this->userWithRole(ScopedDocumentScanService::ROLE_GUERITE, $this->terminal('LCT'));
        $user->givePermissionTo(Permission::firstOrCreate([
            'name' => ScopedDocumentScanService::PERMISSION_SUPERVISION,
            'guard_name' => 'web',
        ]));
        $this->authenticate($user);
        $demande = $this->demande('DR-SDOC09');
        $camion = $this->truck($demande);
        $this->createSixDocuments($camion);

        $this->scan(['token' => $this->qr($demande, $camion), 'poste' => 'sup'])
            ->assertOk()
            ->assertJsonCount(6, 'documents')
            ->assertJsonCount(6, 'checks');
    }

    public function test_guerite_is_denied_on_another_terminal(): void
    {
        $this->authenticate($this->userWithRole(
            ScopedDocumentScanService::ROLE_GUERITE,
            $this->terminal('TGT')
        ));
        $demande = $this->demande('DR-SDOC10', 'LCT');
        $camion = $this->truck($demande);
        $this->createSixDocuments($camion);

        $this->scan(['token' => $this->qr($demande, $camion), 'poste' => Poste::POSTE_BC])
            ->assertStatus(403);
    }

    public function test_unauthorized_roles_cannot_call_the_endpoint(): void
    {
        foreach ([User::factory()->transporteur()->create(), User::factory()->create()] as $user) {
            $this->authenticate($user);
            $this->scan(['token' => 'abc.def.ghi'])->assertStatus(403);
        }
    }

    public function test_tampered_document_hash_is_rejected_even_for_another_poste(): void
    {
        $this->authenticate($this->userWithRole(
            ScopedDocumentScanService::ROLE_GUERITE,
            $this->terminal('LCT')
        ));
        $demande = $this->demande('DR-SDOC11');
        $camion = $this->truck($demande);
        $this->createSixDocuments($camion);
        $token = $this->qr($demande, $camion);

        $tampered = $this->resign($token, function (array &$claims): void {
            $claims['dh'][5] = str_repeat('0', 8);
        });

        $this->scan(['token' => $tampered, 'poste' => Poste::POSTE_BC])
            ->assertStatus(400)
            ->assertJsonPath('reason', 'mismatch');
    }

    public function test_invalid_poste_and_token_are_rejected(): void
    {
        $this->authenticate($this->userWithRole(ScopedDocumentScanService::ROLE_ADMIN));

        foreach ([0, 7, '', '1.5', true, ['bc']] as $poste) {
            $this->scan(['token' => 'abc.def.ghi', 'poste' => $poste])
                ->assertStatus(422)
                ->assertJsonValidationErrors('poste');
        }

        $this->scan([])->assertStatus(422)->assertJsonValidationErrors('token');
    }

    public function test_admin_can_read_an_allowed_document_content(): void
    {
        $this->authenticate($this->userWithRole(ScopedDocumentScanService::ROLE_ADMIN));
        $demande = $this->demande('DR-SDOC12');
        $camion = $this->truck($demande);
        $this->createSixDocuments($camion);

        $response = $this->content($this->documentId($camion, 'gp'), ['token' => $this->qr($demande, $camion)])
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->assertStringContainsString('contenu-gp', $response->streamedContent());
    }

    public function test_guerite_can_read_only_the_document_of_its_poste(): void
    {
        $this->authenticate($this->userWithRole(
            ScopedDocumentScanService::ROLE_GUERITE,
            $this->terminal('LCT')
        ));
        $demande = $this->demande('DR-SDOC13');
        $camion = $this->truck($demande);
        $this->createSixDocuments($camion);
        $token = $this->qr($demande, $camion);

        $response = $this->content($this->documentId($camion, 'gp'), ['token' => $token, 'poste' => Poste::POSTE_GP])
            ->assertOk();

        $this->assertStringContainsString('contenu-gp', $response->streamedContent());

        $this->content($this->documentId($camion, 'bc'), ['token' => $token, 'poste' => Poste::POSTE_GP])
            ->assertStatus(403)
            ->assertJsonPath('message', 'Accès non autorisé à ce dossier.');
    }

    public function test_content_is_denied_on_another_terminal_or_with_sup_without_permission(): void
    {
        $this->terminal('TGT');
        $this->authenticate($this->userWithRole(ScopedDocumentScanService::ROLE_ADMIN_TERMINAL, $this->terminal('TGT')));
        $demande = $this->demande('DR-SDOC14', 'LCT');
        $camion = $this->truck($demande);
        $this->createSixDocuments($camion);

        $this->content($this->documentId($camion, 'bc'), ['token' => $this->qr($demande, $camion)])
            ->assertStatus(403);

        $this->authenticate($this->userWithRole(
            ScopedDocumentScanService::ROLE_GUERITE,
            $this->terminal('LCT')
        ));
        $localDemande = $this->demande('DR-SDOC15');
        $localCamion = $this->truck($localDemande);
        $this->createSixDocuments($localCamion);

        $this->content(
            $this->documentId($localCamion, 'gp'),
            ['token' => $this->qr($localDemande, $localCamion), 'poste' => Poste::SUP]
        )->assertStatus(403);
    }

    public function test_unknown_document_and_missing_file_are_not_served(): void
    {
        $this->authenticate($this->userWithRole(ScopedDocumentScanService::ROLE_ADMIN));
        $demande = $this->demande('DR-SDOC16');
        $camion = $this->truck($demande);
        $this->createSixDocuments($camion);
        $token = $this->qr($demande, $camion);

        $this->content(999999, ['token' => $token])->assertStatus(403);

        $document = $camion->documents()->where('type', 'gp')->firstOrFail();
        Storage::disk('local')->delete($document->path);

        $this->content((int) $document->id, ['token' => $token])->assertStatus(404);
    }

    public function test_unsupported_mime_is_not_served(): void
    {
        $this->authenticate($this->userWithRole(ScopedDocumentScanService::ROLE_ADMIN));
        $demande = $this->demande('DR-SDOC17');
        $camion = $this->truck($demande);
        $this->createSixDocuments($camion);

        $document = $camion->documents()->where('type', 'gp')->firstOrFail();
        $path = "rendez-vous/{$camion->demande_rdv_id}/{$camion->id}/gp.txt";
        Storage::disk('local')->put($path, 'contenu-gp');
        $document->forceFill([
            'path' => $path,
            'mime' => 'text/plain',
            'original_name' => 'GP.txt',
        ])->save();

        $this->content((int) $document->id, ['token' => $this->qr($demande, $camion)])
            ->assertStatus(415);
    }

    public function test_tampered_qr_is_rejected_before_serving_content(): void
    {
        $this->authenticate($this->userWithRole(ScopedDocumentScanService::ROLE_ADMIN));
        $demande = $this->demande('DR-SDOC18');
        $camion = $this->truck($demande);
        $this->createSixDocuments($camion);
        $tampered = $this->resign($this->qr($demande, $camion), function (array &$claims): void {
            $claims['dh'][0] = str_repeat('0', 8);
        });

        $this->content($this->documentId($camion, 'bc'), ['token' => $tampered])
            ->assertStatus(400)
            ->assertJsonPath('reason', 'mismatch');
    }

    public function test_unauthenticated_and_invalid_document_id_are_rejected(): void
    {
        $this->content(1, ['token' => 'abc.def.ghi'])->assertStatus(401);

        $this->authenticate($this->userWithRole(ScopedDocumentScanService::ROLE_ADMIN));
        $demande = $this->demande('DR-SDOC19');
        $camion = $this->truck($demande);
        $this->createSixDocuments($camion);

        $this->content(0, ['token' => $this->qr($demande, $camion)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('document_id');
    }
}

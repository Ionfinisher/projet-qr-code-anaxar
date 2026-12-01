<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Support\Poste;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Restreint le dossier issu d'un QR aux documents autorisés pour le scanneur.
 * Le QR est toujours vérifié intégralement avant tout filtrage.
 */
final class ScopedDocumentScanService
{
    public const ROLE_ADMIN = 'admin';

    public const ROLE_ADMIN_TERMINAL = 'admin_terminal';

    public const ROLE_GUERITE = 'guerite';

    public const PERMISSION_SUPERVISION = 'guerite.supervision';

    private const DENIED = 'Accès non autorisé à ce dossier.';

    public function __construct(private readonly QrScanService $scan) {}

    /**
     * @return array<string, mixed>
     */
    public function dossier(string $token, User $user, int|string|null $scope): array
    {
        $dossier = $this->scan->dossier($token);

        $this->assertTerminalAllowed($dossier, $user);
        $this->assertScopeAllowed($user, $scope);

        return $this->filter($dossier, $this->posteFor($scope));
    }

    /**
     * Vérifie que le document demandé fait partie des documents autorisés du dossier.
     *
     * @param  array<string, mixed>  $dossier
     */
    public function assertDocumentAllowed(array $dossier, int $documentId): void
    {
        foreach ($dossier['documents'] ?? [] as $document) {
            if (is_array($document) && ($document['id'] ?? null) === $documentId) {
                return;
            }
        }

        throw new AccessDeniedHttpException(self::DENIED);
    }

    /**
     * @param  array<string, mixed>  $dossier
     */
    private function assertTerminalAllowed(array $dossier, User $user): void
    {
        // Seul l'administrateur système est global : les rôles locaux sont
        // rattachés à un terminal et ne peuvent pas lire les autres.
        if ($user->hasRole(self::ROLE_ADMIN)) {
            return;
        }

        $userTerminal = strtoupper((string) $user->terminal?->code);
        $dossierTerminal = strtoupper((string) ($dossier['demande']['terminal'] ?? ''));

        if ($userTerminal === '' || $dossierTerminal === '' || $userTerminal !== $dossierTerminal) {
            throw new AccessDeniedHttpException(self::DENIED);
        }
    }

    private function assertScopeAllowed(User $user, int|string|null $scope): void
    {
        if ($scope !== Poste::SUP) {
            return;
        }

        // 'sup' expose les six documents : réservé aux rôles de supervision.
        if (! $user->hasRole(self::ROLE_ADMIN)
            && ! $user->hasRole(self::ROLE_ADMIN_TERMINAL)
            && ! $user->can(self::PERMISSION_SUPERVISION)) {
            throw new AccessDeniedHttpException('Accès non autorisé à ce poste.');
        }
    }

    private function posteFor(int|string|null $scope): ?int
    {
        if ($scope === null || $scope === Poste::SUP) {
            return null;
        }

        return is_int($scope) ? $scope : Poste::normalize($scope);
    }

    /**
     * @param  array<string, mixed>  $dossier
     * @return array<string, mixed>
     */
    private function filter(array $dossier, ?int $poste): array
    {
        if ($poste === null) {
            return $dossier;
        }

        $dossier['documents'] = array_values(array_filter(
            $dossier['documents'],
            static fn (array $document): bool => ($document['poste'] ?? null) === $poste
        ));

        $dossier['checks'] = array_filter(
            $dossier['checks'],
            static fn (mixed $check, string $type): bool => Poste::posteFor($type) === $poste,
            ARRAY_FILTER_USE_BOTH
        );

        return $dossier;
    }
}

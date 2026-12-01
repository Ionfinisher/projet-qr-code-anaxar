<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\MobileAccessToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureMobileAccess
{
    /**
     * Sans paramètre, conserve l'accès historique admin / admin_terminal.
     * Les paramètres permettent à une route précise d'élargir les rôles autorisés.
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user instanceof User
            || ! $this->hasAllowedRole($user, $roles)
            || ! $user->isActive()
            || ! $user->isApproved()
            || $user->must_change_password
            || ! $user->tokenCan(MobileAccessToken::ABILITY)) {
            abort(403, 'Accès non autorisé.');
        }

        return $next($request);
    }

    /**
     * @param  array<int, string>  $roles
     */
    private function hasAllowedRole(User $user, array $roles): bool
    {
        return $roles === [] ? $user->isAdmin() : $user->hasAnyRole($roles);
    }
}

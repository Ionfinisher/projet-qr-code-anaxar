<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Providers\RouteServiceProvider;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class PasswordController extends Controller
{
    /**
     * Update the user's password.
     */
    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        $user = $request->user();
        $updates = [
            'password' => Hash::make($validated['password']),
            'must_change_password' => false,
        ];

        // Pour un sous-utilisateur créé par un admin (created_by non nul), pas besoin de vérifier les emails
        if ($user->created_by !== null && $user->email_verified_at === null) {
            $updates['email_verified_at'] = now();
        }

        $user->update($updates);

        $destination = $user->isTerminalAdmin()
            ? route('admin.demandes.index')
            : ($user->isAdmin() ? route('admin.dashboard') : RouteServiceProvider::HOME);

        return redirect()->intended($destination)->with('success', 'Mot de passe mis à jour avec succès.');
    }
}

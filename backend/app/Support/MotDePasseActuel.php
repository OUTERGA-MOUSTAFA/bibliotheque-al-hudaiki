<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

// Vérifie le mot de passe actuel avant une action sensible (changer l'e-mail ou le mot de passe, supprimer
// le compte, gérer la double authentification).
// Quelqu'un qui a volé une session ouverte pouvait essayer des mots de passe au rythme de la limite générale
// de l'API (120 par minute) : ici, 5 mots de passe faux par compte, puis 15 minutes d'attente.
class MotDePasseActuel
{
    public const ESSAIS_MAX = 5;
    public const BLOCAGE_SECONDES = 900;

    public static function verifier(User $user, mixed $motDePasse, string $champ = 'current_password'): void
    {
        $cle = "mot-de-passe-actuel:{$user->id}";

        if (RateLimiter::tooManyAttempts($cle, self::ESSAIS_MAX)) {
            throw ValidationException::withMessages([
                $champ => [__('Trop de mots de passe incorrects. Réessayez dans :minutes minutes.', [
                    'minutes' => (int) ceil(RateLimiter::availableIn($cle) / 60),
                ])],
            ])->status(429);
        }

        if (! is_string($motDePasse) || $motDePasse === '' || ! Hash::check($motDePasse, $user->password)) {
            RateLimiter::hit($cle, self::BLOCAGE_SECONDES);
            throw ValidationException::withMessages([
                $champ => [__('Le mot de passe actuel est incorrect.')],
            ]);
        }

        RateLimiter::clear($cle);
    }
}

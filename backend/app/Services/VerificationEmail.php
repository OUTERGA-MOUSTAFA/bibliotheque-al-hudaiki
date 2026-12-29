<?php

namespace App\Services;

use App\Console\Commands\SendTestMail;
use App\Mail\EmailCodeMail;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

// Preuve que l'adresse e-mail appartient bien au titulaire du compte : un code à 6 chiffres est envoyé
//  - à l'inscription (l'adresse du compte n'est « vérifiée » qu'après le code) ;
//  - à un changement d'adresse (la nouvelle adresse ne remplace l'ancienne qu'après le code).
// Sans cela, quelqu'un pouvait s'inscrire avec l'adresse d'un autre et récupérer (export Loi 09-08)
// ou effacer les messages de contact envoyés par cette personne.
//
// Le code n'est jamais stocké en clair (hash), vaut 15 minutes, 5 essais au plus.
// Limites d'envoi PAR COMPTE, quel que soit le chemin (inscription, changement d'adresse, « renvoyer ») :
// un e-mail par minute et 8 par 24 heures. Sinon, un compte pouvait faire partir un e-mail vers n'importe
// quelle adresse à chaque PUT /profile (jusqu'à 120 par minute), et chaque envoi redonnait 5 essais.
class VerificationEmail
{
    public const CODE_VALIDE_MINUTES = 15;
    public const ESSAIS_MAX = 5;
    public const DELAI_RENVOI_SECONDES = 60;
    public const ENVOIS_PAR_JOUR = 8;

    public const INSCRIPTION = 'inscription';
    public const CHANGEMENT = 'changement';

    private static function cle(User $user): string
    {
        return "email-code:{$user->id}";
    }

    // Demande en cours : ['email' => …, 'but' => …] ou null
    public function enCours(User $user): ?array
    {
        $etat = Cache::get(self::cle($user));

        return is_array($etat) ? ['email' => $etat['email'], 'but' => $etat['but']] : null;
    }

    // Adresse en attente de confirmation (changement d'e-mail), sinon null
    public function emailEnAttente(User $user): ?string
    {
        $etat = $this->enCours($user);

        return $etat && $etat['but'] === self::CHANGEMENT ? $etat['email'] : null;
    }

    // Envoie un nouveau code à $email. false si l'e-mail n'a pas pu partir.
    // 429 (sans rien envoyer ni changer le code en cours) si le compte doit attendre.
    public function envoyer(User $user, string $email, string $but): bool
    {
        $minute = "email-code-minute:{$user->id}";
        $jour = "email-code-jour:{$user->id}";
        if (RateLimiter::tooManyAttempts($minute, 1)) {
            abort(429, __('Patientez :seconds secondes avant de demander un nouveau code.', ['seconds' => RateLimiter::availableIn($minute)]));
        }
        if (RateLimiter::tooManyAttempts($jour, self::ENVOIS_PAR_JOUR)) {
            abort(429, __('Trop de codes envoyés aujourd\'hui. Réessayez demain.'));
        }
        RateLimiter::hit($minute, self::DELAI_RENVOI_SECONDES);
        RateLimiter::hit($jour, 86400);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        Cache::put(self::cle($user), [
            'email' => $email,
            'but' => $but,
            'hash' => Hash::make($code),
            'essais' => 0,
            'envoye_le' => now()->getTimestamp(),
        ], now()->addMinutes(self::CODE_VALIDE_MINUTES));

        try {
            Mail::to($email)->locale($user->preferredLocale())->send(new EmailCodeMail($user, $code, $but));
            return true;
        } catch (\Throwable $e) {
            Log::error('Envoi du code de confirmation d\'e-mail échoué', [
                'user' => $user->id,
                'error' => $e->getMessage(),
                'conseil' => SendTestMail::conseil($e->getMessage()),
            ]);
            return false;
        }
    }

    /**
     * Vérifie le code. Résultat : 'ok', 'aucun' (rien à confirmer ou code expiré), 'trop_essais', 'faux',
     * ou 'deja_pris' (la nouvelle adresse a été prise par un autre compte entre-temps).
     * Verrou : deux envois simultanés du même code ne comptent pas deux fois.
     */
    public function verifier(User $user, string $code): string
    {
        return Cache::lock(self::cle($user) . ':verrou', 10)->block(5, function () use ($user, $code) {
            $etat = Cache::get(self::cle($user));
            if (! is_array($etat)) {
                return 'aucun';
            }
            if ($etat['essais'] >= self::ESSAIS_MAX) {
                return 'trop_essais';
            }

            if (! Hash::check(trim($code), $etat['hash'])) {
                $etat['essais']++;
                // Même expiration qu'avant : un essai faux ne prolonge pas la validité du code
                $restant = self::CODE_VALIDE_MINUTES * 60 - (now()->getTimestamp() - (int) $etat['envoye_le']);
                Cache::put(self::cle($user), $etat, now()->addSeconds(max(1, $restant)));
                return $etat['essais'] >= self::ESSAIS_MAX ? 'trop_essais' : 'faux';
            }

            $resultat = DB::transaction(function () use ($user, $etat) {
                $user = User::lockForUpdate()->findOrFail($user->id);
                if ($etat['but'] === self::CHANGEMENT) {
                    $prise = User::whereRaw('LOWER(email) = ?', [strtolower($etat['email'])])->where('id', '!=', $user->id)->exists();
                    if ($prise) {
                        return 'deja_pris';
                    }
                    $user->email = $etat['email'];
                }
                $user->email_verified_at = now();
                $user->save();

                return 'ok';
            });

            Cache::forget(self::cle($user));

            return $resultat;
        });
    }

    public function essaisRestants(User $user): int
    {
        $etat = Cache::get(self::cle($user));

        return is_array($etat) ? max(0, self::ESSAIS_MAX - (int) $etat['essais']) : 0;
    }

    public function annuler(User $user): void
    {
        Cache::forget(self::cle($user));
    }
}

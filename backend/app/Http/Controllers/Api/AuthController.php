<?php

namespace App\Http\Controllers\Api;

use App\Models\ContactRequest;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;

class AuthController extends Controller
{
    // Tentatives de connexion ratées autorisées par compte avant blocage temporaire
    private const ESSAIS_PAR_COMPTE = 10;
    private const BLOCAGE_SECONDES = 900; // 15 minutes

    // Essais de code de double authentification autorisés pour une même connexion
    private const ESSAIS_2FA = 5;

    // E-mails stockés en minuscules : sans cette étape, « Sara@x.ma » passait la règle unique
    // puis heurtait l'index de la base (erreur 500 au lieu d'un message clair)
    private function normaliserEmail(Request $request): void
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => strtolower(trim($request->input('email')))]);
        }
    }

    public function register(Request $request)
    {
        $this->normaliserEmail($request);

        // 🛡️ Validation stricte (XSS / Injection)
        $validated = $request->validate([
            'nom' => 'required|string|max:255',
            'prenom' => 'required|string|max:255',
            // E-mail : « bail » + max:254 AVANT « email » partout : la vérification RFC (egulias) coûte cher sur une
            // très longue adresse, une adresse trop longue est donc refusée tout de suite (RFC 5321 : 254 au plus)
            'email' => 'bail|required|string|max:254|email|unique:users,email',
            'password' => ['required', 'string', 'confirmed', PasswordRule::defaults()],
            'date_naissance' => 'required|date|before:today',
            'adresse' => 'nullable|string|max:500',
            'telephone' => 'required|string|max:20',
            'etablissement' => 'nullable|string|max:255',
            // Loi 09-08 : consentement explicite obligatoire
            'consentement' => 'accepted',
            // CIN / Massar : seulement si la fonctionnalité est activée (config/features.php)
            ...(config('features.identite') ? [
                'cin' => 'nullable|string|unique:users,cin|max:20',
                'numero_massar' => 'nullable|string|unique:users,numero_massar|max:20',
            ] : []),
        ], [
            'consentement.accepted' => __('Vous devez accepter la politique de confidentialité (Loi 09-08).'),
        ]);

        unset($validated['consentement']);
        $validated['consentement_at'] = now();

        $age = Carbon::parse($validated['date_naissance'])->age;
        if (config('features.identite') && $age >= 18 && empty($validated['cin'])) {
            throw ValidationException::withMessages([
                'cin' => [__('Le CIN est requis pour les personnes majeures.')],
            ]);
        }

        $validated['email'] = strtolower($validated['email']);
        $validated['password'] = Hash::make($validated['password']);
        $validated['statut'] = 'actif';
        $validated['name'] = trim($validated['prenom'] . ' ' . $validated['nom']);

        $user = User::create($validated);
        $user->assignRole('lecteur');

        return response()->json($this->sessionPayload($user), 201);
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => 'bail|required|string|max:254|email',
            'password' => 'required|string',
        ]);

        // Limite par compte (en plus de la limite par IP de la route) : un attaquant qui change d'IP
        // ne peut pas essayer des milliers de mots de passe sur le même compte
        $cleEssais = 'login:' . sha1(strtolower($credentials['email']));
        if (RateLimiter::tooManyAttempts($cleEssais, self::ESSAIS_PAR_COMPTE)) {
            throw ValidationException::withMessages([
                'email' => [__('Trop de tentatives. Réessayez dans :minutes minutes.', [
                    'minutes' => (int) ceil(RateLimiter::availableIn($cleEssais) / 60),
                ])],
            ])->status(429);
        }

        $user = User::whereRaw('LOWER(email) = ?', [strtolower($credentials['email'])])->first();

        // Le hash est toujours vérifié, même sans compte : le temps de réponse ne révèle pas
        // si l'adresse est inscrite
        $hash = $user?->password ?? '$2y$12$v0hcoK9KN8m6M3KQh65iVOSDaai7B62AMDiBh0G3qTAYZXWOQcZLi';
        $motDePasseValide = Hash::check($credentials['password'], $hash);

        if (!$user || !$motDePasseValide) {
            RateLimiter::hit($cleEssais, self::BLOCAGE_SECONDES);
            // Message général : on ne dit pas si c'est l'e-mail ou le mot de passe qui est faux
            throw ValidationException::withMessages([
                'email' => [__('Les identifiants sont incorrects.')],
            ]);
        }

        RateLimiter::clear($cleEssais);

        if ($user->statut === 'archive') {
            throw ValidationException::withMessages([
                'email' => [__('Votre compte a été archivé.')],
            ]);
        }

        // 🔐 2FA active : pas de token tout de suite, on demande d'abord le code de l'application
        if ($user->hasEnabledTwoFactorAuthentication()) {
            $challenge = Str::random(64);
            Cache::put("2fa-challenge:{$challenge}", $user->id, now()->addMinutes(5));

            return response()->json([
                'two_factor' => true,
                'challenge' => $challenge,
            ]);
        }

        return response()->json($this->sessionPayload($user));
    }

    // Deuxième étape de connexion : code TOTP à 6 chiffres, ou un code de secours
    public function twoFactorChallenge(Request $request, TwoFactorAuthenticationProvider $provider)
    {
        $validated = $request->validate([
            'challenge' => 'required|string',
            'code' => 'nullable|string|required_without:recovery_code',
            'recovery_code' => 'nullable|string',
        ]);

        $cacheKey = "2fa-challenge:{$validated['challenge']}";
        $user = User::find(Cache::get($cacheKey));

        if (!$user || !$user->hasEnabledTwoFactorAuthentication()) {
            throw ValidationException::withMessages([
                'code' => [__('Session expirée. Reconnectez-vous.')],
            ]);
        }

        $valide = false;

        if (!empty($validated['code'])) {
            $valide = $provider->verify(decrypt($user->two_factor_secret), $validated['code']);
        } elseif (!empty($validated['recovery_code'])) {
            $code = collect($user->recoveryCodes())->first(
                fn($c) => hash_equals($c, trim($validated['recovery_code']))
            );
            if ($code) {
                $user->replaceRecoveryCode($code); // un code de secours ne sert qu'une fois
                $valide = true;
            }
        }

        if (!$valide) {
            // Au-delà de 5 codes faux, cette connexion est annulée : il faut repasser par le mot de passe
            $essais = Cache::increment("{$cacheKey}:essais");
            if ($essais >= self::ESSAIS_2FA) {
                Cache::forget($cacheKey);
                Cache::forget("{$cacheKey}:essais");
            }
            throw ValidationException::withMessages([
                'code' => [__('Code invalide.')],
            ]);
        }

        Cache::forget($cacheKey);
        Cache::forget("{$cacheKey}:essais");

        return response()->json($this->sessionPayload($user));
    }

    // Mot de passe oublié : envoie un lien de réinitialisation (valable 60 minutes)
    public function forgotPassword(Request $request)
    {
        $validated = $request->validate([
            'email' => 'bail|required|string|max:254|email',
            'locale' => 'nullable|in:fr,ar',
        ]);

        $user = User::whereRaw('LOWER(email) = ?', [strtolower($validated['email'])])->first();

        if ($user && $user->statut === 'actif') {
            // L'e-mail et le lien qu'il contient partent dans la langue de la demande
            $user->forceFill(['locale' => $validated['locale'] ?? app()->getLocale()])->saveQuietly();
            Password::sendResetLink(['email' => $user->email]);
        }

        // Réponse identique que le compte existe ou non : on ne révèle pas qui est inscrit
        return response()->json([
            'message' => __('Si un compte existe pour cette adresse, un lien de réinitialisation vient d\'être envoyé.'),
        ]);
    }

    public function resetPassword(Request $request)
    {
        $validated = $request->validate([
            'token' => 'required|string',
            'email' => 'bail|required|string|max:254|email',
            'password' => ['required', 'string', 'confirmed', PasswordRule::defaults()],
        ]);

        $user = User::whereRaw('LOWER(email) = ?', [strtolower($validated['email'])])->first();

        $status = Password::reset(
            [
                'email' => $user?->email ?? $validated['email'],
                'token' => $validated['token'],
                'password' => $validated['password'],
                'password_confirmation' => $request->input('password_confirmation'),
            ],
            function (User $user, string $password) {
                $user->forceFill(['password' => Hash::make($password)])->save();
                // Toutes les sessions ouvertes (éventuellement par un intrus) sont fermées
                $user->tokens()->delete();
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'email' => [__('Ce lien de réinitialisation est invalide ou a expiré. Demandez-en un nouveau.')],
            ]);
        }

        return response()->json(['message' => __('Mot de passe modifié. Vous pouvez vous connecter.')]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();
        return response()->json(['message' => __('Déconnecté')]);
    }

    public function me(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'user' => $user->load('photo'),
            'roles' => $user->getRoleNames(),
            'two_factor_enabled' => $user->hasEnabledTwoFactorAuthentication(),
        ]);
    }

    // Loi 09-08 — droit d'accès : toutes les données détenues sur le lecteur, en JSON
    public function exportData(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'genere_le' => now()->toIso8601String(),
            'profil' => $user->makeVisible(['cin', 'numero_massar'])->only([
                'nom', 'prenom', 'email', 'date_naissance', 'adresse', 'telephone',
                'cin', 'numero_massar', 'etablissement', 'statut', 'created_at', 'consentement_at',
            ]),
            'emprunts' => $user->loans()->with('book:id,titre')->get()
                ->map(fn($l) => [
                    'livre' => $l->book?->titre,
                    'date_pret' => $l->date_pret?->toDateString(),
                    'date_retour_prevue' => $l->date_retour_prevue?->toDateString(),
                    'date_retour_reelle' => $l->date_retour_reelle?->toDateString(),
                ]),
            'favoris' => $user->favorites()->with('book:id,titre')->get()->pluck('book.titre')->filter()->values(),
            'avis' => $user->reviews()->with('book:id,titre')->get()
                ->map(fn($r) => ['livre' => $r->book?->titre, 'note' => $r->note, 'commentaire' => $r->commentaire]),
            'messages_contact' => ContactRequest::where('email', $user->email)->get(['sujet', 'message', 'created_at']),
            'photo_profil' => $user->photo()->first()?->only(['type', 'avatar', 'url']),
            'demandes_emprunt' => $user->loanRequests()->with('book:id,titre')->get()
                ->map(fn($d) => ['livre' => $d->book?->titre, 'jours' => $d->borrow_days, 'statut' => $d->statut, 'date' => $d->created_at?->toIso8601String()]),
            // Conversation avec l'assistant IA (texte seulement : l'audio n'est jamais conservé)
            'assistant' => $user->aiConversation?->messages()->orderBy('id')->get(['role', 'content', 'vocal', 'created_at']) ?? [],
        ]);
    }

    // Loi 09-08 — droit à l'effacement : suppression définitive du compte
    public function deleteAccount(Request $request)
    {
        $request->validate(['password' => 'required|current_password:sanctum']);

        $user = $request->user();

        if ($user->hasRole('admin')) {
            abort(422, __("Un compte administrateur ne peut pas être supprimé depuis cet écran."));
        }

        if ($user->loans()->enCours()->exists()) {
            abort(422, __("Rendez d'abord vos livres en cours avant de supprimer votre compte."));
        }

        $user->tokens()->delete();
        ContactRequest::where('email', $user->email)->delete();
        $user->photo()->first()?->delete(); // libère aussi l'image sur Cloudinary (la cascade SQL ne le ferait pas)
        $user->delete(); // emprunts, favoris et avis supprimés en cascade

        return response()->noContent();
    }

    public function updateProfile(Request $request)
    {
        $user = $request->user();
        $this->normaliserEmail($request);

        $validated = $request->validate([
            'nom' => 'sometimes|required|string|max:255',
            'prenom' => 'sometimes|required|string|max:255',
            'email' => ['bail', 'sometimes', 'required', 'string', 'max:254', 'email', Rule::unique('users', 'email')->ignore($user->id)],
            'adresse' => 'nullable|string|max:500',
            'telephone' => 'sometimes|required|string|max:20',
            'etablissement' => 'nullable|string|max:255',
            // Changer de mot de passe ou d'e-mail demande le mot de passe actuel : sinon, quelqu'un qui
            // vole une session pourrait mettre son e-mail, puis « mot de passe oublié » → compte volé
            'current_password' => [
                Rule::requiredIf(fn () => $request->filled('password')
                    || ($request->filled('email') && $request->input('email') !== $user->email)),
                'nullable',
                'current_password:sanctum',
            ],
            'password' => ['sometimes', 'string', 'confirmed', PasswordRule::defaults()],
        ]);

        unset($validated['current_password']);
        if (isset($validated['password'])) {
            $validated['password'] = Hash::make($validated['password']);
        }

        $user->fill($validated);
        if ($user->isDirty(['nom', 'prenom'])) {
            $user->name = trim($user->prenom . ' ' . $user->nom);
        }
        $motDePasseChange = $user->isDirty('password');
        $user->save();

        // Nouveau mot de passe : les autres appareils connectés (peut-être un intrus) sont déconnectés
        if ($motDePasseChange) {
            $user->tokens()->where('id', '!=', $user->currentAccessToken()->id)->delete();
        }

        return response()->json([
            'user' => $user->fresh('photo'),
            'roles' => $user->getRoleNames(),
        ]);
    }

    // Réponse commune après inscription / connexion réussie
    private function sessionPayload(User $user): array
    {
        // Langue utilisée à la connexion / inscription : celle des futurs e-mails
        if ($user->locale !== app()->getLocale()) {
            $user->forceFill(['locale' => app()->getLocale()])->saveQuietly();
        }

        return [
            'user' => $user->load('photo')->only(['id', 'nom', 'prenom', 'email', 'statut', 'date_naissance', 'telephone', 'adresse', 'etablissement', 'photo']),
            'roles' => $user->getRoleNames(),
            'token' => $user->createToken('auth')->plainTextToken,
        ];
    }
}
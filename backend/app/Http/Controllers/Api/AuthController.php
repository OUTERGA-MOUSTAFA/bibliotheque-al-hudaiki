<?php

namespace App\Http\Controllers\Api;

use App\Models\ContactRequest;
use App\Models\User;
use App\Services\VerificationEmail;
use App\Support\MotDePasseActuel;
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

        // L'adresse n'est pas encore prouvée : un code lui est envoyé. Si l'envoi échoue, le compte est quand
        // même créé et le lecteur redemande un code depuis son espace.
        $user->forceFill(['locale' => app()->getLocale()])->saveQuietly(); // langue de l'e-mail
        $envoye = app(VerificationEmail::class)->envoyer($user, $user->email, VerificationEmail::INSCRIPTION);

        return response()->json($this->sessionPayload($user) + ['email_code_sent' => $envoye], 201);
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
            'pending_email' => app(VerificationEmail::class)->emailEnAttente($user),
            // Admin qui doit encore activer la 2FA : le frontend lui montre comment faire au lieu des pages admin
            'admin_two_factor_required' => $user->doubleAuthObligatoire() && ! $user->hasEnabledTwoFactorAuthentication(),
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
            // Messages envoyés depuis la page Contact avec cette adresse : seulement si elle est prouvée
            // (code reçu), sinon on montrerait les messages d'une autre personne
            'messages_contact' => $user->email_verified_at
                ? ContactRequest::where('email', $user->email)->get(['sujet', 'message', 'created_at'])
                : [],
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
        $user = $request->user();
        MotDePasseActuel::verifier($user, $request->input('password'), 'password');

        if ($user->hasRole('admin')) {
            abort(422, __("Un compte administrateur ne peut pas être supprimé depuis cet écran."));
        }

        if ($user->loans()->enCours()->exists()) {
            abort(422, __("Rendez d'abord vos livres en cours avant de supprimer votre compte."));
        }

        $user->tokens()->delete();
        // Messages de contact : seulement ceux d'une adresse prouvée (sinon ceux d'une autre personne)
        if ($user->email_verified_at) {
            ContactRequest::where('email', $user->email)->delete();
        }
        $user->delete(); // photo (et son image Cloudinary : voir User::booted), emprunts, favoris et avis

        return response()->noContent();
    }

    public function updateProfile(Request $request, VerificationEmail $verification)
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
            'current_password' => 'nullable|string',
            'password' => ['sometimes', 'string', 'confirmed', PasswordRule::defaults()],
        ]);

        // Changer de mot de passe ou d'e-mail demande le mot de passe actuel : sinon, quelqu'un qui
        // vole une session pourrait mettre son e-mail, puis « mot de passe oublié » → compte volé.
        // 5 essais faux au plus (MotDePasseActuel), pas 120 par minute.
        $nouvelEmail = isset($validated['email']) && $validated['email'] !== $user->email ? $validated['email'] : null;
        if (isset($validated['password']) || $nouvelEmail) {
            MotDePasseActuel::verifier($user, $validated['current_password'] ?? null);
        }
        unset($validated['current_password'], $validated['email']);

        // Nouvelle adresse : elle ne remplace l'ancienne qu'après le code envoyé à cette nouvelle adresse
        if ($nouvelEmail && ! $verification->envoyer($user, $nouvelEmail, VerificationEmail::CHANGEMENT)) {
            abort(503, __("L'e-mail de vérification n'a pas pu être envoyé. Réessayez dans quelques minutes."));
        }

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
            // (un jeton sans identifiant, ex. en test, n'est pas en base : tous les autres sont fermés)
            $courant = $user->currentAccessToken()?->getKey();
            $user->tokens()->when(is_numeric($courant), fn($q) => $q->where('id', '!=', $courant))->delete();
        }

        return response()->json(array_filter([
            'user' => $user->fresh('photo'),
            'roles' => $user->getRoleNames(),
            'pending_email' => $verification->emailEnAttente($user),
            'message' => $nouvelEmail ? __('Un code a été envoyé à :email. Votre adresse changera quand vous l\'aurez saisi.', ['email' => $nouvelEmail]) : null,
        ]));
    }

    // Code reçu par e-mail : confirme l'adresse du compte, ou la nouvelle adresse
    public function verifyEmail(Request $request, VerificationEmail $verification)
    {
        $validated = $request->validate(['code' => 'required|digits:6']);
        $user = $request->user();

        $resultat = $verification->verifier($user, $validated['code']);
        if ($resultat !== 'ok') {
            $restants = $verification->essaisRestants($user);
            throw ValidationException::withMessages(['code' => [match ($resultat) {
                'aucun' => __('Ce code a expiré. Demandez-en un nouveau.'),
                'trop_essais' => __('Trop de codes incorrects. Demandez un nouveau code.'),
                'deja_pris' => __('Cette adresse e-mail est déjà utilisée par un autre compte.'),
                default => trans_choice('Code incorrect. Il vous reste :count essai.|Code incorrect. Il vous reste :count essais.', $restants, ['count' => $restants]),
            }]]);
        }

        return response()->json([
            'message' => __('Adresse e-mail confirmée.'),
            'user' => $user->fresh('photo'),
            'roles' => $user->getRoleNames(),
        ]);
    }

    // Nouveau code : pour l'adresse en attente (changement), sinon pour l'adresse du compte non confirmée
    public function resendEmailCode(Request $request, VerificationEmail $verification)
    {
        $user = $request->user();
        $enCours = $verification->enCours($user);

        if (! $enCours && $user->email_verified_at) {
            return response()->json(['message' => __('Adresse e-mail confirmée.'), 'verified' => true]);
        }
        if (($attente = $verification->attenteAvantRenvoi($user)) > 0) {
            abort(429, __('Patientez :seconds secondes avant de demander un nouveau code.', ['seconds' => $attente]));
        }

        $email = $enCours['email'] ?? $user->email;
        $but = $enCours['but'] ?? VerificationEmail::INSCRIPTION;
        if (! $verification->envoyer($user, $email, $but)) {
            abort(503, __("L'e-mail de vérification n'a pas pu être envoyé. Réessayez dans quelques minutes."));
        }

        return response()->json(['message' => __('Un nouveau code vous a été envoyé.'), 'email' => $email]);
    }

    // Abandon du changement d'adresse en attente (l'ancienne reste)
    public function cancelEmailChange(Request $request, VerificationEmail $verification)
    {
        if ($verification->emailEnAttente($request->user())) {
            $verification->annuler($request->user());
        }

        return response()->json(['pending_email' => null]);
    }

    // Réponse commune après inscription / connexion réussie
    private function sessionPayload(User $user): array
    {
        // Langue utilisée à la connexion / inscription : celle des futurs e-mails
        if ($user->locale !== app()->getLocale()) {
            $user->forceFill(['locale' => app()->getLocale()])->saveQuietly();
        }

        return [
            'user' => $user->load('photo')->only(['id', 'nom', 'prenom', 'email', 'email_verified_at', 'statut', 'date_naissance', 'telephone', 'adresse', 'etablissement', 'photo']),
            'roles' => $user->getRoleNames(),
            'token' => $user->createToken('auth')->plainTextToken,
        ];
    }
}
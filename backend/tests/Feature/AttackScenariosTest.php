<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

// Chaque test rejoue une attaque d'un utilisateur malveillant et vérifie qu'elle échoue.
class AttackScenariosTest extends TestCase
{
    use RefreshDatabase;

    private int $ip = 1;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'lecteur', 'guard_name' => 'web']);
    }

    private function lecteur(array $attrs = []): User
    {
        $user = User::factory()->create($attrs + [
            'nom' => 'Test', 'prenom' => 'Lecteur', 'statut' => 'actif',
            'email' => 'victime@example.com', 'password' => Hash::make('BonMotDePasse1'),
        ]);
        $user->assignRole('lecteur');
        return $user;
    }

    // Chaque requête vient d'une nouvelle adresse IP (attaquant qui contourne la limite par IP)
    private function depuisNouvelleIp(): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.' . $this->ip++]);
    }

    private function admin(): User
    {
        $u = User::factory()->create(['nom' => 'A', 'prenom' => 'Admin', 'statut' => 'actif']);
        $u->assignRole('admin');
        return $u;
    }

    // ───────────── Force brute sur le mot de passe ─────────────

    public function test_force_brute_distribuee_bloque_le_compte_vise(): void
    {
        $this->lecteur();

        for ($i = 0; $i < 10; $i++) {
            $this->depuisNouvelleIp()->postJson('/api/login', [
                'email' => 'victime@example.com', 'password' => "essai{$i}",
            ])->assertStatus(422);
        }

        // 11e essai, même avec le BON mot de passe : le compte est temporairement protégé
        $this->depuisNouvelleIp()->postJson('/api/login', [
            'email' => 'VICTIME@example.com', 'password' => 'BonMotDePasse1',
        ])->assertStatus(429)->assertJsonValidationErrors('email');
    }

    public function test_email_inconnu_reponse_identique_sans_erreur_serveur(): void
    {
        $this->lecteur();

        $inconnu = $this->postJson('/api/login', ['email' => 'personne@example.com', 'password' => 'x'])
            ->assertStatus(422)->json('errors.email.0');
        $mauvaisMdp = $this->depuisNouvelleIp()->postJson('/api/login', ['email' => 'victime@example.com', 'password' => 'x'])
            ->assertStatus(422)->json('errors.email.0');

        $this->assertSame($inconnu, $mauvaisMdp);
    }

    // ───────────── Double authentification ─────────────

    public function test_code_2fa_devine_au_hasard_la_connexion_est_annulee(): void
    {
        $google2fa = new Google2FA();
        $secret = $google2fa->generateSecretKey();
        $this->lecteur([
            'two_factor_secret' => encrypt($secret),
            'two_factor_confirmed_at' => now(),
        ]);

        $challenge = $this->postJson('/api/login', [
            'email' => 'victime@example.com', 'password' => 'BonMotDePasse1',
        ])->assertOk()->json('challenge');

        for ($i = 0; $i < 5; $i++) {
            $this->depuisNouvelleIp()->postJson('/api/two-factor-challenge', [
                'challenge' => $challenge, 'code' => '000000',
            ])->assertStatus(422);
        }

        // Même le bon code ne marche plus : il faut recommencer depuis le mot de passe
        $this->depuisNouvelleIp()->postJson('/api/two-factor-challenge', [
            'challenge' => $challenge, 'code' => $google2fa->getCurrentOtp($secret),
        ])->assertStatus(422)->assertJsonMissingPath('token');
    }

    // ───────────── Vol de session ─────────────

    public function test_session_volee_ne_peut_pas_changer_l_email_sans_mot_de_passe(): void
    {
        $user = $this->lecteur();
        $token = $user->createToken('auth')->plainTextToken;

        $this->withToken($token)->putJson('/api/profile', ['email' => 'pirate@example.com'])
            ->assertStatus(422)->assertJsonValidationErrors('current_password');
        $this->assertSame('victime@example.com', $user->fresh()->email);

        // Le vrai propriétaire, lui, peut le faire : la nouvelle adresse remplace l'ancienne après le code
        // envoyé à cette nouvelle adresse (AccountSecurityTest)
        \Illuminate\Support\Facades\Mail::fake();
        $this->withToken($token)->putJson('/api/profile', [
            'email' => 'nouvelle@example.com', 'current_password' => 'BonMotDePasse1',
        ])->assertOk()->assertJsonPath('pending_email', 'nouvelle@example.com');
        $this->assertSame('victime@example.com', $user->fresh()->email);
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\EmailCodeMail::class, fn($m) => $m->hasTo('nouvelle@example.com'));
    }

    public function test_changer_le_mot_de_passe_deconnecte_les_autres_appareils(): void
    {
        $user = $this->lecteur();
        $intrus = $user->createToken('auth')->plainTextToken;
        $moi = $user->createToken('auth')->plainTextToken;

        $this->withToken($moi)->putJson('/api/profile', [
            'current_password' => 'BonMotDePasse1',
            'password' => 'NouveauMotDePasse2', 'password_confirmation' => 'NouveauMotDePasse2',
        ])->assertOk();

        $this->assertSame(1, $user->tokens()->count());
        $this->app['auth']->forgetGuards();
        $this->withToken($intrus)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_mot_de_passe_trop_faible_refuse(): void
    {
        $this->postJson('/api/register', [
            'nom' => 'Alaoui', 'prenom' => 'Sara', 'email' => 'sara@example.com',
            'password' => 'motdepasse', 'password_confirmation' => 'motdepasse',
            'date_naissance' => now()->subYears(12)->toDateString(), 'telephone' => '0600000000',
            'consentement' => true,
        ])->assertStatus(422)->assertJsonValidationErrors('password');
    }

    // ───────────── Élévation de privilèges ─────────────

    public function test_un_lecteur_ne_peut_pas_se_donner_le_role_admin(): void
    {
        $this->postJson('/api/register', [
            'nom' => 'Alaoui', 'prenom' => 'Sara', 'email' => 'sara@example.com',
            'password' => 'motdepasse1', 'password_confirmation' => 'motdepasse1',
            'date_naissance' => now()->subYears(12)->toDateString(), 'telephone' => '0600000000',
            'consentement' => true,
            // Champs ajoutés par l'attaquant
            'roles' => ['admin'], 'role' => 'admin', 'statut' => 'actif', 'is_admin' => true,
        ])->assertCreated()->assertJsonPath('roles', ['lecteur']);

        $victime = $this->admin();
        $token = User::where('email', 'sara@example.com')->first()->createToken('auth')->plainTextToken;
        $this->withToken($token)->getJson('/api/admin/users')->assertForbidden();
        $this->withToken($token)->deleteJson("/api/admin/users/{$victime->id}")->assertForbidden();
        $this->assertModelExists($victime);
    }

    public function test_un_lecteur_ne_peut_pas_supprimer_l_avis_d_un_autre(): void
    {
        $auteur = $this->lecteur();
        $book = \App\Models\Book::factory()->create();
        $avis = \App\Models\Review::create(['user_id' => $auteur->id, 'book_id' => $book->id, 'note' => 5]);

        $autre = $this->lecteur(['email' => 'autre@example.com']);
        $this->withToken($autre->createToken('auth')->plainTextToken)
            ->deleteJson("/api/reviews/{$avis->id}")->assertForbidden();
        $this->assertModelExists($avis);
    }

    // ───────────── Liens et entrées piégés ─────────────

    public function test_lien_du_hero_vers_un_autre_site_deguise_refuse(): void
    {
        $token = $this->admin()->createToken('auth')->plainTextToken;
        $base = ['image' => 'https://images.unsplash.com/photo-1', 'titre_fr' => 'Bienvenue'];

        foreach (['//evil.com', '/\\evil.com', 'javascript:alert(1)'] as $lien) {
            $this->withToken($token)->postJson('/api/admin/hero/slides', $base + ['lien' => $lien])
                ->assertStatus(422)->assertJsonValidationErrors('lien');
        }

        $this->withToken($token)->postJson('/api/admin/hero/slides', $base + ['lien' => '/catalogue'])
            ->assertCreated();
    }

    public function test_parametres_de_recherche_en_tableau_ne_font_pas_planter_l_api(): void
    {
        $this->getJson('/api/books?q[]=a&categorie[]=1&langue[]=ar')->assertOk();
    }

    // ───────────── En-têtes et limites ─────────────

    public function test_en_tetes_de_securite_et_limite_generale(): void
    {
        $this->getJson('/api/books')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-RateLimit-Limit', '300');
    }

    public function test_les_reponses_privees_ne_sont_pas_mises_en_cache(): void
    {
        $token = $this->lecteur()->createToken('auth')->plainTextToken;

        $cache = $this->withToken($token)->getJson('/api/me')->assertOk()->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cache);
    }

    // ───────────── Audit du 27/12 : jokers de recherche, emprunts en rafale, debug en production, cache ─────────────

    public function test_chercher_un_joker_ne_renvoie_pas_tout_le_catalogue(): void
    {
        \App\Models\Book::factory()->create(['titre' => 'Contes du Souss']);
        \App\Models\Book::factory()->create(['titre' => 'Remise 100% garantie']);

        $this->getJson('/api/books?q=%')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.titre', 'Remise 100% garantie');
        $this->getJson('/api/books?q=_')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/books?q=' . urlencode('%_%_%_%'))->assertOk()->assertJsonPath('total', 0);
    }

    public function test_les_emprunts_en_rafale_sont_limites(): void
    {
        $book = \App\Models\Book::factory()->create(['stock' => 50]);
        \Laravel\Sanctum\Sanctum::actingAs($this->lecteur());

        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/loans', ['book_id' => $book->id, 'borrow_duration' => 7]);
        }
        $this->postJson('/api/loans', ['book_id' => $book->id, 'borrow_duration' => 7])->assertStatus(429);
        // Les règles tiennent même pendant la rafale : 3 livres au plus
        $this->assertLessThanOrEqual(3, \App\Models\Loan::count());
    }

    public function test_app_debug_est_coupe_en_production(): void
    {
        $this->app->detectEnvironment(fn() => 'production');
        config(['app.debug' => true]);

        (new \App\Providers\AppServiceProvider($this->app))->boot();

        $this->assertFalse(config('app.debug'));
    }

    public function test_les_lectures_publiques_sont_cachees_mais_jamais_celles_d_un_connecte(): void
    {
        $book = \App\Models\Book::factory()->create();

        $public = $this->getJson('/api/books')->assertOk();
        $this->assertStringContainsString('public', $public->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=60', $public->headers->get('Cache-Control'));
        $this->assertStringContainsString('Authorization', $public->headers->get('Vary'));

        $token = $this->lecteur()->createToken('t')->plainTextToken;
        $prive = $this->withToken($token)->getJson("/api/books/{$book->slug}")->assertOk();
        $this->assertStringContainsString('no-store', $prive->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('public', $prive->headers->get('Cache-Control'));

        // Une erreur n'est jamais mise en cache
        $this->assertStringNotContainsString('public', (string) $this->getJson('/api/books/nexiste-pas')->assertNotFound()->headers->get('Cache-Control'));
    }

    public function test_la_fiche_d_un_livre_limite_les_avis_et_donne_le_vrai_total(): void
    {
        $book = \App\Models\Book::factory()->create();
        $auteurs = User::factory()->count(35)->create(['nom' => 'Avis', 'prenom' => 'Lecteur']);
        foreach ($auteurs as $i => $u) {
            \App\Models\Review::create(['user_id' => $u->id, 'book_id' => $book->id, 'note' => 4, 'commentaire' => "Avis {$i}"]);
        }

        $this->getJson("/api/books/{$book->slug}")->assertOk()
            ->assertJsonCount(30, 'reviews')
            ->assertJsonPath('reviews_count', 35);
    }

    public function test_les_index_de_recherche_trigrammes_existent(): void
    {
        $index = collect(\Illuminate\Support\Facades\DB::select("select indexname from pg_indexes where indexname like '%_trgm'"))->pluck('indexname');
        $this->assertContains('books_titre_trgm', $index);
        $this->assertContains('users_email_trgm', $index);
    }

    // ───────────── Advisory egulias/email-validator (28/12) : adresse géante = CPU bloqué ─────────────

    public function test_une_adresse_email_geante_est_refusee_tout_de_suite_partout(): void
    {
        // Domaine Unicode très long : ce qui rendait la validation RFC quadratique
        $geante = 'a@' . str_repeat('é', 20000) . '.ma';
        $debut = microtime(true);

        $this->postJson('/api/register', ['nom' => 'X', 'prenom' => 'Y', 'email' => $geante, 'password' => 'Motdepasse123', 'password_confirmation' => 'Motdepasse123'])
            ->assertStatus(422)->assertJsonValidationErrors('email');
        $this->postJson('/api/login', ['email' => $geante, 'password' => 'x'])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->postJson('/api/forgot-password', ['email' => $geante])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->postJson('/api/contact', ['nom' => 'X', 'email' => $geante, 'sujet' => 'S', 'message' => 'Bonjour'])
            ->assertStatus(422)->assertJsonValidationErrors('email');

        // Refusé par la longueur, avant la vérification coûteuse
        $this->assertLessThan(2.0, microtime(true) - $debut);
    }

    public function test_une_adresse_de_254_caracteres_reste_acceptee(): void
    {
        $adresse = str_repeat('a', 64) . '@' . str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.' . str_repeat('d', 58) . '.ma';
        $this->assertSame(254, strlen($adresse));

        $this->postJson('/api/login', ['email' => $adresse, 'password' => 'x'])
            ->assertStatus(422)->assertJsonPath('errors.email.0', __('Les identifiants sont incorrects.'));
    }
}

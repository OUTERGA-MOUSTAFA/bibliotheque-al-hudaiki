<?php

namespace Tests\Feature;

use App\Mail\EmailCodeMail;
use App\Models\Book;
use App\Models\ContactRequest;
use App\Models\Loan;
use App\Models\LoanRequest;
use App\Models\Photo;
use App\Models\Review;
use App\Models\User;
use App\Services\Ai\Agents\AgentAdmin;
use App\Services\Ai\Agents\AgentLecteur;
use App\Services\Ai\Orchestrateur;
use App\Services\ImageUploader;
use App\Services\LoanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

// Failles corrigées et améliorations de sécurité : propriété de l'adresse e-mail, accès concurrents,
// avis, 2FA obligatoire pour l'admin, essais de mot de passe, Cloudinary, conflits de stock, pagination
class AccountSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'lecteur', 'guard_name' => 'web']);
        Mail::fake();
        $this->withoutDefer();
    }

    private function lecteur(array $attrs = []): User
    {
        $u = User::factory()->create($attrs + ['nom' => 'Benali', 'prenom' => 'Sara', 'statut' => 'actif', 'password' => Hash::make('BonMotDePasse1')]);
        $u->assignRole('lecteur');
        return $u;
    }

    private function admin(bool $avec2fa = false): User
    {
        $u = User::factory()->create(['nom' => 'Admin', 'prenom' => 'A', 'statut' => 'actif'] + ($avec2fa ? [
            'two_factor_secret' => encrypt((new Google2FA())->generateSecretKey()),
            'two_factor_recovery_codes' => encrypt(json_encode(['code-1'])),
            'two_factor_confirmed_at' => now(),
        ] : []));
        $u->assignRole('admin');
        return $u;
    }

    private function inscrire(string $email = 'victime@example.com'): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/register', [
            'nom' => 'Pirate', 'prenom' => 'Paul', 'email' => $email,
            'password' => 'MotDePasse-Solide-2026', 'password_confirmation' => 'MotDePasse-Solide-2026',
            'date_naissance' => now()->subYears(25)->toDateString(), 'telephone' => '0600000000', 'consentement' => true,
        ]);
    }

    private function codeEnvoyeA(string $email): string
    {
        $code = null;
        Mail::assertSent(EmailCodeMail::class, function (EmailCodeMail $m) use ($email, &$code) {
            if ($m->hasTo($email)) {
                $code = $m->code;
            }
            return $m->hasTo($email);
        });

        return $code;
    }

    // ───────────── L'adresse e-mail appartient bien au titulaire du compte ─────────────

    public function test_l_inscription_envoie_un_code_et_le_compte_n_est_pas_verifie_avant(): void
    {
        $this->inscrire()->assertCreated()->assertJsonPath('user.email_verified_at', null)->assertJsonPath('email_code_sent', true);

        $user = User::where('email', 'victime@example.com')->sole();
        $this->assertNull($user->email_verified_at);
        $code = $this->codeEnvoyeA('victime@example.com');

        Sanctum::actingAs($user);
        $faux = $code === '000000' ? '111111' : '000000';
        $this->postJson('/api/email/verify', ['code' => $faux])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->postJson('/api/email/verify', ['code' => $code])->assertOk()->assertJsonPath('user.email', 'victime@example.com');
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_un_compte_non_verifie_ne_voit_ni_n_efface_les_messages_de_contact_d_un_autre(): void
    {
        ContactRequest::create(['nom' => 'Victime', 'email' => 'victime@example.com', 'sujet' => 'Privé', 'message' => 'Mon message personnel']);
        $this->inscrire()->assertCreated();
        $pirate = User::where('email', 'victime@example.com')->sole();
        Sanctum::actingAs($pirate);

        $this->getJson('/api/me/export')->assertOk()->assertJsonCount(0, 'messages_contact');
        $this->deleteJson('/api/me', ['password' => 'MotDePasse-Solide-2026'])->assertNoContent();

        $this->assertSame(1, ContactRequest::where('email', 'victime@example.com')->count());
    }

    public function test_une_adresse_verifiee_retrouve_ses_messages(): void
    {
        ContactRequest::create(['nom' => 'Sara', 'email' => 'sara@example.com', 'sujet' => 'Question', 'message' => 'Bonjour']);
        Sanctum::actingAs($this->lecteur(['email' => 'sara@example.com', 'email_verified_at' => now()]));

        $this->getJson('/api/me/export')->assertJsonCount(1, 'messages_contact');
    }

    public function test_changer_d_adresse_demande_le_code_envoye_a_la_nouvelle(): void
    {
        $user = $this->lecteur(['email' => 'sara@example.com', 'email_verified_at' => now()]);
        Sanctum::actingAs($user);

        $this->putJson('/api/profile', ['email' => 'nouvelle@example.com', 'current_password' => 'BonMotDePasse1'])
            ->assertOk()->assertJsonPath('pending_email', 'nouvelle@example.com');
        $this->assertSame('sara@example.com', $user->fresh()->email);
        $this->getJson('/api/me')->assertJsonPath('pending_email', 'nouvelle@example.com');

        $this->postJson('/api/email/verify', ['code' => $this->codeEnvoyeA('nouvelle@example.com')])->assertOk();
        $this->assertSame('nouvelle@example.com', $user->fresh()->email);
        $this->getJson('/api/me')->assertJsonPath('pending_email', null);
    }

    public function test_adresse_prise_par_un_autre_compte_pendant_l_attente(): void
    {
        $user = $this->lecteur(['email' => 'sara@example.com', 'email_verified_at' => now()]);
        Sanctum::actingAs($user);
        $this->putJson('/api/profile', ['email' => 'libre@example.com', 'current_password' => 'BonMotDePasse1'])->assertOk();
        $this->lecteur(['email' => 'libre@example.com']);

        $this->postJson('/api/email/verify', ['code' => $this->codeEnvoyeA('libre@example.com')])->assertStatus(422);
        $this->assertSame('sara@example.com', $user->fresh()->email);
    }

    public function test_cinq_codes_faux_puis_meme_le_bon_est_refuse(): void
    {
        $this->inscrire()->assertCreated();
        $user = User::where('email', 'victime@example.com')->sole();
        $code = $this->codeEnvoyeA('victime@example.com');
        $faux = $code === '000000' ? '111111' : '000000';
        Sanctum::actingAs($user);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/email/verify', ['code' => $faux])->assertStatus(422);
        }
        $this->postJson('/api/email/verify', ['code' => $code])->assertStatus(422);
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_nouveau_code_au_plus_une_fois_par_minute_et_annulation_du_changement(): void
    {
        $this->inscrire()->assertCreated();
        Sanctum::actingAs(User::where('email', 'victime@example.com')->sole());

        $this->postJson('/api/email/resend')->assertStatus(429);
        $this->travel(61)->seconds();
        $this->postJson('/api/email/resend')->assertOk()->assertJsonPath('email', 'victime@example.com');

        $verifie = $this->lecteur(['email' => 'sara@example.com', 'email_verified_at' => now()]);
        Sanctum::actingAs($verifie);
        $this->putJson('/api/profile', ['email' => 'autre@example.com', 'current_password' => 'BonMotDePasse1'])->assertOk();
        $this->deleteJson('/api/email/pending')->assertOk();
        $this->getJson('/api/me')->assertJsonPath('pending_email', null);
        $this->postJson('/api/email/resend')->assertOk()->assertJsonPath('verified', true);
    }

    public function test_changer_d_adresse_en_boucle_ne_fait_pas_partir_des_dizaines_d_e_mails(): void
    {
        $user = $this->lecteur(['email' => 'sara@example.com', 'email_verified_at' => now()]);
        Sanctum::actingAs($user);

        $this->putJson('/api/profile', ['email' => 'cible1@example.com', 'current_password' => 'BonMotDePasse1'])->assertOk();
        $this->putJson('/api/profile', ['email' => 'cible2@example.com', 'current_password' => 'BonMotDePasse1'])->assertStatus(429);
        Mail::assertSentCount(1);
        // Le code en cours n'a pas été remplacé (ni ses essais remis à 5)
        $this->getJson('/api/me')->assertJsonPath('pending_email', 'cible1@example.com');

        $this->travel(61)->seconds();
        $this->putJson('/api/profile', ['email' => 'cible2@example.com', 'current_password' => 'BonMotDePasse1'])->assertOk();
        Mail::assertSentCount(2);
    }

    public function test_au_plus_huit_codes_par_jour_et_par_compte_quel_que_soit_le_chemin(): void
    {
        $user = $this->lecteur(['email' => 'sara@example.com', 'email_verified_at' => now()]);
        Sanctum::actingAs($user);

        for ($i = 1; $i <= 8; $i++) {
            $this->putJson('/api/profile', ['email' => "cible{$i}@example.com", 'current_password' => 'BonMotDePasse1'])->assertOk();
            $this->travel(61)->seconds();
        }
        $this->putJson('/api/profile', ['email' => 'cible9@example.com', 'current_password' => 'BonMotDePasse1'])->assertStatus(429);
        $this->postJson('/api/email/resend')->assertStatus(429);
        Mail::assertSentCount(8);

        $this->travel(1)->days();
        $this->postJson('/api/email/resend')->assertOk();
    }

    // ───────────── Accès concurrents ─────────────

    public function test_annuler_une_demande_deja_approuvee_ne_l_ecrase_pas(): void
    {
        $lecteur = $this->lecteur();
        $book = Book::factory()->create(['stock' => 2]);
        $demande = LoanRequest::create(['user_id' => $lecteur->id, 'book_id' => $book->id, 'borrow_days' => 7]);
        $vueParLeLecteur = LoanRequest::find($demande->id); // chargée avant l'approbation

        app(LoanService::class)->approuver($demande, $this->admin());

        try {
            app(LoanService::class)->annulerDemande($vueParLeLecteur, $lecteur);
            $this->fail('L\'annulation aurait dû être refusée');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $this->assertSame(LoanRequest::APPROUVEE, $demande->fresh()->statut);
        $this->assertSame(1, $book->fresh()->stock);

        Sanctum::actingAs($lecteur);
        $this->postJson("/api/loan-requests/{$demande->id}/cancel")->assertStatus(422);
    }

    public function test_supprimer_deux_fois_le_meme_pret_ne_rend_qu_un_exemplaire(): void
    {
        $book = Book::factory()->create(['stock' => 2]);
        $loan = Loan::create(['book_id' => $book->id, 'user_id' => $this->lecteur()->id, 'date_pret' => today(), 'date_retour_prevue' => today()->addDays(7)]);
        $book->update(['stock' => 1]);
        $memePret = Loan::find($loan->id); // la 2e requête (double clic) a chargé le prêt avant la suppression

        app(LoanService::class)->supprimerPret($loan);
        app(LoanService::class)->supprimerPret($memePret);

        $this->assertSame(2, $book->fresh()->stock);
        $this->assertNull(Loan::find($loan->id));
    }

    // ───────────── Avis ─────────────

    public function test_un_livre_reserve_mais_pas_retire_ne_peut_pas_etre_note(): void
    {
        $lecteur = $this->lecteur();
        $book = Book::factory()->create(['stock' => 3]);
        $loan = Loan::create(['book_id' => $book->id, 'user_id' => $lecteur->id, 'date_pret' => today(), 'date_retour_prevue' => today()->addDays(7), 'retire_at' => null]);
        Sanctum::actingAs($lecteur);

        $this->getJson("/api/books/{$book->slug}")->assertJsonPath('can_review', false);
        $this->postJson("/api/books/{$book->id}/reviews", ['note' => 5])->assertForbidden();

        $loan->update(['retire_at' => now()]);
        $this->getJson("/api/books/{$book->slug}")->assertJsonPath('can_review', true);
        $this->postJson("/api/books/{$book->id}/reviews", ['note' => 5])->assertCreated();
    }

    public function test_les_avis_publics_montrent_le_prenom_l_initiale_et_jamais_une_photo_envoyee(): void
    {
        $book = Book::factory()->create();
        $enfant = $this->lecteur(['prenom' => 'Yassine', 'nom' => 'Amrani', 'date_naissance' => now()->subYears(11)]);
        $enfant->photo()->create(['type' => 'upload', 'url' => 'https://res.cloudinary.com/x/image/upload/v1/photo-enfant.webp', 'public_id' => 'photo-enfant']);
        $autre = $this->lecteur(['prenom' => 'Nadia', 'nom' => 'Ouali']);
        $autre->photo()->create(['type' => 'avatar', 'avatar' => 'lune']);
        Review::create(['user_id' => $enfant->id, 'book_id' => $book->id, 'note' => 4]);
        Review::create(['user_id' => $autre->id, 'book_id' => $book->id, 'note' => 5]);

        $reponse = $this->getJson("/api/books/{$book->slug}")->assertOk();
        $avis = collect($reponse->json('reviews'))->keyBy('user.prenom');

        $this->assertSame('A.', $avis['Yassine']['user']['nom']);
        $this->assertNull($avis['Yassine']['user']['photo']);
        $this->assertSame(['type' => 'avatar', 'avatar' => 'lune', 'url' => null], $avis['Nadia']['user']['photo']);
        $this->assertStringNotContainsString('Amrani', $reponse->getContent());
        $this->assertStringNotContainsString('photo-enfant', $reponse->getContent());
    }

    // ───────────── 2FA obligatoire pour l'admin ─────────────

    public function test_un_admin_sans_double_authentification_est_bloque(): void
    {
        config(['auth.admin_requires_2fa' => true]);
        $sans = $this->admin();
        Sanctum::actingAs($sans);
        $this->getJson('/api/admin/dashboard')->assertForbidden()->assertJsonPath('code', 'two_factor_required');
        $this->assertInstanceOf(AgentLecteur::class, Orchestrateur::agentPour($sans));

        $avec = $this->admin(avec2fa: true);
        Sanctum::actingAs($avec);
        $this->getJson('/api/admin/dashboard')->assertOk();
        $this->assertInstanceOf(AgentAdmin::class, Orchestrateur::agentPour($avec));

        // Il ne peut pas la retirer tant qu'elle est obligatoire
        $avec->forceFill(['password' => Hash::make('BonMotDePasse1')])->save();
        $this->postJson('/api/two-factor/disable', ['password' => 'BonMotDePasse1'])->assertStatus(422);
        $this->assertTrue($avec->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_sans_l_obligation_l_admin_garde_l_acces(): void
    {
        config(['auth.admin_requires_2fa' => false]);
        Sanctum::actingAs($this->admin());

        $this->getJson('/api/admin/dashboard')->assertOk();
    }

    // ───────────── Mot de passe actuel : 5 essais, pas 120 par minute ─────────────

    public function test_une_session_volee_ne_peut_pas_essayer_beaucoup_de_mots_de_passe(): void
    {
        $user = $this->lecteur();
        Sanctum::actingAs($user);

        for ($i = 0; $i < 5; $i++) {
            $this->putJson('/api/profile', ['password' => 'Nouveau-Mot-2026', 'password_confirmation' => 'Nouveau-Mot-2026', 'current_password' => "faux-{$i}"])
                ->assertStatus(422);
        }
        // Même le bon mot de passe est refusé pendant 15 minutes, ici comme pour supprimer le compte ou la 2FA
        $this->putJson('/api/profile', ['password' => 'Nouveau-Mot-2026', 'password_confirmation' => 'Nouveau-Mot-2026', 'current_password' => 'BonMotDePasse1'])
            ->assertStatus(429);
        $this->deleteJson('/api/me', ['password' => 'BonMotDePasse1'])->assertStatus(429);
        $this->postJson('/api/two-factor/enable', ['password' => 'BonMotDePasse1'])->assertStatus(429);
        $this->assertTrue(Hash::check('BonMotDePasse1', $user->fresh()->password));

        $this->travel(16)->minutes();
        $this->putJson('/api/profile', ['password' => 'Nouveau-Mot-2026', 'password_confirmation' => 'Nouveau-Mot-2026', 'current_password' => 'BonMotDePasse1'])
            ->assertOk();
    }

    // ───────────── Cloudinary ─────────────

    public function test_l_admin_supprime_un_lecteur_et_sa_photo_quitte_cloudinary(): void
    {
        $effaces = [];
        $this->app->instance(ImageUploader::class, new class($effaces) extends ImageUploader {
            public function __construct(private array &$effaces) {}

            protected function detruire(string $publicId): void
            {
                $this->effaces[] = $publicId;
            }
        });
        $lecteur = $this->lecteur();
        $lecteur->photo()->create(['type' => 'upload', 'url' => 'https://res.cloudinary.com/x/image/upload/v1/al-hudaiki/photos/p.webp', 'public_id' => 'al-hudaiki/photos/p']);
        Sanctum::actingAs($this->admin());

        $this->deleteJson("/api/admin/users/{$lecteur->id}")->assertNoContent();

        $this->assertSame(['al-hudaiki/photos/p'], $effaces);
        $this->assertSame(0, Photo::count());
    }

    // ───────────── Modifier le stock sans écraser un changement fait entre-temps ─────────────

    public function test_un_stock_change_pendant_la_modification_n_est_pas_ecrase(): void
    {
        Sanctum::actingAs($this->admin());
        $book = Book::factory()->create(['stock' => 5, 'titre' => 'Ancien titre']);
        // L'admin ouvre le formulaire (5 exemplaires), puis un prêt fait passer le stock à 4
        $book->update(['stock' => 4]);

        $this->putJson("/api/admin/books/{$book->id}", ['titre' => 'Ancien titre', 'stock' => 8, 'stock_initial' => 5])->assertStatus(409);
        $this->assertSame(4, $book->fresh()->stock);

        // Stock pas touché dans le formulaire : les autres champs changent, le stock actuel est gardé
        $this->putJson("/api/admin/books/{$book->id}", ['titre' => 'Nouveau titre', 'stock' => 5, 'stock_initial' => 5])->assertOk();
        $this->assertSame(['Nouveau titre', 4], [$book->fresh()->titre, $book->fresh()->stock]);

        // Formulaire à jour : le nouveau stock passe
        $this->putJson("/api/admin/books/{$book->id}", ['stock' => 9, 'stock_initial' => 4])->assertOk()->assertJsonPath('stock', 9);
    }

    // ───────────── Listes de prêts par pages ─────────────

    public function test_les_listes_de_prets_sont_paginees_et_cherchables(): void
    {
        $lecteur = $this->lecteur();
        $autre = $this->lecteur(['prenom' => 'Karim', 'nom' => 'Idrissi']);
        foreach (range(1, 5) as $i) {
            $book = Book::factory()->create(['titre' => "Livre {$i}"]);
            Loan::create(['book_id' => $book->id, 'user_id' => $i === 5 ? $autre->id : $lecteur->id, 'date_pret' => today(), 'date_retour_prevue' => today()->addDays($i)]);
        }

        Sanctum::actingAs($this->admin());
        $this->getJson('/api/admin/loans?per_page=2')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('total', 5)->assertJsonPath('last_page', 3);
        $this->getJson('/api/admin/loans?q=Idrissi')->assertJsonCount(1, 'data')->assertJsonPath('data.0.lecteur.prenom', 'Karim');
        $this->getJson('/api/admin/loans?q=Livre 3')->assertJsonCount(1, 'data');

        Sanctum::actingAs($lecteur);
        $this->getJson('/api/my-loans?per_page=3')->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('total', 4);
    }
}

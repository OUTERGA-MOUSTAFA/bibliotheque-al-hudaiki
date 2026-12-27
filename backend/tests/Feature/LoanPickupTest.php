<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\Loan;
use App\Models\LoanRequest;
use App\Models\User;
use App\Services\LoanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

// Retrait à la bibliothèque : jour choisi, prêt « à retirer », retrait constaté par l'admin,
// annulation automatique si le livre n'est pas retiré à temps
class LoanPickupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'lecteur', 'guard_name' => 'web']);
        config(['library.pickup_max_days' => 7, 'library.pickup_grace_days' => 2, 'library.closed_days' => []]);
    }

    private function lecteur(): User
    {
        $u = User::factory()->create(['nom' => 'Amrani', 'prenom' => 'Sara', 'statut' => 'actif', 'telephone' => '0600000000', 'date_naissance' => now()->subYears(20)]);
        $u->assignRole('lecteur');

        return $u;
    }

    private function admin(): User
    {
        $u = User::factory()->create(['nom' => 'Admin', 'prenom' => 'Ali', 'statut' => 'actif', 'telephone' => '0600000001']);
        $u->assignRole('admin');

        return $u;
    }

    private static function jour(int $decalage): string
    {
        return LoanService::aujourdhui()->addDays($decalage)->toDateString();
    }

    public function test_le_bouton_emprunter_reserve_le_livre_qui_doit_etre_retire(): void
    {
        $book = Book::factory()->create(['stock' => 2]);
        Sanctum::actingAs($this->lecteur());

        $this->postJson('/api/loans', ['book_id' => $book->id, 'borrow_duration' => 7])->assertCreated();

        // À retirer au comptoir (avant : « retiré » tout de suite, un compte pouvait bloquer des livres sans venir)
        $this->assertNull(Loan::sole()->retire_at);
        $this->assertSame(1, $book->fresh()->stock);
    }

    public function test_un_emprunt_direct_jamais_retire_est_annule_et_le_livre_revient(): void
    {
        $book = Book::factory()->create(['stock' => 1]);
        Sanctum::actingAs($this->lecteur());
        $this->postJson('/api/loans', ['book_id' => $book->id, 'borrow_duration' => 7])->assertCreated();
        $this->assertSame(0, $book->fresh()->stock);

        $this->travel((int) config('library.pickup_grace_days') + 1)->days();
        $this->artisan('loans:expire-pickups')->assertSuccessful();

        $this->assertSame(0, Loan::count());
        $this->assertSame(1, $book->fresh()->stock);
    }

    public function test_approuver_depuis_la_page_cree_un_pret_a_retirer_au_jour_choisi(): void
    {
        $book = Book::factory()->create(['stock' => 1]);
        $demande = LoanRequest::create(['user_id' => $this->lecteur()->id, 'book_id' => $book->id, 'borrow_days' => 7, 'date_retrait' => self::jour(4)]);
        Sanctum::actingAs($this->admin());

        $this->postJson("/api/admin/loan-requests/{$demande->id}/approve")->assertOk()->assertJsonPath('request.date_retrait', self::jour(4));

        $loan = Loan::sole();
        $this->assertSame([self::jour(4), self::jour(11)], [$loan->date_pret->toDateString(), $loan->date_retour_prevue->toDateString()]);
        $this->assertNull($loan->retire_at);
        $this->getJson('/api/admin/loans')->assertJsonPath('data.0.a_retirer', true)->assertJsonPath('data.0.annule_apres', self::jour(6));
    }

    public function test_l_admin_constate_le_retrait_et_un_retrait_en_avance_garde_la_duree(): void
    {
        $book = Book::factory()->create(['stock' => 1]);
        $loan = Loan::create(['book_id' => $book->id, 'user_id' => $this->lecteur()->id, 'date_pret' => self::jour(3), 'date_retour_prevue' => self::jour(13), 'retire_at' => null]);

        Sanctum::actingAs($this->lecteur());
        $this->postJson("/api/admin/loans/{$loan->id}/picked-up")->assertForbidden();

        Sanctum::actingAs($this->admin());
        $this->postJson("/api/admin/loans/{$loan->id}/picked-up")->assertOk();
        $loan->refresh();
        $this->assertNotNull($loan->retire_at);
        // Venu 3 jours plus tôt : le prêt commence aujourd'hui, toujours 10 jours
        $this->assertSame([today()->toDateString(), today()->addDays(10)->toDateString()], [$loan->date_pret->toDateString(), $loan->date_retour_prevue->toDateString()]);

        $this->postJson("/api/admin/loans/{$loan->id}/picked-up")->assertStatus(422);
    }

    public function test_les_retraits_manques_sont_annules_et_le_stock_revient(): void
    {
        $lecteur = $this->lecteur();
        $book = Book::factory()->create(['stock' => 0, 'statut' => 'emprunte', 'nb_emprunts' => 5]);

        // Demande jamais traitée, retrait prévu il y a 3 jours → expirée
        $vieilleDemande = LoanRequest::create(['user_id' => $lecteur->id, 'book_id' => $book->id, 'borrow_days' => 7, 'date_retrait' => self::jour(-3)]);
        // Demande dans le délai de grâce → intacte
        $recente = LoanRequest::create(['user_id' => $this->lecteur()->id, 'book_id' => $book->id, 'borrow_days' => 7, 'date_retrait' => self::jour(-2)]);
        // Prêt approuvé jamais retiré (retrait il y a 3 jours) → annulé, exemplaire rendu
        $nonRetire = Loan::create(['book_id' => $book->id, 'user_id' => $lecteur->id, 'date_pret' => self::jour(-3), 'date_retour_prevue' => self::jour(4), 'retire_at' => null]);
        $demandeApprouvee = LoanRequest::create(['user_id' => $lecteur->id, 'book_id' => $book->id, 'borrow_days' => 7, 'statut' => LoanRequest::APPROUVEE, 'loan_id' => $nonRetire->id]);
        // Prêt retiré (même ancien) → intact
        $retire = Loan::create(['book_id' => $book->id, 'user_id' => $this->lecteur()->id, 'date_pret' => self::jour(-10), 'date_retour_prevue' => self::jour(-1)]);

        $this->artisan('loans:expire-pickups')->assertSuccessful();

        $this->assertSame(LoanRequest::EXPIREE, $vieilleDemande->fresh()->statut);
        $this->assertSame(LoanRequest::EN_ATTENTE, $recente->fresh()->statut);
        $this->assertNull(Loan::find($nonRetire->id));
        $this->assertSame(LoanRequest::EXPIREE, $demandeApprouvee->fresh()->statut);
        $this->assertNotNull(Loan::find($retire->id));
        $book->refresh();
        $this->assertSame([1, 'disponible', 4], [$book->stock, $book->statut, $book->nb_emprunts]);
    }

    public function test_sans_planificateur_l_annulation_se_fait_quand_l_admin_regarde_les_prets(): void
    {
        $book = Book::factory()->create(['stock' => 0, 'statut' => 'emprunte']);
        Loan::create(['book_id' => $book->id, 'user_id' => $this->lecteur()->id, 'date_pret' => self::jour(-5), 'date_retour_prevue' => self::jour(2), 'retire_at' => null]);
        Cache::forget('loans:expiration-retraits');
        Sanctum::actingAs($this->admin());

        $this->getJson('/api/admin/loans')->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame(1, $book->fresh()->stock);

        // Au plus une fois par heure
        Loan::create(['book_id' => $book->id, 'user_id' => $this->lecteur()->id, 'date_pret' => self::jour(-5), 'date_retour_prevue' => self::jour(2), 'retire_at' => null]);
        $this->getJson('/api/admin/loans')->assertJsonCount(1, 'data');
    }

    public function test_la_page_du_lecteur_accepte_un_jour_de_retrait_valide_seulement(): void
    {
        $book = Book::factory()->create(['stock' => 2]);
        Sanctum::actingAs($this->lecteur());

        $this->postJson('/api/loan-requests', ['book_id' => $book->id, 'borrow_days' => 7, 'date_retrait' => self::jour(9)])
            ->assertStatus(422)->assertJsonPath('message', 'Le retrait doit avoir lieu dans les 7 prochains jours.');
        $this->postJson('/api/loan-requests', ['book_id' => $book->id, 'borrow_days' => 7, 'date_retrait' => self::jour(2)])
            ->assertCreated()->assertJsonPath('request.date_retrait', self::jour(2));
        $this->getJson('/api/my-loan-requests')->assertJsonPath('data.0.date_retrait', self::jour(2));
    }

    public function test_jour_de_fermeture_refuse(): void
    {
        config(['library.closed_days' => [strtolower(LoanService::aujourdhui()->addDays(1)->englishDayOfWeek)]]);
        Sanctum::actingAs($this->lecteur());

        $this->postJson('/api/loan-requests', ['book_id' => Book::factory()->create()->id, 'borrow_days' => 7, 'date_retrait' => self::jour(1)])
            ->assertStatus(422)->assertJsonPath('message', 'La bibliothèque est fermée ce jour-là.');
    }
}

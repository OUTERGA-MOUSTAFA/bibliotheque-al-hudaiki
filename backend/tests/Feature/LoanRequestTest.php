<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\Loan;
use App\Models\LoanRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

// Demandes d'emprunt de l'assistant IA : le stock ne bouge qu'à l'approbation de l'admin
class LoanRequestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'lecteur', 'guard_name' => 'web']);
    }

    private function lecteur(): User
    {
        $u = User::factory()->create(['nom' => 'Test', 'prenom' => 'Lecteur', 'statut' => 'actif', 'date_naissance' => now()->subYears(20)]);
        $u->assignRole('lecteur');
        return $u;
    }

    private function admin(): User
    {
        $u = User::factory()->create(['nom' => 'Admin', 'prenom' => 'A', 'statut' => 'actif']);
        $u->assignRole('admin');
        return $u;
    }

    public function test_une_demande_ne_touche_pas_au_stock(): void
    {
        $book = Book::factory()->create(['stock' => 1]);
        Sanctum::actingAs($this->lecteur());

        $this->postJson('/api/loan-requests', ['book_id' => $book->id, 'borrow_days' => 7])
            ->assertCreated()
            ->assertJsonPath('request.statut', 'en_attente');

        $this->assertSame(1, $book->fresh()->stock);
        $this->assertSame(0, Loan::count());
    }

    public function test_pas_deux_demandes_pour_le_meme_livre(): void
    {
        $book = Book::factory()->create();
        Sanctum::actingAs($this->lecteur());

        $this->postJson('/api/loan-requests', ['book_id' => $book->id, 'borrow_days' => 7])->assertCreated();
        $this->postJson('/api/loan-requests', ['book_id' => $book->id, 'borrow_days' => 7])->assertStatus(422);
    }

    public function test_les_demandes_comptent_dans_la_limite_de_trois(): void
    {
        $lecteur = $this->lecteur();
        foreach (Book::factory()->count(2)->create() as $b) {
            Loan::create(['book_id' => $b->id, 'user_id' => $lecteur->id, 'date_pret' => today(), 'date_retour_prevue' => today()->addDays(7)]);
        }
        Sanctum::actingAs($lecteur);

        $this->postJson('/api/loan-requests', ['book_id' => Book::factory()->create()->id, 'borrow_days' => 7])->assertCreated();
        $this->postJson('/api/loan-requests', ['book_id' => Book::factory()->create()->id, 'borrow_days' => 7])->assertStatus(422);
    }

    public function test_une_demande_sur_un_livre_sans_stock_est_refusee(): void
    {
        $book = Book::factory()->create(['stock' => 0, 'statut' => 'emprunte']);
        Sanctum::actingAs($this->lecteur());

        $this->postJson('/api/loan-requests', ['book_id' => $book->id, 'borrow_days' => 7])->assertStatus(422);
    }

    public function test_l_admin_approuve_et_le_pret_est_cree(): void
    {
        $book = Book::factory()->create(['stock' => 1]);
        $demande = LoanRequest::create(['user_id' => $this->lecteur()->id, 'book_id' => $book->id, 'borrow_days' => 10]);
        Sanctum::actingAs($this->admin());

        $this->postJson("/api/admin/loan-requests/{$demande->id}/approve")->assertOk();

        $demande->refresh();
        $this->assertSame(LoanRequest::APPROUVEE, $demande->statut);
        $this->assertNotNull($demande->loan_id);
        $this->assertSame(today()->addDays(10)->toDateString(), Loan::find($demande->loan_id)->date_retour_prevue->toDateString());
        $this->assertSame(0, $book->fresh()->stock);
        $this->assertSame('emprunte', $book->fresh()->statut);

        // Une demande déjà traitée ne peut pas l'être deux fois
        $this->postJson("/api/admin/loan-requests/{$demande->id}/approve")->assertStatus(422);
        $this->assertSame(1, Loan::count());
    }

    public function test_approbation_impossible_si_le_stock_est_parti_entre_temps(): void
    {
        $book = Book::factory()->create(['stock' => 1]);
        $demande = LoanRequest::create(['user_id' => $this->lecteur()->id, 'book_id' => $book->id, 'borrow_days' => 7]);
        $book->update(['stock' => 0]);
        Sanctum::actingAs($this->admin());

        $this->postJson("/api/admin/loan-requests/{$demande->id}/approve")->assertStatus(422);
        $this->assertSame(LoanRequest::EN_ATTENTE, $demande->fresh()->statut);
        $this->assertSame(0, Loan::count());
    }

    public function test_l_admin_refuse_avec_un_motif(): void
    {
        $demande = LoanRequest::create(['user_id' => $this->lecteur()->id, 'book_id' => Book::factory()->create()->id, 'borrow_days' => 7]);
        Sanctum::actingAs($this->admin());

        $this->postJson("/api/admin/loan-requests/{$demande->id}/reject", ['motif' => 'Exemplaire abîmé'])->assertOk();

        $this->assertSame(LoanRequest::REFUSEE, $demande->fresh()->statut);
        $this->assertSame('Exemplaire abîmé', $demande->fresh()->motif_refus);
    }

    public function test_un_lecteur_ne_peut_ni_approuver_ni_annuler_la_demande_d_un_autre(): void
    {
        $demande = LoanRequest::create(['user_id' => $this->lecteur()->id, 'book_id' => Book::factory()->create()->id, 'borrow_days' => 7]);
        Sanctum::actingAs($this->lecteur());

        $this->postJson("/api/admin/loan-requests/{$demande->id}/approve")->assertForbidden();
        $this->postJson("/api/loan-requests/{$demande->id}/cancel")->assertNotFound();
        $this->assertSame(LoanRequest::EN_ATTENTE, $demande->fresh()->statut);
    }

    public function test_le_lecteur_annule_sa_demande_et_la_voit_dans_sa_liste(): void
    {
        $lecteur = $this->lecteur();
        $demande = LoanRequest::create(['user_id' => $lecteur->id, 'book_id' => Book::factory()->create()->id, 'borrow_days' => 7]);
        Sanctum::actingAs($lecteur);

        $this->postJson("/api/loan-requests/{$demande->id}/cancel")->assertOk();
        $this->getJson('/api/my-loan-requests')->assertOk()->assertJsonPath('data.0.statut', 'annulee');
    }

    public function test_la_liste_admin_montre_les_demandes_en_attente(): void
    {
        $lecteur = $this->lecteur();
        LoanRequest::create(['user_id' => $lecteur->id, 'book_id' => Book::factory()->create()->id, 'borrow_days' => 7]);
        LoanRequest::create(['user_id' => $lecteur->id, 'book_id' => Book::factory()->create()->id, 'borrow_days' => 7, 'statut' => 'refusee']);
        Sanctum::actingAs($this->admin());

        $this->getJson('/api/admin/loan-requests')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.lecteur.prenom', 'Lecteur');
        $this->getJson('/api/admin/loan-requests?statut=tous')->assertOk()->assertJsonCount(2, 'data');
    }
}

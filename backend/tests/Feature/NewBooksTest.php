<?php

namespace Tests\Feature;

use App\Events\LivreAjoute;
use App\Listeners\EnvoyerWebhookLivreAjoute;
use App\Models\Book;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

// Nouveautés (aujourd'hui / 7 jours / 30 jours) et événement + webhook « livre ajouté »
class NewBooksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->withoutDefer();
    }

    private function admin(): User
    {
        $u = User::factory()->create(['nom' => 'Admin', 'prenom' => 'A', 'statut' => 'actif', 'email' => 'admin.secret@example.com']);
        $u->assignRole('admin');
        return $u;
    }

    private function ajouter(): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($this->admin());

        return $this->postJson('/api/admin/books', ['titre' => 'Mastering Linux Security', 'stock' => 6, 'max_borrow_days' => 14, 'langue' => 'en']);
    }

    private function livreLe(string $titre, Carbon|string $quand, array $attributs = []): Book
    {
        $book = Book::factory()->create(['titre' => $titre] + $attributs);
        $book->forceFill(['created_at' => Carbon::parse($quand)])->saveQuietly();
        return $book;
    }

    // ───────────── Événement ─────────────

    public function test_un_livre_ajoute_par_la_page_admin_declenche_l_evenement_une_fois(): void
    {
        Event::fake([LivreAjoute::class]);

        $this->ajouter()->assertCreated();

        Event::assertDispatchedTimes(LivreAjoute::class, 1);
        Event::assertDispatched(LivreAjoute::class, fn(LivreAjoute $e) => $e->origine === 'manuel' && $e->book->titre === 'Mastering Linux Security');
    }

    public function test_un_livre_refuse_ne_declenche_rien(): void
    {
        Event::fake([LivreAjoute::class]);
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/admin/books', ['titre' => '', 'stock' => -1])->assertUnprocessable();

        Event::assertNotDispatched(LivreAjoute::class);
    }

    public function test_le_webhook_est_branche_sur_l_evenement(): void
    {
        Event::fake();
        Event::assertListening(LivreAjoute::class, EnvoyerWebhookLivreAjoute::class);
    }

    // ───────────── Webhook ─────────────

    public function test_le_webhook_envoie_un_corps_signe_sans_donnees_personnelles(): void
    {
        config(['library.book_webhook.url' => 'https://hooks.example.test/livres', 'library.book_webhook.secret' => 'secret-de-test']);
        Http::fake(['hooks.example.test/*' => Http::response(['ok' => true])]);

        $this->ajouter()->assertCreated();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $r) {
            $corps = $r->body();
            $attendue = 'sha256=' . hash_hmac('sha256', $r->header('X-Hudaiki-Timestamp')[0] . '.' . $corps, 'secret-de-test');

            return $r->url() === 'https://hooks.example.test/livres'
                && $r->header('X-Hudaiki-Event')[0] === 'book.created'
                && hash_equals($attendue, $r->header('X-Hudaiki-Signature')[0])
                && $r['data']['titre'] === 'Mastering Linux Security'
                && $r['data']['stock'] === 6
                && $r['data']['origine'] === 'manuel'
                && ! str_contains($corps, 'admin.secret@example.com');
        });
    }

    public function test_sans_adresse_aucun_webhook(): void
    {
        config(['library.book_webhook.url' => '']);
        Http::fake();

        $this->ajouter()->assertCreated();

        Http::assertNothingSent();
    }

    public function test_un_webhook_en_panne_n_empeche_pas_l_ajout(): void
    {
        config(['library.book_webhook.url' => 'https://hooks.example.test/livres']);
        Http::fake(['hooks.example.test/*' => Http::response('erreur', 500)]);

        $this->ajouter()->assertCreated();

        $this->assertSame(1, Book::where('titre', 'Mastering Linux Security')->count());
        Http::assertSentCount(2); // 2 essais, puis abandon
    }

    public function test_une_adresse_non_https_est_refusee_hors_local(): void
    {
        $this->assertTrue(EnvoyerWebhookLivreAjoute::urlAutorisee('https://hooks.example.test/x'));
        $this->assertFalse(EnvoyerWebhookLivreAjoute::urlAutorisee('ftp://hooks.example.test/x'));
        $this->assertFalse(EnvoyerWebhookLivreAjoute::urlAutorisee('pas une adresse'));

        $this->app['env'] = 'production';
        $this->assertFalse(EnvoyerWebhookLivreAjoute::urlAutorisee('http://hooks.example.test/x'));
        $this->assertTrue(EnvoyerWebhookLivreAjoute::urlAutorisee('https://hooks.example.test/x'));
    }

    // ───────────── Nouveautés ─────────────

    private function catalogueDates(): void
    {
        $this->travelTo(Carbon::parse('2026-12-29 12:00:00', 'UTC'));
        $this->livreLe('Aujourd hui', now()->subHour());
        $this->livreLe('Il y a 3 jours', now()->subDays(3));
        $this->livreLe('Il y a 20 jours', now()->subDays(20));
        $this->livreLe('Il y a 40 jours', now()->subDays(40));
        $this->livreLe('Archive du jour', now()->subMinutes(5), ['statut' => 'archive']);
    }

    private function titres(string $url): array
    {
        return collect($this->getJson($url)->assertOk()->json('data'))->pluck('titre')->all();
    }

    public function test_le_catalogue_filtre_par_periode_du_plus_recent_au_plus_ancien(): void
    {
        $this->catalogueDates();

        $this->assertSame(['Aujourd hui'], $this->titres('/api/books?nouveau=jour'));
        $this->assertSame(['Aujourd hui', 'Il y a 3 jours'], $this->titres('/api/books?nouveau=semaine'));
        $this->assertSame(['Aujourd hui', 'Il y a 3 jours', 'Il y a 20 jours'], $this->titres('/api/books?nouveau=mois'));
        // Valeur inconnue ou tableau : aucun filtre, pas d'erreur
        $this->assertCount(4, $this->titres('/api/books?nouveau=annee'));
        $this->assertCount(4, $this->titres('/api/books?nouveau[]=jour'));
    }

    public function test_le_badge_nouveau_vient_du_serveur(): void
    {
        $this->catalogueDates();

        $livres = collect($this->getJson('/api/books')->assertOk()->json('data'))->pluck('est_nouveau', 'titre')->all();
        $this->assertSame(['Aujourd hui' => true, 'Il y a 3 jours' => true, 'Il y a 20 jours' => false, 'Il y a 40 jours' => false], $livres);
    }

    public function test_les_compteurs_de_nouveautes_ignorent_les_archives(): void
    {
        $this->catalogueDates();

        $this->getJson('/api/books-nouveautes')->assertOk()->assertExactJson(['jour' => 1, 'semaine' => 2, 'mois' => 3]);
    }

    public function test_aujourd_hui_suit_l_heure_de_tafraout_pas_l_utc(): void
    {
        // Fuseau à décalage fixe UTC+1 (comme Tafraout hors Ramadan) : le test ne dépend pas des données
        // de fuseaux installées sur la machine
        config(['library.timezone' => 'Etc/GMT-1']);
        // 23 h 30 UTC = 00 h 30 le lendemain à Tafraout
        $this->travelTo(Carbon::parse('2026-12-29 23:30:00', 'UTC'));
        $this->livreLe('Après minuit à Tafraout', '2026-12-29 23:10:00');
        $this->livreLe('Avant minuit à Tafraout', '2026-12-29 22:50:00');

        $this->assertSame(['Après minuit à Tafraout'], $this->titres('/api/books?nouveau=jour'));
        $this->getJson('/api/books-nouveautes')->assertJsonPath('jour', 1)->assertJsonPath('semaine', 2);
    }

    public function test_le_tri_par_defaut_met_le_dernier_livre_ajoute_en_haut_de_la_liste_admin(): void
    {
        $this->catalogueDates();
        $this->travelBack();
        $nouveau = $this->ajouter()->assertCreated()->json('id');

        $this->assertSame($nouveau, $this->getJson('/api/admin/books?statut=actifs')->assertOk()->json('data.0.id'));
    }
}

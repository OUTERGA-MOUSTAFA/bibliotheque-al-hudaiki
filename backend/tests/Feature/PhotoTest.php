<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\LoanRequest;
use App\Models\Photo;
use App\Models\User;
use App\Services\Ai\AgentTools;
use App\Services\Ai\BookRetriever;
use App\Services\Ai\ConversationMemory;
use App\Services\ImageUploader;
use App\Services\LoanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

// Photo de profil : table photos liée à users, avatars du site, image envoyée en WebP, initiales par défaut
class PhotoTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{folder: string}> */
    private array $envois = [];
    /** @var string[] */
    private array $effaces = [];

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'lecteur', 'guard_name' => 'web']);

        // Cloudinary simulé : on note les envois et les suppressions
        $envois = &$this->envois;
        $effaces = &$this->effaces;
        $this->app->instance(ImageUploader::class, new class($envois, $effaces) extends ImageUploader {
            public function __construct(private array &$envois, private array &$effaces) {}

            public function envoyer(UploadedFile $file, string $folder): array
            {
                $n = count($this->envois) + 1;
                $this->envois[] = ['folder' => $folder];

                return [
                    'url' => "https://res.cloudinary.com/moncompte/image/upload/v1/al-hudaiki/{$folder}/photo{$n}.webp",
                    'public_id' => "al-hudaiki/{$folder}/photo{$n}",
                ];
            }

            protected function detruire(string $publicId): void
            {
                $this->effaces[] = $publicId;
            }
        });
        $this->withoutDefer();
    }

    private function lecteur(): User
    {
        $u = User::factory()->create(['nom' => 'Amrani', 'prenom' => 'Sara', 'statut' => 'actif']);
        $u->assignRole('lecteur');

        return $u;
    }

    public function test_sans_photo_le_profil_n_a_pas_de_photo_initiales(): void
    {
        Sanctum::actingAs($this->lecteur());
        $this->getJson('/api/me')->assertOk()->assertJsonPath('user.photo', null);
    }

    public function test_choisir_un_avatar_du_site(): void
    {
        $user = $this->lecteur();
        Sanctum::actingAs($user);

        $this->putJson('/api/profile/photo/avatar', ['avatar' => 'palmier'])
            ->assertOk()
            ->assertExactJson(['photo' => ['type' => 'avatar', 'avatar' => 'palmier', 'url' => null]]);

        $this->assertDatabaseHas('photos', ['user_id' => $user->id, 'type' => 'avatar', 'avatar' => 'palmier']);
        $this->getJson('/api/me')->assertJsonPath('user.photo.avatar', 'palmier');
    }

    public function test_avatar_inconnu_refuse(): void
    {
        Sanctum::actingAs($this->lecteur());
        $this->putJson('/api/profile/photo/avatar', ['avatar' => '../../etc/passwd'])->assertStatus(422);
        $this->assertSame(0, Photo::count());
    }

    public function test_envoyer_sa_photo_l_enregistre_en_webp(): void
    {
        $user = $this->lecteur();
        Sanctum::actingAs($user);

        $this->post('/api/profile/photo', ['image' => UploadedFile::fake()->image('moi.png', 800, 600)], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('photo.type', 'upload')
            ->assertJsonPath('photo.url', 'https://res.cloudinary.com/moncompte/image/upload/v1/al-hudaiki/avatars/photo1.webp')
            ->assertJsonMissingPath('photo.public_id')
            ->assertJsonMissingPath('photo.user_id');

        $this->assertSame([['folder' => 'avatars']], $this->envois);
        $this->assertSame(1, $user->photo()->count());
    }

    public function test_changer_de_photo_efface_l_ancienne_de_cloudinary(): void
    {
        Sanctum::actingAs($this->lecteur());
        $image = fn () => ['image' => UploadedFile::fake()->image('moi.jpg', 300, 300)];

        $this->post('/api/profile/photo', $image(), ['Accept' => 'application/json'])->assertOk();
        $this->post('/api/profile/photo', $image(), ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(['al-hudaiki/avatars/photo1'], $this->effaces);

        // Passer à un avatar efface aussi l'image envoyée ; une seule ligne par lecteur
        $this->putJson('/api/profile/photo/avatar', ['avatar' => 'livre'])->assertOk();
        $this->assertSame(['al-hudaiki/avatars/photo1', 'al-hudaiki/avatars/photo2'], $this->effaces);
        $this->assertSame(1, Photo::count());
    }

    public function test_retirer_sa_photo_revient_aux_initiales(): void
    {
        $user = $this->lecteur();
        Sanctum::actingAs($user);
        $this->post('/api/profile/photo', ['image' => UploadedFile::fake()->image('moi.jpg', 300, 300)], ['Accept' => 'application/json']);

        $this->deleteJson('/api/profile/photo')->assertOk()->assertJsonPath('photo', null);
        $this->assertSame(0, Photo::count());
        $this->assertSame(['al-hudaiki/avatars/photo1'], $this->effaces);
    }

    public function test_fichiers_refuses(): void
    {
        Sanctum::actingAs($this->lecteur());
        $envoyer = fn (UploadedFile $f) => $this->post('/api/profile/photo', ['image' => $f], ['Accept' => 'application/json']);

        $envoyer(UploadedFile::fake()->createWithContent('moi.jpg', '<?php echo "pirate"; ?>'))->assertStatus(422);
        $envoyer(UploadedFile::fake()->image('moi.gif', 300, 300))->assertStatus(422);
        $envoyer(UploadedFile::fake()->image('enorme.jpg', 300, 300)->size(3000))->assertStatus(422);
        $envoyer(UploadedFile::fake()->image('minuscule.jpg', 20, 20))->assertStatus(422);
        $this->assertSame([], $this->envois);
    }

    public function test_un_visiteur_ne_peut_rien_changer(): void
    {
        $this->putJson('/api/profile/photo/avatar', ['avatar' => 'livre'])->assertUnauthorized();
        $this->deleteJson('/api/profile/photo')->assertUnauthorized();
    }

    public function test_supprimer_son_compte_efface_la_photo(): void
    {
        $user = $this->lecteur();
        $user->update(['password' => 'motdepasse1']);
        Sanctum::actingAs($user);
        $this->post('/api/profile/photo', ['image' => UploadedFile::fake()->image('moi.jpg', 300, 300)], ['Accept' => 'application/json']);

        $this->deleteJson('/api/me', ['password' => 'motdepasse1'])->assertNoContent();
        $this->assertSame(0, Photo::count());
        $this->assertSame(['al-hudaiki/avatars/photo1'], $this->effaces);
    }

    public function test_l_assistant_ia_ne_lit_jamais_les_photos(): void
    {
        $admin = User::factory()->create(['nom' => 'Admin', 'prenom' => 'Ali', 'statut' => 'actif']);
        $admin->assignRole('admin');
        $lecteur = $this->lecteur();
        $lecteur->photo()->create(['type' => 'upload', 'url' => 'https://res.cloudinary.com/x/secret.webp', 'public_id' => 'al-hudaiki/avatars/secret']);
        $book = Book::factory()->create(['stock' => 2]);
        LoanRequest::create(['user_id' => $lecteur->id, 'book_id' => $book->id, 'borrow_days' => 7, 'statut' => LoanRequest::EN_ATTENTE]);

        $memoire = app(ConversationMemory::class);
        $outils = new AgentTools($admin, true, app(BookRetriever::class), app(LoanService::class), $memoire->conversation($admin), $memoire, 'admin_requests');

        $sorties = json_encode([
            $outils->executer('list_pending_requests', []),
            $outils->executer('find_reader', ['query' => 'Amrani']),
            $outils->executer('list_loans', []),
        ]);
        $this->assertStringNotContainsString('secret.webp', $sorties);
        $this->assertStringNotContainsString('photo', $sorties);
    }

    public function test_l_export_des_donnees_contient_la_photo(): void
    {
        Sanctum::actingAs($this->lecteur());
        $this->putJson('/api/profile/photo/avatar', ['avatar' => 'lune']);
        $this->getJson('/api/me/export')->assertOk()->assertJsonPath('photo_profil.avatar', 'lune');
    }
}

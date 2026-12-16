<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\User;
use App\Services\ImageUploader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

// Modification de la couverture d'un livre depuis l'admin (POST multipart + _method=PUT)
class BookImageUpdateTest extends TestCase
{
    use RefreshDatabase;

    private array $envoyes = [];

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $envoyes = &$this->envoyes;
        $this->app->instance(ImageUploader::class, new class($envoyes) extends ImageUploader {
            public function __construct(private array &$envoyes) {}

            public function upload(UploadedFile $file, string $folder): string
            {
                $this->envoyes[] = $folder;
                return "https://res.cloudinary.com/test/image/upload/v1/al-hudaiki/{$folder}/nouvelle.jpg";
            }

            protected function detruire(string $publicId): void {}
        });

        $admin = User::factory()->create(['nom' => 'A', 'prenom' => 'Admin', 'statut' => 'actif']);
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);
    }

    private function modifier(Book $book, array $data)
    {
        return $this->post("/api/admin/books/{$book->id}", ['_method' => 'PUT', 'titre' => $book->titre, 'stock' => $book->stock] + $data, ['Accept' => 'application/json']);
    }

    public function test_l_admin_remplace_la_couverture(): void
    {
        $book = Book::factory()->create();

        $this->modifier($book, ['image' => UploadedFile::fake()->image('couverture.webp', 800, 1200)])
            ->assertOk()
            ->assertJsonPath('image', 'https://res.cloudinary.com/test/image/upload/v1/al-hudaiki/books/nouvelle.jpg');

        $this->assertSame(['books'], $this->envoyes);
    }

    public function test_modifier_sans_image_garde_la_couverture(): void
    {
        $book = Book::factory()->create(['image' => 'https://images.unsplash.com/photo-1']);

        $this->putJson("/api/admin/books/{$book->id}", ['titre' => 'Nouveau titre'])->assertOk();

        $this->assertSame('https://images.unsplash.com/photo-1', $book->fresh()->image);
        $this->assertSame([], $this->envoyes);
    }

    public function test_un_svg_est_refuse(): void
    {
        $book = Book::factory()->create();
        $svg = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

        $this->modifier($book, ['image' => $svg])->assertStatus(422)->assertJsonValidationErrors('image');
        $this->assertSame([], $this->envoyes);
    }

    public function test_un_faux_fichier_image_est_refuse(): void
    {
        $book = Book::factory()->create();
        $faux = UploadedFile::fake()->createWithContent('photo.jpg', '<?php echo "pirate"; ?>');

        $this->modifier($book, ['image' => $faux])->assertStatus(422)->assertJsonValidationErrors('image');
    }

    public function test_une_image_trop_lourde_ou_trop_petite_est_refusee(): void
    {
        $book = Book::factory()->create();

        $this->modifier($book, ['image' => UploadedFile::fake()->image('enorme.jpg', 1000, 1400)->size(6000)])->assertStatus(422);
        $this->modifier($book, ['image' => UploadedFile::fake()->image('minuscule.jpg', 40, 60)])->assertStatus(422);
        $this->assertSame([], $this->envoyes);
    }
}

<?php

namespace App\Models;

use App\Models\Concerns\LibereImageCloudinary;
use App\Services\Ai\BookIndexer;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Book extends Model
{
    /** @use HasFactory<\Database\Factories\BookFactory> */
    use HasFactory, SoftDeletes, LibereImageCloudinary;

    // Couverture affichée quand l'admin n'a pas envoyé d'image
    public const IMAGE_PAR_DEFAUT = 'https://images.unsplash.com/photo-1544947950-fa07a98d237f?q=80&w=800&auto=format&fit=crop';

    protected function champImageCloudinary(): string
    {
        return 'image';
    }

    // Champs qui décrivent le livre pour l'assistant IA : s'ils changent, le livre est réindexé
    private const CHAMPS_INDEXES = ['titre', 'description', 'resume', 'langue', 'categorie_id', 'nombre_pages', 'themes', 'personnes', 'lieux', 'periodes'];

    protected static function booted(): void
    {
        // Réindexation (RAG) après l'envoi de la réponse : l'admin n'attend pas Gemini
        static::saved(function (Book $book) {
            if (config('ai.enabled') && ($book->wasRecentlyCreated || $book->wasChanged(self::CHAMPS_INDEXES))) {
                defer(fn() => app(BookIndexer::class)->indexer($book));
            }
        });

        // Livre supprimé (suppression douce, il reste lisible dans l'historique des prêts) :
        // il reprend la couverture par défaut, et ce changement d'image efface l'ancienne de Cloudinary
        static::deleted(function (Book $book) {
            if (! $book->isForceDeleting() && $book->image !== self::IMAGE_PAR_DEFAUT) {
                $book->image = self::IMAGE_PAR_DEFAUT;
                $book->save();
            }
        });
    }

    protected $fillable = [
        'titre',
        'slug',
        'description',
        'resume',
        'nombre_pages',
        'langue',
        'stock',
        'categorie_id',
        'statut',
        'themes',
        'personnes',
        'lieux',
        'periodes',
        'image',
        'note_moyenne',
        'nb_favoris',
        'nb_emprunts',
        'max_borrow_days',
        'age_restriction',
    ];

    // « est_nouveau » : arrivé ces 7 derniers jours (badge « Nouveau » sur le site et dans l'admin),
    // calculé par le serveur avec la même horloge que les filtres de nouveautés
    protected $appends = ['est_nouveau'];

    protected function estNouveau(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::get(
            fn() => $this->created_at !== null && $this->created_at->greaterThanOrEqualTo(self::debutNouveautes('semaine'))
        );
    }

    protected $casts = [
        'themes' => 'array',
        'personnes' => 'array',
        'lieux' => 'array',
        'periodes' => 'array',
        'note_moyenne' => 'float', // 👈 ZID HAD L'ASTOR
        'nb_favoris' => 'integer', // 👈 ZID HAD L'ASTOR
        'nb_emprunts' => 'integer', // 👈 ZID HAD L'ASTOR
    ];

    public function categorie()
    {
        return $this->belongsTo(Category::class, 'categorie_id'); // 👈 Nfs l'7aja hna
    }
    public function loans()
    {
        return $this->hasMany(Loan::class);
    }
    public function reviews()
    {
        return $this->hasMany(Review::class);
    }
    public function favorites()
    {
        return $this->hasMany(Favorite::class);
    }
    public function loanRequests()
    {
        return $this->hasMany(LoanRequest::class);
    }

    // Nouveautés : « jour » = depuis minuit à Tafraout, « semaine » = 7 derniers jours, « mois » = 30 derniers jours
    public const PERIODES_NOUVEAUTES = ['jour', 'semaine', 'mois'];

    public static function debutNouveautes(string $periode): ?\Carbon\CarbonImmutable
    {
        $maintenant = \Carbon\CarbonImmutable::now(config('library.timezone', 'Africa/Casablanca'));

        return match ($periode) {
            'jour' => $maintenant->startOfDay()->utc(),
            'semaine' => $maintenant->subDays(7)->utc(),
            'mois' => $maintenant->subDays(30)->utc(),
            default => null,
        };
    }

    // Livres ajoutés pendant la période (une période inconnue ne filtre rien)
    public function scopeNouveautes($q, string $periode)
    {
        $debut = self::debutNouveautes($periode);

        return $debut ? $q->where('created_at', '>=', $debut) : $q;
    }

    public function scopeDisponible($q)
    {
        return $q->where('stock', '>', 0)->where('statut', 'disponible');
    }
    public function scopePopulaire($q)
    {
        return $q->orderByDesc('nb_emprunts');
    }
}

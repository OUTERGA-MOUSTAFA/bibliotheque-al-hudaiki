<?php

namespace App\Services;

use App\Events\LivreAjoute;
use App\Models\Book;
use App\Models\Category;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

// Gestion du catalogue (livres, exemplaires, catégories) partagée par les pages admin et l'assistant IA :
// mêmes règles de validation, mêmes slugs, mêmes statuts. L'assistant ne peut donc rien créer
// que la page « Livres » refuserait.
class CatalogueService
{
    public const LANGUES = ['ar', 'fr', 'en'];
    public const MAX_EXEMPLAIRES_AJOUTES = 100;

    // Règles d'un nouveau livre (sans l'image, envoyée seulement par la page admin)
    public static function reglesLivre(): array
    {
        return [
            'titre' => 'required|string|max:255',
            'description' => 'nullable|string|max:555',
            'resume' => 'nullable|string|max:1200',
            'nombre_pages' => 'nullable|integer|min:1',
            'langue' => 'nullable|string|max:5',
            'stock' => 'required|integer|min:0',
            'max_borrow_days' => 'required|integer|min:1|max:365',
            'age_restriction' => 'nullable|integer|min:0|max:120',
            'categorie_id' => 'nullable|exists:categories,id',
        ];
    }

    // Règles d'une catégorie : nom et description en français et en arabe, au moins un des deux noms
    public static function reglesCategorie(bool $creation = true): array
    {
        $nom = $creation ? 'required_without_all:nom_ar,nom' : 'sometimes';

        return [
            'nom_fr' => "$nom|nullable|string|max:255",
            'nom_ar' => 'nullable|string|max:255',
            'nom' => 'nullable|string|max:255',
            'description_fr' => 'nullable|string|max:1000',
            'description_ar' => 'nullable|string|max:1000',
        ];
    }

    /** Valide les données d'un livre ; renvoie les données propres (lève ValidationException sinon) */
    public function validerLivre(array $donnees): array
    {
        // array_merge : la règle de langue plus stricte REMPLACE celle de la page (« + » la garderait)
        $donnees = Validator::make($donnees, array_merge(self::reglesLivre(), ['langue' => 'nullable|in:' . implode(',', self::LANGUES)]))->validate();
        $donnees['langue'] ??= 'ar';

        return $donnees;
    }

    // Modification d'un livre par l'assistant : mêmes règles que la page « Livres » (champs facultatifs)
    public function validerModification(array $donnees): array
    {
        $regles = collect(self::reglesLivre())
            ->map(fn($r) => 'sometimes|' . str_replace('required|', '', $r))
            ->all();
        $regles['titre'] = 'sometimes|required|string|max:255';
        $regles['langue'] = 'sometimes|in:' . implode(',', self::LANGUES);

        return Validator::make($donnees, $regles)->validate();
    }

    // Applique une modification validée : nouveau slug si le titre change, le statut suit le stock
    // (un livre archivé reste archivé)
    public function modifierLivre(Book $book, array $donnees): Book
    {
        if (isset($donnees['titre']) && $donnees['titre'] !== $book->titre) {
            $donnees['slug'] = self::slugLivre($donnees['titre'], $book->id);
        }
        if (isset($donnees['stock']) && $book->statut !== 'archive') {
            $donnees['statut'] = $donnees['stock'] > 0 ? 'disponible' : 'emprunte';
        }
        $book->update($donnees);

        return $book->fresh();
    }

    // $origine : « manuel » (page « Livres ») ou « assistant » (après le « oui » de l'admin dans le chat).
    // L'événement LivreAjoute part après l'enregistrement (webhook, etc.).
    // Modification d'un livre sous verrou, sans écraser un stock changé entre-temps.
    // $stockInitial : le stock que l'admin avait sous les yeux en ouvrant le formulaire (ou au moment où
    // l'assistant a préparé la modification). Pendant ce temps, un prêt, un retour ou un autre admin a pu
    // changer le stock :
    //  - l'admin n'a pas touché au stock (même valeur qu'au départ) → le stock actuel est gardé ;
    //  - il l'a changé, mais le stock actuel n'est plus celui de départ → refus (409), il doit revoir le chiffre.
    public function modifierSansConflit(int $bookId, array $donnees, mixed $stockInitial = null): Book
    {
        return DB::transaction(function () use ($bookId, $donnees, $stockInitial) {
            $book = Book::lockForUpdate()->findOrFail($bookId);

            if (array_key_exists('stock', $donnees) && is_numeric($stockInitial)) {
                if ((int) $donnees['stock'] === (int) $stockInitial) {
                    unset($donnees['stock']);
                } elseif ((int) $book->stock !== (int) $stockInitial) {
                    abort(409, __('Le stock de ce livre a changé pendant votre modification (:stock exemplaires maintenant). Vérifiez le nombre puis enregistrez de nouveau.', ['stock' => $book->stock]));
                }
            }

            return $this->modifierLivre($book, $donnees);
        });
    }

    public function creerLivre(array $donnees, ?string $image = null, string $origine = 'manuel'): Book
    {
        $donnees['slug'] = self::slugLivre($donnees['titre']);
        $donnees['langue'] ??= 'ar';
        $donnees['statut'] = $donnees['stock'] > 0 ? 'disponible' : 'emprunte';
        $donnees['image'] = $image ?? Book::IMAGE_PAR_DEFAUT;

        $book = Book::create($donnees);
        LivreAjoute::dispatch($book, in_array($origine, LivreAjoute::ORIGINES, true) ? $origine : 'manuel');

        return $book;
    }

    // Nouveaux exemplaires reçus : le stock augmente, un livre « emprunté » redevient disponible
    // (un livre archivé reste archivé)
    public function ajouterExemplaires(Book $book, int $nombre): Book
    {
        if ($nombre < 1 || $nombre > self::MAX_EXEMPLAIRES_AJOUTES) {
            abort(422, __('Nombre d\'exemplaires invalide (1 à :max).', ['max' => self::MAX_EXEMPLAIRES_AJOUTES]));
        }

        return DB::transaction(function () use ($book, $nombre) {
            $book = Book::lockForUpdate()->findOrFail($book->id);
            $book->increment('stock', $nombre);
            if ($book->statut === 'emprunte' && $book->stock > 0) {
                $book->update(['statut' => 'disponible']);
            }

            return $book->fresh();
        });
    }

    // « Supprimer » un livre = l'archiver : il disparaît du catalogue public, reste visible dans
    // /admin/archives et peut être restauré. Les prêts en cours ne sont pas touchés.
    public function archiverLivre(Book $book): Book
    {
        if ($book->statut === 'archive') {
            abort(422, __('Ce livre est déjà archivé.'));
        }
        $book->update(['statut' => 'archive']);

        return $book;
    }

    public function validerCategorie(array $donnees): array
    {
        $donnees = Validator::make($donnees, self::reglesCategorie())->validate();
        $donnees['nom_fr'] ??= $donnees['nom'] ?? null;
        unset($donnees['nom']);

        return $donnees;
    }

    public function creerCategorie(array $donnees): Category
    {
        $donnees['slug'] = self::slugCategorie(self::nomPourSlug($donnees));
        $donnees['statut'] = 'actif';

        return Category::create($donnees);
    }

    public static function nomPourSlug(array $donnees): string
    {
        return $donnees['nom_fr'] ?? null ?: ($donnees['nom_ar'] ?? null ?: ($donnees['nom'] ?? ''));
    }

    public static function slugLivre(string $titre, ?int $ignoreId = null): string
    {
        return self::slugUnique(Book::withTrashed(), Str::slug($titre) ?: 'livre', $ignoreId);
    }

    public static function slugCategorie(string $nom, ?int $ignoreId = null): string
    {
        return self::slugUnique(Category::query(), Str::slug($nom) ?: 'categorie', $ignoreId);
    }

    private static function slugUnique($requete, string $base, ?int $ignoreId): string
    {
        $slug = $base;
        $i = 2;
        while ((clone $requete)->where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = "{$base}-{$i}";
            $i++;
        }

        return $slug;
    }
}

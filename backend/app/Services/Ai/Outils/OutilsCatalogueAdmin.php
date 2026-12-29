<?php

namespace App\Services\Ai\Outils;

use App\Models\Book;
use App\Models\Category;
use App\Models\LoanRequest;
use App\Services\CatalogueService;
use Illuminate\Validation\ValidationException;

// Outils de l'admin pour le catalogue : livres, exemplaires, catégories, modifications.
// Partie de AgentTools (mêmes propriétés et utilitaires : $this->user, $this->admin, $this->loans…).
trait OutilsCatalogueAdmin
{
    private function listCategories(): array
    {
        return ['categories' => Category::orderBy('id')->get(['id', 'nom_fr', 'nom_ar', 'statut'])
            ->map(fn(Category $c) => ['categorie_id' => $c->id, 'nom_fr' => $c->nom_fr, 'nom_ar' => $c->nom_ar, 'archived' => $c->statut === 'archive'])
            ->all()];
    }

    private function prepareCreateBook(array $args): array
    {
        $donnees = array_filter([
            'titre' => is_string($args['titre'] ?? null) ? trim($args['titre']) : null,
            'langue' => $args['langue'] ?? null,
            'stock' => $args['stock'] ?? null,
            'categorie_id' => $args['categorie_id'] ?? null,
            'max_borrow_days' => $args['max_borrow_days'] ?? 14,
            'description' => is_string($args['description'] ?? null) ? trim($args['description']) : null,
            'nombre_pages' => $args['nombre_pages'] ?? null,
            'age_restriction' => $args['age_restriction'] ?? null,
        ], fn($v) => $v !== null && $v !== '');

        try {
            $donnees = app(CatalogueService::class)->validerLivre($donnees);
        } catch (ValidationException $e) {
            return ['status' => 'invalid', 'errors' => $e->errors()];
        }

        // Doublon probable : titre très proche déjà au catalogue (archives comprises)
        $proches = Book::whereLike('titre', '%' . str_replace(['%', '_'], ['\%', '\_'], $donnees['titre']) . '%')
            ->limit(5)->get(['id', 'titre', 'stock', 'statut'])->toArray();
        $categorie = isset($donnees['categorie_id']) ? Category::find($donnees['categorie_id']) : null;

        return $this->proposer('create_book', $donnees,
            "create the book \"{$donnees['titre']}\" ({$donnees['langue']}), {$donnees['stock']} copies, category " . ($categorie ? "#{$categorie->id} {$categorie->nom_fr} / {$categorie->nom_ar}" : 'none') . ", max {$donnees['max_borrow_days']} days",
            ['book' => $donnees, 'category' => $categorie ? ['nom_fr' => $categorie->nom_fr, 'nom_ar' => $categorie->nom_ar] : null,
                'similar_existing_books' => $proches, 'note_image' => 'The cover can be added later on the Books page.']);
    }

    private function prepareAddCopies(int $id, mixed $nombre): array
    {
        $book = $this->trouverLivre($id);
        if (! $book) {
            return ['status' => 'not_possible', 'reason' => 'Book not found'];
        }
        $nombre = is_numeric($nombre) ? (int) $nombre : 0;
        if ($nombre < 1 || $nombre > CatalogueService::MAX_EXEMPLAIRES_AJOUTES) {
            return ['status' => 'invalid', 'reason' => 'copies must be between 1 and ' . CatalogueService::MAX_EXEMPLAIRES_AJOUTES];
        }
        $this->afficherLivres([$book]);

        return $this->proposer('add_copies', ['book_id' => $book->id, 'copies' => $nombre],
            "add {$nombre} copies to #{$book->id} {$book->titre} (stock {$book->stock} → " . ($book->stock + $nombre) . ')',
            ['book' => $book->titre, 'stock_now' => (int) $book->stock, 'stock_after' => $book->stock + $nombre]);
    }

    private function prepareArchive(int $id): array
    {
        $book = $this->trouverLivre($id);
        if (! $book) {
            return ['status' => 'not_possible', 'reason' => 'Book not found'];
        }
        if ($book->statut === 'archive') {
            return ['status' => 'not_possible', 'reason' => 'This book is already archived'];
        }
        $this->afficherLivres([$book]);
        $prets = $book->loans()->enCours()->count();
        $demandes = LoanRequest::enAttente()->where('book_id', $book->id)->count();

        return $this->proposer('archive_book', ['book_id' => $book->id],
            "archive #{$book->id} {$book->titre} (hidden from readers, restorable from Archives)",
            ['book' => $book->titre, 'active_loans_kept' => $prets, 'pending_requests_that_will_fail' => $demandes]);
    }

    private function prepareCreateCategory(array $args): array
    {
        $donnees = array_filter(array_map(fn($v) => is_string($v) ? trim($v) : $v, [
            'nom_fr' => $args['nom_fr'] ?? null,
            'nom_ar' => $args['nom_ar'] ?? null,
            'description_fr' => $args['description_fr'] ?? null,
            'description_ar' => $args['description_ar'] ?? null,
        ]), fn($v) => $v !== null && $v !== '');

        try {
            $donnees = app(CatalogueService::class)->validerCategorie($donnees);
        } catch (ValidationException $e) {
            return ['status' => 'invalid', 'errors' => $e->errors()];
        }
        $existe = Category::where(fn($q) => $q
            ->when($donnees['nom_fr'] ?? null, fn($q, $fr) => $q->orWhereLike('nom_fr', $fr))
            ->when($donnees['nom_ar'] ?? null, fn($q, $ar) => $q->orWhere('nom_ar', $ar)))
            ->first(['id', 'nom_fr', 'nom_ar']);
        if ($existe) {
            return ['status' => 'not_possible', 'reason' => 'A category with this name already exists', 'category' => $existe->toArray()];
        }

        return $this->proposer('create_category', $donnees,
            'create the category "' . ($donnees['nom_fr'] ?? '') . '" / "' . ($donnees['nom_ar'] ?? '') . '"', ['category' => $donnees]);
    }

    private const CHAMPS_MODIFIABLES = ['titre', 'langue', 'categorie_id', 'description', 'resume', 'max_borrow_days', 'age_restriction', 'nombre_pages', 'stock'];

    private function prepareUpdateBook(array $args, array $origine = []): array
    {
        $book = $this->trouverLivre((int) ($args['book_id'] ?? 0));
        if (! $book) {
            return ['status' => 'not_possible', 'reason' => 'Book not found'];
        }
        $changes = array_filter(
            array_map(fn($v) => is_string($v) ? trim($v) : $v, array_intersect_key($args, array_flip(self::CHAMPS_MODIFIABLES))),
            fn($v) => $v !== null && $v !== '',
        );
        try {
            $changes = app(CatalogueService::class)->validerModification($changes);
        } catch (ValidationException $e) {
            return ['status' => 'invalid', 'errors' => $e->errors()];
        }
        // Seuls les champs qui changent vraiment
        $changes = array_filter($changes, fn($v, $k) => (string) $book->{$k} !== (string) $v, ARRAY_FILTER_USE_BOTH);
        if (! $changes) {
            return ['status' => 'not_possible', 'reason' => 'Nothing to change: give the new values (title, language, category, description, max days, age, pages or stock).'];
        }
        $this->afficherLivres([$book]);
        $avantApres = collect($changes)->map(fn($v, $k) => ['from' => $book->{$k}, 'to' => $v])->all();
        $doublon = isset($changes['titre'])
            ? Book::where('id', '!=', $book->id)->whereLike('titre', str_replace(['%', '_'], ['\%', '\_'], $changes['titre']))->first(['id', 'titre', 'statut'])
            : null;

        // stock_initial : au « oui », un stock changé entre-temps (prêt, retour) n'est pas écrasé
        return $this->proposer('update_book', ['book_id' => $book->id, 'changes' => $changes]
            + (isset($changes['stock']) ? ['stock_initial' => (int) $book->stock] : [])
            + ($origine ? ['origine' => array_intersect_key($origine, $changes)] : []),
            "update #{$book->id} {$book->titre}: " . collect($avantApres)->map(fn($c, $k) => "{$k} " . json_encode($c['from'], JSON_UNESCAPED_UNICODE) . ' → ' . json_encode($c['to'], JSON_UNESCAPED_UNICODE))->implode(', '),
            ['book' => $book->titre, 'changes' => $avantApres, 'other_book_with_same_title' => $doublon?->toArray()]);
    }
}

<?php

namespace App\Services\Ai\Outils;

use App\Models\Book;
use App\Models\LoanRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Services\Ai\BookIndexer;

// Outils de recherche communs au lecteur et à l'admin : chercher, détailler, disponibilité, nouveautés, recommandations.
// Partie de AgentTools (mêmes propriétés et utilitaires : $this->user, $this->admin, $this->loans…).
trait OutilsCatalogue
{
    private function searchBooks(array $args): array
    {
        $livres = $this->retriever->rechercher(
            (string) ($args['query'] ?? ''),
            ['langue' => $args['langue'] ?? null, 'disponible' => ($args['only_available'] ?? false) === true],
            avecArchives: $this->admin,
        );

        $this->afficherLivres($livres->all());

        return ['count' => $livres->count(), 'books' => $livres->map(fn(Book $b) => self::resumeLivre($b))->all()];
    }

    private function getBook(int $id): array
    {
        $book = $this->trouverLivre($id);
        if (! $book) {
            return ['error' => 'Book not found'];
        }
        $this->afficherLivres([$book]);

        return self::resumeLivre($book) + [
            'resume' => Str::limit((string) $book->resume, 700),
            'nombre_pages' => $book->nombre_pages,
            'note_moyenne' => $book->note_moyenne,
            'nb_emprunts' => $book->nb_emprunts,
        ];
    }

    private function checkAvailability(int $id): array
    {
        $book = $this->trouverLivre($id);
        if (! $book) {
            return ['error' => 'Book not found'];
        }

        $data = [
            'book_id' => $book->id,
            'titre' => $book->titre,
            'copies_available' => max(0, (int) $book->stock),
            'can_be_borrowed_now' => $book->stock > 0 && $book->statut !== 'archive',
            'statut' => $book->statut,
        ];

        if ($this->admin) {
            $data['active_loans'] = $book->loans()->enCours()->count();
            $data['pending_requests'] = LoanRequest::enAttente()->where('book_id', $book->id)->count();
        }

        return $data;
    }

    // Recommandations : un souhait décrit → recherche par le sens ; sinon les goûts (prêts, favoris).
    // Les livres déjà lus sont écartés, ceux disponibles passent en premier.
    // Nouveautés : les mêmes périodes que la page d'accueil (Book::nouveautes). Si rien n'est arrivé,
    // le dernier livre ajouté est donné avec sa date : l'agent ne peut pas inventer de nouveauté.
    private function newBooks(mixed $periode, mixed $langue): array
    {
        $periode = ['today' => 'jour', 'week' => 'semaine', 'month' => 'mois'][$periode] ?? 'semaine';
        $langue = in_array($langue, ['ar', 'fr', 'en'], true) ? $langue : null;
        $fuseau = config('library.timezone', 'Africa/Casablanca');

        $requete = Book::with('categorie')->where('statut', '!=', 'archive')
            ->nouveautes($periode)
            ->when($langue, fn($q) => $q->where('langue', $langue));
        $total = (clone $requete)->count();
        $livres = $requete->latest()->limit(8)->get();
        $this->afficherLivres($livres->all());

        $resultat = [
            'period' => ['jour' => 'today', 'semaine' => 'last 7 days', 'mois' => 'last 30 days'][$periode],
            'since' => Book::debutNouveautes($periode)->setTimezone($fuseau)->toDateString(),
            'count' => $total,
            'books' => $livres->map(fn(Book $b) => self::resumeLivre($b) + [
                'added_on' => $b->created_at?->setTimezone($fuseau)->toDateString(),
            ])->all(),
        ];
        if ($total === 0) {
            $dernier = Book::where('statut', '!=', 'archive')->when($langue, fn($q) => $q->where('langue', $langue))->latest()->first();
            $resultat['note'] = 'No book was added in this period. Say so.';
            $resultat['latest_added'] = $dernier ? ['titre' => $dernier->titre, 'added_on' => $dernier->created_at?->setTimezone($fuseau)->toDateString()] : null;
        }

        return $resultat;
    }

    private function recommend(mixed $base, mixed $langue): array
    {
        $langue = in_array($langue, ['ar', 'fr', 'en'], true) ? $langue : null;
        $lus = $this->user->loans()->pluck('book_id')
            ->merge($this->user->favorites()->pluck('book_id'))
            ->unique()->values();

        $base = is_string($base) && trim($base) !== '' ? mb_substr(trim($base), 0, 200) : null;
        $livres = $base
            ? $this->retriever->rechercher($base, ['langue' => $langue], limite: 10)
            : $this->selonLesGouts($lus, $langue);

        $livres = $livres->reject(fn(Book $b) => $lus->contains($b->id))
            ->sortByDesc(fn(Book $b) => $b->stock > 0)
            ->take(5)->values();
        $this->afficherLivres($livres->all());

        return [
            'based_on' => $base ?? ($lus->isNotEmpty() ? 'reading history (loans and favorites)' : 'most borrowed books (no history yet)'),
            'count' => $livres->count(),
            'books' => $livres->map(fn(Book $b) => self::resumeLivre($b))->all(),
        ];
    }

    private function selonLesGouts(Collection $lus, ?string $langue): Collection
    {
        $ids = [];
        // Le livre « moyen » des lectures de l'utilisateur (pgvector), puis ses plus proches voisins
        if ($lus->isNotEmpty() && BookIndexer::disponible()) {
            try {
                $marques = implode(',', array_fill(0, $lus->count(), '?'));
                $ids = DB::table('book_embeddings as e')
                    ->join('books as b', 'b.id', '=', 'e.book_id')
                    ->whereNull('b.deleted_at')->where('b.statut', '!=', 'archive')
                    ->whereNotIn('b.id', $lus->all())
                    ->when($langue, fn($q) => $q->where('b.langue', $langue))
                    ->orderByRaw("e.embedding <=> (SELECT AVG(embedding) FROM book_embeddings WHERE book_id IN ({$marques}))", $lus->all())
                    ->limit(10)->pluck('b.id')->all();
            } catch (\Throwable $e) {
                $ids = [];
            }
        }
        // Sans vecteurs : les mêmes catégories, puis les plus empruntés
        if (! $ids) {
            $categories = Book::whereIn('id', $lus->all())->whereNotNull('categorie_id')->pluck('categorie_id')->unique();
            $ids = Book::where('statut', '!=', 'archive')
                ->whereNotIn('id', $lus->all())
                ->when($langue, fn($q) => $q->where('langue', $langue))
                ->when($categories->isNotEmpty(), fn($q) => $q->orderByRaw('CASE WHEN categorie_id IN (' . $categories->map(fn($c) => (int) $c)->implode(',') . ') THEN 0 ELSE 1 END'))
                ->orderByDesc('nb_emprunts')
                ->limit(10)->pluck('id')->all();
        }
        $livres = Book::with('categorie')->whereIn('id', $ids)->get()->keyBy('id');

        return collect($ids)->map(fn($id) => $livres[$id] ?? null)->filter()->values();
    }
}

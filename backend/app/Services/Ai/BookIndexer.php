<?php

namespace App\Services\Ai;

use App\Models\Book;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

// Indexation des livres pour la recherche sémantique (RAG) : chaque livre devient un texte,
// puis un vecteur stocké dans book_embeddings. Un hash du texte évite de payer
// un nouvel appel à Gemini quand rien n'a changé.
class BookIndexer
{
    public function __construct(private GeminiClient $gemini) {}

    // pgvector installé et table créée ? (résultat gardé 10 min)
    public static function disponible(): bool
    {
        return Cache::remember('ai.book_embeddings.exists', 600, fn() => Schema::hasTable('book_embeddings'));
    }

    // Texte décrivant le livre : c'est ce que le modèle « comprend » pour le retrouver
    public function document(Book $book): string
    {
        $book->loadMissing('categorie');
        $categorie = $book->categorie;

        $lignes = array_filter([
            "Titre : {$book->titre}",
            $categorie ? 'Catégorie : ' . collect([$categorie->nom_fr, $categorie->nom_ar])->filter()->unique()->implode(' / ') : null,
            'Langue : ' . match ($book->langue) { 'ar' => 'arabe', 'fr' => 'français', 'en' => 'anglais', default => (string) $book->langue },
            $book->nombre_pages ? "Pages : {$book->nombre_pages}" : null,
            $book->description ? "Description : {$book->description}" : null,
            $book->resume ? "Résumé : {$book->resume}" : null,
            $this->liste('Thèmes', $book->themes),
            $this->liste('Personnes', $book->personnes),
            $this->liste('Lieux', $book->lieux),
            $this->liste('Périodes', $book->periodes),
        ]);

        return implode("\n", $lignes);
    }

    // Indexe un livre (ou le retire s'il est supprimé). Ne lève jamais d'erreur :
    // un échec de Gemini ne doit pas bloquer l'enregistrement d'un livre par l'admin.
    public function indexer(Book $book, bool $forcer = false): bool
    {
        if (! config('ai.enabled') || ! self::disponible()) {
            return false;
        }

        try {
            if ($book->trashed()) {
                DB::table('book_embeddings')->where('book_id', $book->id)->delete();
                return false;
            }

            return $this->indexerLot(collect([$book]), $forcer) > 0;
        } catch (\Throwable $e) {
            Log::warning('Indexation IA du livre échouée', ['book_id' => $book->id, 'error' => $e->getMessage()]);
            return false;
        }
    }

    // Indexe plusieurs livres en un seul appel à Gemini. Renvoie le nombre de livres (ré)indexés.
    public function indexerLot(Collection $books, bool $forcer = false): int
    {
        $modele = config('ai.gemini.embedding_model');
        $existants = DB::table('book_embeddings')
            ->whereIn('book_id', $books->pluck('id'))
            ->pluck('content_hash', 'book_id');

        $aFaire = $books->map(function (Book $book) use ($modele) {
            $texte = $this->document($book);
            return ['book' => $book, 'texte' => $texte, 'hash' => hash('sha256', $modele . "\n" . $texte)];
        })->filter(fn($l) => $forcer || ($existants[$l['book']->id] ?? null) !== $l['hash'])->values();

        if ($aFaire->isEmpty()) {
            return 0;
        }

        $vecteurs = $this->gemini->embedMany(
            $aFaire->map(fn($l) => ['text' => $l['texte'], 'title' => $l['book']->titre])->all(),
            'RETRIEVAL_DOCUMENT'
        );

        $faits = 0;
        foreach ($aFaire as $i => $l) {
            if (count($vecteurs[$i] ?? []) !== (int) config('ai.embedding_dimensions')) {
                continue;
            }
            DB::statement(
                'INSERT INTO book_embeddings (book_id, embedding, content_hash, model, created_at, updated_at)
                 VALUES (?, ?::vector, ?, ?, NOW(), NOW())
                 ON CONFLICT (book_id) DO UPDATE SET embedding = EXCLUDED.embedding,
                    content_hash = EXCLUDED.content_hash, model = EXCLUDED.model, updated_at = NOW()',
                [$l['book']->id, self::litteral($vecteurs[$i]), $l['hash'], $modele]
            );
            $faits++;
        }

        return $faits;
    }

    // Vecteur PHP → littéral pgvector « [0.1,0.2,…] »
    public static function litteral(array $vecteur): string
    {
        return '[' . implode(',', array_map(fn($x) => sprintf('%.7F', $x), $vecteur)) . ']';
    }

    private function liste(string $label, mixed $valeurs): ?string
    {
        return is_array($valeurs) && $valeurs ? "{$label} : " . implode(', ', $valeurs) : null;
    }
}

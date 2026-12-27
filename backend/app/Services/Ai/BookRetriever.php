<?php

namespace App\Services\Ai;

use App\Support\Like;
use App\Models\Book;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Étape « Retrieval » du RAG : retrouve les livres pertinents pour une question.
// Recherche hybride = sens (vecteurs pgvector) + mots exacts (ILIKE), fusionnés par
// Reciprocal Rank Fusion : un titre tapé exactement remonte, une question vague aussi.
class BookRetriever
{
    public function __construct(private GeminiClient $gemini) {}

    /**
     * @param array{langue?: ?string, disponible?: ?bool, categorie_id?: ?int} $filtres
     * @return Collection<int, Book>
     */
    public function rechercher(string $question, array $filtres = [], bool $avecArchives = false, ?int $limite = null): Collection
    {
        $limite ??= (int) config('ai.retrieval_limit', 6);
        $question = mb_substr(trim($question), 0, 300);

        $semantique = $question !== '' ? $this->parSens($question, $filtres, $avecArchives, $limite * 2) : [];
        $motsCles = $this->parMotsCles($question, $filtres, $avecArchives, $limite * 2);

        // Fusion RRF : score = Σ 1 / (60 + rang)
        $scores = [];
        foreach ([$semantique, $motsCles] as $liste) {
            foreach (array_values($liste) as $rang => $id) {
                $scores[$id] = ($scores[$id] ?? 0) + 1 / (60 + $rang);
            }
        }
        arsort($scores);
        $ids = array_slice(array_keys($scores), 0, $limite);

        if (! $ids) {
            return collect();
        }

        $livres = Book::with('categorie')->whereIn('id', $ids)->get()->keyBy('id');

        return collect($ids)->map(fn($id) => $livres[$id] ?? null)->filter()->values();
    }

    // Identifiants des livres les plus proches par le sens (vide si pgvector ou Gemini indisponible)
    private function parSens(string $question, array $filtres, bool $avecArchives, int $limite): array
    {
        if (! config('ai.enabled') || ! BookIndexer::disponible()) {
            return [];
        }

        try {
            // La même question revient souvent (boutons rapides) : son vecteur est gardé 1 jour
            $cle = 'ai.query_embedding.' . hash('sha256', config('ai.gemini.embedding_model') . $question);
            $vecteur = Cache::get($cle);
            if (! $vecteur) {
                $valeurs = $this->gemini->embed($question, 'RETRIEVAL_QUERY');
                // Vecteur vide ou de mauvaise taille : on ne l'envoie pas à pgvector (erreur SQL sinon)
                if (count($valeurs) !== (int) config('ai.embedding_dimensions')) {
                    return [];
                }
                $vecteur = BookIndexer::litteral($valeurs);
                Cache::put($cle, $vecteur, 86400);
            }
        } catch (\Throwable $e) {
            Log::info('Recherche IA : repli sur les mots-clés', ['error' => $e->getMessage()]);
            return [];
        }

        $query = DB::table('book_embeddings as e')
            ->join('books as b', 'b.id', '=', 'e.book_id')
            ->whereNull('b.deleted_at')
            ->selectRaw('b.id, 1 - (e.embedding <=> ?::vector) AS similarite', [$vecteur])
            ->orderByRaw('e.embedding <=> ?::vector', [$vecteur])
            ->limit($limite);

        $this->appliquerFiltres($query, $filtres, $avecArchives, 'b.');

        $min = (float) config('ai.min_similarity', 0.55);

        return $query->get()->filter(fn($r) => (float) $r->similarite >= $min)->pluck('id')->all();
    }

    private function parMotsCles(string $question, array $filtres, bool $avecArchives, int $limite): array
    {
        // Mots de 3 lettres ou plus ; sans mot utile, on renvoie les livres les plus empruntés
        $mots = collect(preg_split('/[\s,.;:!?«»"\'()]+/u', $question))
            ->filter(fn($m) => mb_strlen($m) >= 3)
            ->unique()
            ->take(8);

        $query = Book::query()->select('id');
        $this->appliquerFiltres($query, $filtres, $avecArchives);

        if ($mots->isNotEmpty()) {
            $query->where(function ($q) use ($mots, $question) {
                $q->whereLike('titre', Like::contient($question));
                foreach ($mots as $mot) {
                    $motif = Like::contient($mot);
                    $q->orWhereLike('titre', $motif)
                        ->orWhereLike('description', $motif)
                        ->orWhereLike('resume', $motif);
                }
            });
        }

        return $query->orderByDesc('nb_emprunts')->limit($limite)->pluck('id')->all();
    }

    private function appliquerFiltres($query, array $filtres, bool $avecArchives, string $prefixe = ''): void
    {
        if (! $avecArchives) {
            $query->where("{$prefixe}statut", '!=', 'archive');
        }
        if (! empty($filtres['langue']) && in_array($filtres['langue'], ['ar', 'fr', 'en'], true)) {
            $query->where("{$prefixe}langue", $filtres['langue']);
        }
        if (($filtres['disponible'] ?? null) === true) {
            $query->where("{$prefixe}stock", '>', 0);
        }
        if (! empty($filtres['categorie_id'])) {
            $query->where("{$prefixe}categorie_id", (int) $filtres['categorie_id']);
        }
    }
}

<?php

namespace App\Console\Commands;

use App\Models\Book;
use App\Services\Ai\BookIndexer;
use Illuminate\Console\Command;

// Indexe tout le catalogue pour l'assistant IA (à lancer une fois, puis après un changement de modèle).
// Les livres déjà indexés et inchangés sont ignorés : relancer la commande ne coûte presque rien.
class IndexBooksForAi extends Command
{
    protected $signature = 'ai:index-books {--force : Réindexe même les livres inchangés}';
    protected $description = "Calcule les vecteurs des livres pour l'assistant IA (pgvector)";

    public function handle(BookIndexer $indexer): int
    {
        if (! config('ai.enabled')) {
            $this->warn('Assistant IA désactivé (GEMINI_API_KEY absente) : rien à indexer.');
            return self::SUCCESS;
        }
        if (! BookIndexer::disponible()) {
            $this->warn("Table book_embeddings absente : la base n'a pas pgvector (php artisan migrate ?).");
            return self::SUCCESS;
        }

        $total = 0;
        try {
            // Lots de 50 : une seule requête Gemini par lot
            Book::with('categorie')->orderBy('id')->chunkById(50, function ($books) use ($indexer, &$total) {
                $total += $indexer->indexerLot($books, (bool) $this->option('force'));
            });
        } catch (\Throwable $e) {
            $this->error('Indexation interrompue : ' . $e->getMessage());
            return self::FAILURE;
        }

        $this->info("{$total} livre(s) indexé(s).");

        return self::SUCCESS;
    }
}

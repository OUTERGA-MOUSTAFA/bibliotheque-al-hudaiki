<?php

namespace App\Console\Commands;

use App\Models\Book;
use App\Services\Ai\BookIndexer;
use App\Services\Ai\ChaineDeModeles;
use App\Services\Ai\OpenAiCompatibleClient;
use App\Services\Ai\GeminiClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

// Diagnostic de l'assistant IA : clé, modèles ouverts à la clé, réponse réelle, embeddings, pgvector.
// php artisan ai:check   (la clé n'est jamais affichée)
class CheckAi extends Command
{
    protected $signature = 'ai:check';
    protected $description = "Vérifie la configuration de l'assistant IA (Gemini + pgvector)";

    public function handle(GeminiClient $gemini, OpenAiCompatibleClient $secours): int
    {
        $ok = true;
        $cle = (string) config('ai.gemini.api_key');

        if ($cle === '') {
            $this->error('GEMINI_API_KEY est vide dans .env');
            return self::FAILURE;
        }
        $this->line('Clé : ' . substr($cle, 0, 4) . '… (' . strlen($cle) . ' caractères)' . (str_starts_with($cle, 'AQ.') ? ' — nouveau format « AQ. », compatible' : ''));
        if (! config('ai.enabled')) {
            $this->warn('AI_ENABLED=false : assistant coupé.');
        }

        // 1. Modèles disponibles pour cette clé
        try {
            $modeles = collect($gemini->modeles());
            $this->info('✓ Clé acceptée par Google (' . $modeles->count() . ' modèles disponibles)');
        } catch (\Throwable $e) {
            $this->error('✗ Clé refusée ou Google injoignable : ' . $e->getMessage());
            return self::FAILURE;
        }

        $noms = $modeles->pluck('name');
        $this->line('Modèles Flash disponibles : ' . $noms->filter(fn($n) => str_contains($n, 'flash') && ! preg_match('/tts|image|live|audio|exp/', $n))->implode(', '));

        foreach (['chat_model', 'router_model', 'transcribe_model', 'fallback_model', 'embedding_model'] as $cleConfig) {
            $nom = config("ai.gemini.{$cleConfig}");
            if ($noms->contains($nom)) {
                $this->info("✓ {$cleConfig} = {$nom}");
            } else {
                $this->warn("! {$cleConfig} = {$nom} : absent de la liste" . ($cleConfig === 'fallback_model' ? '' : ' (bascule automatique sur fallback_model)'));
                $ok = $ok && $cleConfig !== 'embedding_model';
            }
        }

        // 2. Vraie réponse du modèle de conversation
        try {
            $debut = microtime(true);
            $contenu = $gemini->generate(config('ai.gemini.chat_model'), [['role' => 'user', 'parts' => [['text' => 'Réponds seulement : OK']]]]);
            $texte = trim(collect($contenu['parts'] ?? [])->pluck('text')->filter()->implode(''));
            $this->info(sprintf('✓ Réponse du modèle en %.1f s : « %s »', microtime(true) - $debut, mb_substr($texte, 0, 40)));
        } catch (\Throwable $e) {
            $this->error('✗ Le modèle de conversation ne répond pas : ' . $e->getMessage());
            $ok = false;
        }

        // 3. Fournisseurs de secours (Groq, OpenRouter) : une vraie réponse chacun
        $chaine = ChaineDeModeles::configures();
        $this->line('Chaîne de secours (AI_PROVIDERS) : ' . ($chaine ? implode(' → ', $chaine) : 'aucune'));
        foreach (array_diff(ChaineDeModeles::FOURNISSEURS, ['gemini']) as $fournisseur) {
            if (blank(config("ai.{$fournisseur}.api_key"))) {
                $this->line("- {$fournisseur} : pas de clé (" . strtoupper($fournisseur) . '_API_KEY), ignoré');
                continue;
            }
            try {
                $debut = microtime(true);
                $contenu = $secours->generate($fournisseur, [['role' => 'user', 'parts' => [['text' => 'Réponds seulement : OK']]]], config: ['maxOutputTokens' => 64]);
                $texte = trim(collect($contenu['parts'] ?? [])->pluck('text')->filter()->implode(''));
                $this->info(sprintf('✓ %s (%s) répond en %.1f s : « %s »', $fournisseur, config("ai.{$fournisseur}.model"), microtime(true) - $debut, mb_substr($texte, 0, 40)));
            } catch (\Throwable $e) {
                $this->warn("! {$fournisseur} ne répond pas : " . $e->getMessage());
            }
        }

        // 4. Embeddings + pgvector
        try {
            $v = $gemini->embed('Histoire du Maroc');
            $this->info('✓ Embeddings : vecteur de ' . count($v) . ' dimensions');
        } catch (\Throwable $e) {
            $this->error('✗ Embeddings : ' . $e->getMessage());
            $ok = false;
        }

        if (BookIndexer::disponible()) {
            $indexes = DB::table('book_embeddings')->count();
            $this->info("✓ pgvector actif : {$indexes} / " . Book::count() . ' livres indexés' . ($indexes < Book::count() ? ' (lancez php artisan ai:index-books)' : ''));
        } else {
            $this->warn("! pgvector absent de cette base : l'assistant cherchera par mots-clés seulement (utilisez Neon).");
        }

        $ok ? $this->info('Assistant prêt.') : $this->error('Assistant à corriger (voir ci-dessus).');

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}

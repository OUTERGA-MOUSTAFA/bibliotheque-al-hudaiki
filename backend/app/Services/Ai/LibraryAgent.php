<?php

namespace App\Services\Ai;

use App\Models\Book;
use App\Models\User;
use App\Services\LoanService;
use Illuminate\Support\Facades\Log;

// Agent RAG de la bibliothèque. Une réponse = une chaîne de 3 étapes (prompt chaining) :
//   1. Analyse   : intention, langue, requête de recherche autonome (JSON, modèle léger),
//                  à la lumière de la mémoire de la conversation
//   2. Recherche : livres pertinents (pgvector + mots-clés) injectés dans le contexte
//   3. Réponse   : modèle principal + outils + mémoire, raisonnement étape par étape en silence
class LibraryAgent
{
    // Intentions pour lesquelles on cherche des livres avant de répondre
    private const AVEC_RECHERCHE = ['search_books', 'book_details', 'request_book'];

    // Salutations, remerciements, hors sujet : réponse directe en un seul appel, sans outils (plus rapide)
    private const SANS_OUTILS = ['smalltalk', 'out_of_scope'];

    public function __construct(
        private GeminiClient $gemini,
        private BookRetriever $retriever,
        private LoanService $loans,
        private ConversationMemory $memoire,
    ) {}

    /**
     * Répond à un message (tapé ou dicté) et l'enregistre dans la conversation de l'utilisateur.
     * @return array{reply: string, intent: string, books: array, actions: array, messages: array}
     */
    public function repondre(User $user, string $message, string $locale, bool $vocal = false): array
    {
        $debut = microtime(true);
        $admin = $user->hasRole('admin');
        $conversation = $this->memoire->conversation($user);
        $memoire = $this->memoire->bloc($conversation, $user, $admin);

        $historique = $this->memoire->pourGemini($this->memoire->recents($conversation));
        $contenus = [...$historique, ['role' => 'user', 'parts' => [['text' => $message]]]];

        // ── Étape 1 : analyse (avec la mémoire : « le deuxième », « oui », « pour 10 jours »…) ──
        $analyse = $this->analyser($contenus, $memoire, $admin, $locale);

        // ── Étape 2 : recherche (RAG) ──
        $outils = new AgentTools($user, $admin, $this->retriever, $this->loans, $conversation, $this->memoire, $analyse['intent']);
        $livres = [];
        if (in_array($analyse['intent'], self::AVEC_RECHERCHE, true) && $analyse['search_query']) {
            $livres = $this->retriever->rechercher(
                $analyse['search_query'],
                ['langue' => $analyse['langue_livre'], 'disponible' => $analyse['only_available']],
                avecArchives: $admin,
            )->all();
            if ($analyse['intent'] === 'search_books') {
                $outils->afficherLivres($livres);
            }
        }

        // ── Étape 3 : réponse avec outils ──
        $systeme = Prompts::agent(
            $user,
            $admin,
            $analyse['language'],
            Prompts::contexte(array_map(fn(Book $b) => AgentTools::resumeLivre($b), $livres)),
            $analyse['intent'],
            $memoire,
        );

        // Gemini kayjaweb, w ila 7taj kay3iyet 3la "outils".
        $texte = $this->boucleOutils($contenus, $systeme, $outils, avecOutils: ! in_array($analyse['intent'], self::SANS_OUTILS, true));

        $reponse = [
            'reply' => $texte !== '' ? $texte : $this->messageDeSecours($analyse['language']),
            'intent' => $analyse['intent'],
            'books' => array_values($outils->livres),
            'actions' => $outils->actions,
        ];

        [$question, $assistant] = $this->memoire->enregistrer($conversation, $message, $vocal, $reponse);

        Log::info('Assistant IA : réponse', ['intent' => $analyse['intent'], 'ms' => (int) ((microtime(true) - $debut) * 1000)]);

        return $reponse + ['messages' => [$question->pourInterface(), $assistant->pourInterface()]];
    }

    //kayfhem chno bgha l-utilisateur (intention, lugha, recherche).
    private function analyser(array $contenus, string $memoire, bool $admin, string $locale): array
    {
        $parDefaut = [
            'intent' => 'search_books',
            'language' => in_array($locale, ['ar', 'fr'], true) ? $locale : 'fr',
            'search_query' => $this->dernierMessage($contenus),
            'langue_livre' => null,
            'only_available' => false,
        ];

        try {
            // Le routeur n'a besoin que des derniers échanges, en texte simple, et de la mémoire
            $resume = collect(array_slice($contenus, -6))
                ->map(fn($c) => ($c['role'] === 'user' ? 'User' : 'Assistant') . ': ' . ($c['parts'][0]['text'] ?? ''))
                ->implode("\n");

            $contenu = $this->gemini->generate(// kayjib les livres li 3ndhom 3la9a b sual (RAG).
                config('ai.gemini.router_model'),
                [['role' => 'user', 'parts' => [['text' => "MEMORY:\n{$memoire}\n\nConversation:\n{$resume}\n\nAnalyze the LAST user message."]]]],
                Prompts::routeur($admin),
                config: [
                    'temperature' => 0,
                    'responseMimeType' => 'application/json',
                    'responseSchema' => Prompts::schemaRouteur(),
                ],
                timeout: (int) config('ai.router_timeout', 12),
            );

            $json = json_decode($this->texte($contenu), true);
            if (! is_array($json)) {
                return $parDefaut;
            }

            $intention = in_array($json['intent'] ?? null, Prompts::INTENTIONS, true) ? $json['intent'] : 'search_books';
            // Un lecteur ne peut pas obtenir une intention admin, même si le modèle se trompe
            if (! $admin && str_starts_with($intention, 'admin_')) {
                $intention = 'out_of_scope';
            }
            if ($admin && $intention === 'confirm_request') {
                $intention = 'smalltalk';
            }

            return [
                'intent' => $intention,
                'language' => in_array($json['language'] ?? null, ['ar', 'fr', 'en'], true) ? $json['language'] : $parDefaut['language'],
                'search_query' => is_string($json['search_query'] ?? null) ? mb_substr($json['search_query'], 0, 200) : null,
                'langue_livre' => in_array($json['langue_livre'] ?? null, ['ar', 'fr', 'en'], true) ? $json['langue_livre'] : null,
                'only_available' => ($json['only_available'] ?? false) === true,
            ];
        } catch (\Throwable $e) {
            // Étape 1 en panne : analyse par défaut, l'étape 3 reste capable de répondre
            Log::info('Assistant IA : analyse ignorée', ['error' => $e->getMessage()]);
            return $parDefaut;
        }
    }

    // Le modèle répond, appelle des outils, reçoit leurs résultats… jusqu'à une réponse finale
    private function boucleOutils(array $conversation, string $systeme, AgentTools $outils, bool $avecOutils = true): string
    {
        $declarations = $avecOutils ? $outils->declarations() : [];
        $max = (int) config('ai.max_tool_rounds', 5);
        $debut = $conversation;
        $resultats = [];

        for ($tour = 0; $tour <= $max; $tour++) {
            // Au dernier tour, plus d'outils : le modèle doit conclure
            try {
                $contenu = $this->gemini->generate(
                    config('ai.gemini.chat_model'),
                    $conversation,
                    $systeme,
                    $tour < $max ? $declarations : [],
                    ['temperature' => 0.4, 'maxOutputTokens' => 1024],
                    timeout: (int) config('ai.chat_timeout', 25),
                );
            } catch (QuotaDepasse $e) {
                throw $e; // le modèle de secours partage souvent le même quota : inutile d'insister
            } catch (\Throwable $e) {
                // Modèle principal trop lent ou en panne : réponse de secours par le modèle léger,
                // avec les résultats d'outils déjà obtenus, plutôt qu'un « assistant indisponible »
                Log::warning('Assistant IA : modèle principal en échec, réponse de secours', ['tour' => $tour, 'error' => $e->getMessage()]);
                return $this->reponseDeSecours($debut, $systeme, $resultats);
            }

            $appels = array_values(array_filter($contenu['parts'] ?? [], fn($p) => isset($p['functionCall'])));
            if (! $appels) {
                return $this->texte($contenu);
            }

            // Le contenu du modèle est renvoyé tel quel (Gemini exige ses « thought signatures »)
            $conversation[] = $contenu;

            $reponses = [];
            foreach ($appels as $i => $part) {
                $nom = (string) ($part['functionCall']['name'] ?? '');
                $args = is_array($part['functionCall']['args'] ?? null) ? $part['functionCall']['args'] : [];
                // Au-delà de 5 appels dans un même tour, on répond sans exécuter (garde-fou)
                $resultat = $i < 5 ? $outils->executer($nom, $args) : ['error' => 'Too many tool calls at once'];
                $resultats[] = ['tool' => $nom, 'args' => $args, 'result' => $resultat];
                // Gemini 3.6 vérifie strictement que chaque réponse reprend l'id (et le nom) de son appel
                $reponses[] = ['functionResponse' => array_filter([
                    'id' => $part['functionCall']['id'] ?? null,
                    'name' => $nom,
                    'response' => ['result' => $resultat],
                ], fn($v) => $v !== null)];
            }
            $conversation[] = ['role' => 'user', 'parts' => $reponses];
        }

        return '';
    }

    // Réponse en un seul appel du modèle léger, sans outils : la conversation d'origine (texte seul,
    // sans signatures propres au modèle principal) + les résultats d'outils déjà obtenus dans le prompt
    private function reponseDeSecours(array $conversation, string $systeme, array $resultats): string
    {
        if ($resultats) {
            $systeme .= "\n\n## TOOL RESULTS ALREADY OBTAINED FOR THIS MESSAGE (use them, tools are unavailable now)\n"
                . json_encode($resultats, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $contenu = $this->gemini->generate(
            config('ai.gemini.router_model'),
            $conversation,
            $systeme,
            config: ['temperature' => 0.4, 'maxOutputTokens' => 1024],
            timeout: (int) config('ai.fallback_timeout', 20),
        );

        return $this->texte($contenu);
    }

    // Texte final, sans les parties « pensée » du modèle
    private function texte(array $contenu): string
    {
        return trim(collect($contenu['parts'] ?? [])
            ->filter(fn($p) => isset($p['text']) && empty($p['thought']))
            ->pluck('text')
            ->implode(''));
    }

    private function dernierMessage(array $contenus): string
    {
        return mb_substr((string) (end($contenus)['parts'][0]['text'] ?? ''), 0, 200);
    }

    private function messageDeSecours(string $langue): string
    {
        return match ($langue) {
            'ar' => 'عذراً، لم أتمكن من صياغة إجابة. هل يمكنك إعادة صياغة سؤالك؟',
            'en' => "Sorry, I couldn't put an answer together. Could you rephrase your question?",
            default => "Désolé, je n'ai pas pu formuler de réponse. Pouvez-vous reformuler votre question ?",
        };
    }
}

<?php

namespace App\Services\Ai;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Book;
use App\Models\LoanRequest;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

// Mémoire de l'assistant pour un utilisateur :
//  - mémoire courte : les derniers messages, tels quels (avec les livres et boutons montrés) ;
//  - mémoire longue : un résumé des échanges plus anciens (goûts, livres évoqués, décisions) ;
//  - état : livres déjà évoqués (stock relu en direct), demande proposée en attente du « oui ».
class ConversationMemory
{
    public function __construct(private GeminiClient $gemini) {}

    public function conversation(User $user): AiConversation
    {
        return AiConversation::firstOrCreate(['user_id' => $user->id]);
    }

    /** Derniers messages, du plus ancien au plus récent */
    public function recents(AiConversation $c): Collection
    {
        return $c->messages()->orderByDesc('id')->limit((int) config('ai.max_history', 12))->get()->reverse()->values();
    }

    // Historique au format Gemini (commence toujours par l'utilisateur)
    public function pourGemini(Collection $messages): array
    {
        $contenus = $messages->map(fn(AiMessage $m) => [
            'role' => $m->role === 'assistant' ? 'model' : 'user',
            'parts' => [['text' => mb_substr($m->pourModele(), 0, 3000)]],
        ])->values()->all();

        while ($contenus && $contenus[0]['role'] !== 'user') {
            array_shift($contenus);
        }

        return $contenus;
    }

    // Bloc « MÉMOIRE » ajouté au prompt système (et au routeur)
    public function bloc(AiConversation $c, User $user, bool $admin): string
    {
        $lignes = [];

        if ($c->resume) {
            $lignes[] = "Summary of earlier conversation with this user:\n{$c->resume}";
        }

        if ($c->livres_evoques) {
            // Stock relu maintenant : la mémoire ne donne jamais un stock périmé
            $stocks = Book::whereIn('id', array_column($c->livres_evoques, 'id'))->pluck('stock', 'id');
            $lignes[] = "Books already discussed (most recent first):\n" . collect($c->livres_evoques)
                ->map(fn($b) => "- #{$b['id']} {$b['titre']} (copies now: " . max(0, (int) ($stocks[$b['id']] ?? 0)) . ')')
                ->implode("\n");
        }

        if ($p = $this->propositionValide($c)) {
            $lignes[] = "Pending action (prepared and checked, waiting for the user's yes in the chat): {$p['resume']}.";
        }

        if (! $admin) {
            $enCours = $user->loans()->enCours()->count();
            $retards = $user->loans()->enRetard()->count();
            $demandes = $user->loanRequests()->enAttente()->count();
            $lignes[] = "Reader status now: {$enCours} active loan(s), {$retards} late, {$demandes} pending request(s), max 3 at a time.";
        } else {
            $lignes[] = 'Library now: ' . LoanRequest::enAttente()->count() . ' request(s) waiting for a decision, '
                . \App\Models\Loan::aRetirer()->count() . ' approved book(s) not picked up yet.';
        }

        return implode("\n\n", $lignes) ?: '(new conversation)';
    }

    // Action en attente du « oui », encore valable (30 minutes), ou null.
    // Forme : ['action' => ..., 'data' => [...], 'resume' => texte lisible, 'at' => date ISO]
    public function propositionValide(AiConversation $c): ?array
    {
        $p = $c->proposition;
        if (! $p || ! isset($p['at']) || now()->diffInMinutes($p['at'], true) > 30) {
            return null;
        }

        // Ancienne forme (avant les actions admin) : une demande d'emprunt
        if (! isset($p['action']) && isset($p['book_id'])) {
            $p = ['action' => 'loan_request', 'at' => $p['at'],
                'data' => ['book_id' => $p['book_id'], 'titre' => $p['titre'] ?? '', 'borrow_days' => $p['borrow_days'] ?? 14],
                'resume' => "borrow request for book #{$p['book_id']} " . ($p['titre'] ?? '') . ' for ' . ($p['borrow_days'] ?? 14) . ' days'];
        }

        return isset($p['action'], $p['data']) ? $p + ['resume' => $p['action']] : null;
    }

    // Enregistre l'échange, puis résume les vieux messages après l'envoi de la réponse
    public function enregistrer(AiConversation $c, string $question, bool $vocal, array $reponse): array
    {
        $user = $c->messages()->create(['role' => 'user', 'content' => $question, 'vocal' => $vocal]);
        $assistant = $c->messages()->create([
            'role' => 'assistant',
            'content' => $reponse['reply'],
            'books' => $reponse['books'],
            'actions' => $reponse['actions'],
            'intent' => $reponse['intent'],
        ]);

        $c->retenirLivres($reponse['books']);
        $c->touch();
        $c->save();

        defer(fn() => $this->resumerSiBesoin($c->fresh()));

        return [$user, $assistant];
    }

    // Mémoire longue : les messages qui sortent de la fenêtre courte sont fondus dans le résumé
    public function resumerSiBesoin(AiConversation $c): void
    {
        $garder = (int) config('ai.max_history', 12);
        $aResumer = $c->messages()
            ->where('id', '>', $c->resume_jusqua)
            ->orderBy('id')
            ->get()
            ->slice(0, max(0, $c->messages()->where('id', '>', $c->resume_jusqua)->count() - $garder));

        if ($aResumer->count() < (int) config('ai.summarize_after', 16) - $garder) {
            return;
        }

        $texte = $aResumer->map(fn(AiMessage $m) => ($m->role === 'user' ? 'User' : 'Assistant') . ': ' . $m->pourModele())->implode("\n");

        try {
            $contenu = $this->gemini->generate(
                config('ai.gemini.router_model'),
                [['role' => 'user', 'parts' => [['text' => "Previous summary:\n" . ($c->resume ?: '(none)') . "\n\nNew messages:\n{$texte}"]]]],
                <<<'PROMPT'
You maintain the long-term memory of a library assistant about ONE user.
Merge the previous summary and the new messages into an updated summary (max 150 words, English, bullet points):
- the user's tastes and constraints (languages, genres, topics, age-appropriate needs, reading level);
- books discussed with their #id and what was decided (liked, refused, requested, borrowed);
- open questions or things the user asked to do later.
Keep only facts stated in the messages. No greetings, no personal data beyond the first name.
PROMPT,
                config: ['temperature' => 0.2, 'maxOutputTokens' => 400],
            );

            $resume = trim(collect($contenu['parts'] ?? [])->filter(fn($p) => isset($p['text']) && empty($p['thought']))->pluck('text')->implode(''));
            if ($resume !== '') {
                $c->update(['resume' => mb_substr($resume, 0, 2000), 'resume_jusqua' => $aResumer->last()->id]);
            }
        } catch (\Throwable $e) {
            // Pas de résumé cette fois : on réessaiera au prochain message
            Log::info('Mémoire IA : résumé reporté', ['error' => $e->getMessage()]);
        }
    }
}

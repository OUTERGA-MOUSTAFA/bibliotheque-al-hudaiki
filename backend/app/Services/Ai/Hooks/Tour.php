<?php

namespace App\Services\Ai\Hooks;

use App\Models\AiConversation;
use App\Models\Book;
use App\Models\User;
use App\Services\Ai\Agents\Agent;
use App\Services\Ai\AgentTools;

// L'état d'un message (un « tour ») qui traverse le graphe de l'orchestrateur, comme le State de LangGraph :
// chaque nœud le lit et le complète (analyse, faits vérifiés, résultats d'outils, réponse, temps…).
class Tour
{
    public string $message = '';
    public string $locale = 'fr';
    public bool $vocal = false;

    public AiConversation $conversation;
    public string $memoire = '';
    /** @var list<array> historique + message, au format Gemini */
    public array $contenus = [];

    /** @var array{intent: string, language: string, search_query: ?string, langue_livre: ?string, only_available: bool, book_title: ?string, new_book: bool, message?: string} */
    public array $analyse = ['intent' => 'search_books', 'language' => 'fr'];

    public AgentTools $outils;

    /** @var list<Book> livres du RAG (contexte du prompt) */
    public array $livres = [];

    /** @var list<string> faits vérifiés en base, donnés au modèle avant qu'il réponde */
    public array $faits = [];

    /** @var list<string> blocs ajoutés au prompt système (résultat d'une confirmation, données pré-chargées) */
    public array $blocs = [];

    /** @var list<string> outils déjà appelés par le serveur pour ce message (pré-chargement) */
    public array $precharges = [];

    /** @var list<array{tool: string, args: array, result: array}> */
    public array $resultats = [];

    public string $texte = '';
    public array $reponse = [];

    // ── Traçage ──
    /** @var array<string, int> ms par nœud du graphe */
    public array $temps = [];
    /** @var list<string> réponses du modèle corrigées par un hook (mensonges attrapés) */
    public array $corrections = [];
    /** @var list<string> échecs des fournisseurs d'IA */
    public array $echecs = [];
    public bool $secours = false;

    // Livre nommé par l'utilisateur, retrouvé dans le catalogue (null : pas nommé ou introuvable)
    public ?Book $livre = null;

    /** @var ?array{titre: string, proches: list<string>} le livre nommé n'existe pas */
    public ?array $introuvable = null;

    /** @var ?array{titre: string, prets: list<array>} l'utilisateur n'a pas emprunté le livre nommé */
    public ?array $sansEmprunt = null;

    public function __construct(
        public User $user,
        public Agent $agent,
    ) {}

    public function langue(): string
    {
        return $this->analyse['language'] ?? 'fr';
    }

    public function admin(): bool
    {
        return $this->agent->estAdmin();
    }

    public function intention(): string
    {
        return $this->analyse['intent'] ?? 'search_books';
    }
}

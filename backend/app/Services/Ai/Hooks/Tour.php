<?php

namespace App\Services\Ai\Hooks;

use App\Models\Book;
use App\Models\User;
use App\Services\Ai\Agents\Agent;
use App\Services\Ai\AgentTools;

// Tout ce que les hooks savent d'un message (un « tour ») : qui parle, quel agent répond, ce que le
// serveur a vérifié en base, ce que les outils ont renvoyé.
class Tour
{
    /** @var list<string> faits vérifiés en base, donnés au modèle avant qu'il réponde */
    public array $faits = [];

    /** @var list<array{tool: string, args: array, result: array}> */
    public array $resultats = [];

    // Livre nommé par l'utilisateur, retrouvé dans le catalogue (null : pas nommé ou introuvable)
    public ?Book $livre = null;

    /** @var ?array{titre: string, proches: list<string>} le livre nommé n'existe pas */
    public ?array $introuvable = null;

    /** @var ?array{titre: string, prets: list<array>} l'utilisateur n'a pas emprunté le livre nommé */
    public ?array $sansEmprunt = null;

    public function __construct(
        public User $user,
        public Agent $agent,
        public array $analyse,
        public AgentTools $outils,
    ) {}

    public function langue(): string
    {
        return $this->analyse['language'] ?? 'fr';
    }

    public function admin(): bool
    {
        return $this->agent->estAdmin();
    }
}

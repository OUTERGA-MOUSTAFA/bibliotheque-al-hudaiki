<?php

namespace App\Services\Ai\Agents;

// Un agent spécialisé de l'orchestrateur (à la manière de LangChain : un agent = un rôle + ses boîtes
// à outils + ses exemples). L'orchestrateur choisit l'agent selon le rôle de l'utilisateur, puis l'agent
// ne donne au modèle que les boîtes à outils utiles à l'intention détectée.
abstract class Agent
{
    abstract public function nom(): string;

    abstract public function estAdmin(): bool;

    // Instructions du rôle (prompt) et exemples few-shot
    abstract public function role(): string;

    abstract public function exemples(): string;

    /** @return array<string, list<string>> boîte à outils => outils */
    abstract protected function boites(): array;

    /** @return array<string, list<string>> intention => boîtes à outils (absente = toutes) */
    abstract protected function parIntention(): array;

    /**
     * Lectures que le SERVEUR fait avant le modèle pour ces intentions (le modèle n'a plus qu'à formuler) :
     * moins d'allers-retours, moins de quota, et des chiffres qui viennent toujours de la base.
     * @return array<string, list<array{0: string, 1: array}>> intention => [[outil, arguments], ...]
     */
    public function prechargements(): array
    {
        return [];
    }

    /**
     * Outils donnés au modèle pour cette intention ; null = tous les outils du rôle.
     * @return ?list<string>
     */
    public function outils(string $intention): ?array
    {
        $boites = $this->parIntention()[$intention] ?? null;
        if ($boites === null) {
            return null;
        }

        return array_values(array_unique(array_merge(...array_map(fn($b) => $this->boites()[$b], $boites))));
    }
}

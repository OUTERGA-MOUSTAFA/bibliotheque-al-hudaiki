<?php

namespace App\Console\Commands;

use App\Services\Ai\Orchestrateur;
use Illuminate\Console\Command;

// Dessine le graphe de l'orchestrateur de l'assistant (Mermaid) à partir du code lui-même :
// le schéma du rapport ne peut donc jamais être en retard sur le code.
class AiGraph extends Command
{
    protected $signature = 'ai:graph {--output= : Écrire le schéma dans ce fichier Markdown au lieu de l\'afficher}';

    protected $description = 'Affiche le workflow de l\'assistant IA (orchestrateur, agents, hooks) en Mermaid';

    public function handle(Orchestrateur $orchestrateur): int
    {
        $mermaid = $orchestrateur->graphe()->mermaid();

        if ($fichier = $this->option('output')) {
            file_put_contents($fichier, "# Workflow de l'assistant Hudaigy\n\n"
                . "Généré par `php artisan ai:graph` à partir du code (App\\Services\\Ai\\Orchestrateur::graphe).\n\n"
                . "```mermaid\n{$mermaid}```\n");
            $this->info("Schéma écrit dans {$fichier}");

            return self::SUCCESS;
        }

        foreach (explode("\n", rtrim($mermaid)) as $ligne) {
            $this->line($ligne);
        }
        $this->comment('Collez ce texte sur https://mermaid.live pour voir le schéma.');

        return self::SUCCESS;
    }
}

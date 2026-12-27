<?php

namespace App\Services\Ai\Workflow;

use LogicException;

// Graphe d'états, à la manière du StateGraph de LangGraph : des nœuds nommés qui lisent et écrivent un
// même état (ici le Tour), et des arêtes — fixes ou conditionnelles — qui choisissent le nœud suivant.
// Le graphe est déclaré une fois : il sert à exécuter, à mesurer le temps de chaque nœud, et à se
// dessiner lui-même (Mermaid, commande « php artisan ai:graph »).
class Graphe
{
    public const FIN = '__fin__';

    /** @var array<string, array{fn: callable, titre: string}> */
    private array $noeuds = [];

    /** @var array<string, array{vers: string|callable, cibles: array<string, string>}> */
    private array $aretes = [];

    private ?string $debut = null;

    public function noeud(string $nom, string $titre, callable $fn): self
    {
        $this->noeuds[$nom] = ['fn' => $fn, 'titre' => $titre];
        $this->debut ??= $nom;

        return $this;
    }

    public function arete(string $de, string $vers): self
    {
        $this->aretes[$de] = ['vers' => $vers, 'cibles' => [$vers => '']];

        return $this;
    }

    /**
     * Arête conditionnelle : $choix(état) renvoie le nom du nœud suivant, parmi $cibles (nœud => condition lisible).
     * @param array<string, string> $cibles
     */
    public function aiguillage(string $de, callable $choix, array $cibles): self
    {
        $this->aretes[$de] = ['vers' => $choix, 'cibles' => $cibles];

        return $this;
    }

    /**
     * Exécute le graphe depuis le premier nœud. Le temps de chaque nœud est noté dans $etat->temps (ms).
     */
    public function executer(object $etat, int $maxEtapes = 30): object
    {
        $courant = $this->debut ?? throw new LogicException('Graphe vide');

        for ($i = 0; $courant !== self::FIN; $i++) {
            if ($i >= $maxEtapes || ! isset($this->noeuds[$courant])) {
                throw new LogicException("Graphe : nœud inconnu ou boucle sans fin ({$courant})");
            }
            $t = microtime(true);
            ($this->noeuds[$courant]['fn'])($etat);
            if (property_exists($etat, 'temps')) {
                $etat->temps[$courant] = (int) round((microtime(true) - $t) * 1000);
            }

            $arete = $this->aretes[$courant] ?? ['vers' => self::FIN, 'cibles' => []];
            $suivant = is_callable($arete['vers']) ? ($arete['vers'])($etat) : $arete['vers'];
            if ($arete['cibles'] && ! array_key_exists($suivant, $arete['cibles'])) {
                throw new LogicException("Graphe : « {$courant} » ne mène pas à « {$suivant} »");
            }
            $courant = $suivant;
        }

        return $etat;
    }

    /** @return list<string> */
    public function noms(): array
    {
        return array_keys($this->noeuds);
    }

    // Le graphe dessiné en Mermaid (à coller dans un rapport, un README ou mermaid.live)
    public function mermaid(): string
    {
        $lignes = ['flowchart TD', '    debut([Message]) --> ' . $this->debut];
        foreach ($this->noeuds as $nom => $n) {
            $lignes[] = "    {$nom}[\"" . str_replace('"', "'", $n['titre']) . '"]';
        }
        foreach ($this->noeuds as $nom => $n) {
            $arete = $this->aretes[$nom] ?? ['cibles' => [self::FIN => '']];
            foreach ($arete['cibles'] as $cible => $condition) {
                $vers = $cible === self::FIN ? 'fin([Réponse])' : $cible;
                $lignes[] = "    {$nom} -->" . ($condition !== '' ? '|' . str_replace('|', '/', $condition) . '|' : '') . " {$vers}";
            }
        }

        return implode("\n", $lignes) . "\n";
    }
}

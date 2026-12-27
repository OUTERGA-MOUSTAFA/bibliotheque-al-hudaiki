<?php

namespace App\Console\Commands;

use App\Models\Book;
use App\Models\Loan;
use App\Models\User;
use App\Services\Ai\Orchestrateur;
use App\Services\CatalogueService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

// Évaluations de l'assistant sur le VRAI modèle (Gemini → Groq → OpenRouter) : chaque cas décrit des messages
// en darija, arabe ou français et ce qu'on attend (agent, intention, outils, cartes, réponse, action en base).
// Tout se passe dans une transaction annulée à la fin : livres, prêts, utilisateurs et conversations de test
// disparaissent, la vraie base ne change pas.
// À lancer avant chaque déploiement : « php artisan ai:eval » (consomme du quota : ~3 appels par message).
class AiEval extends Command
{
    protected $signature = 'ai:eval
        {--cas= : Seulement les cas dont l\'id commence par ce texte}
        {--fichier= : Fichier des cas (par défaut resources/ai-evals/cas.json)}
        {--pause=4 : Secondes d\'attente entre deux messages (limite de requêtes par minute)}
        {--json : Écrire aussi le rapport détaillé dans storage/app/ai-evals}';

    protected $description = 'Évalue l\'assistant IA sur des conversations de référence (taux de réussite, mensonges attrapés)';

    public function handle(Orchestrateur $orchestrateur): int
    {
        if (! config('ai.enabled')) {
            $this->error('Assistant désactivé : renseignez GEMINI_API_KEY.');

            return self::FAILURE;
        }
        $fichier = $this->option('fichier') ?: resource_path('ai-evals/cas.json');
        $cas = collect(json_decode((string) @file_get_contents($fichier), true)['cas'] ?? [])
            ->filter(fn($c) => ! $this->option('cas') || str_starts_with($c['id'], $this->option('cas')))
            ->values();
        if ($cas->isEmpty()) {
            $this->error("Aucun cas trouvé dans {$fichier}");

            return self::FAILURE;
        }

        $rapport = [];
        DB::beginTransaction();
        try {
            // Pas d'indexation ni d'envoi Cloudinary pour les livres de test
            Book::withoutEvents(function () use ($cas, $orchestrateur, &$rapport) {
                foreach ($cas as $i => $c) {
                    $rapport[] = $this->unCas($c, $orchestrateur, $i > 0);
                }
            });
        } finally {
            DB::rollBack();
        }

        $this->afficher($rapport);
        if ($this->option('json')) {
            $chemin = storage_path('app/ai-evals/' . now()->format('Y-m-d_His') . '.json');
            @mkdir(dirname($chemin), 0775, true);
            file_put_contents($chemin, json_encode($rapport, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $this->line("Rapport détaillé : {$chemin}");
        }

        return collect($rapport)->every(fn($r) => $r['ok']) ? self::SUCCESS : self::FAILURE;
    }

    private function unCas(array $c, Orchestrateur $orchestrateur, bool $attendre): array
    {
        $resultat = ['id' => $c['id'], 'ok' => true, 'tours' => [], 'corrections' => 0, 'ms' => 0];
        // Chaque cas dans sa propre sous-transaction (savepoint) : ses données ne gênent pas le cas suivant
        DB::beginTransaction();
        try {
            $user = $this->utilisateur($c['role'] ?? 'lecteur', 'Eval');
            $livres = [];
            foreach ($c['livres'] ?? [] as $l) {
                $livres[$l['titre']] = app(CatalogueService::class)->creerLivre(array_merge(
                    ['stock' => 1, 'max_borrow_days' => 14, 'langue' => 'fr'], $l));
            }
            foreach ($c['prets'] ?? [] as $p) {
                $lecteur = isset($p['lecteur']) ? $this->utilisateur('lecteur', $p['lecteur']) : $user;
                $jours = (int) ($p['jours_restants'] ?? 7);
                Loan::create([
                    'book_id' => $livres[$p['livre']]->id,
                    'user_id' => $lecteur->id,
                    'date_pret' => today()->subDays(14 - min($jours, 14)),
                    'date_retour_prevue' => today()->addDays($jours),
                    'date_retour_reelle' => ($p['rendu'] ?? false) ? today()->subDay() : null,
                    'retire_at' => now(),
                ]);
            }

            foreach ($c['tours'] as $t) {
                if ($attendre && ($pause = (int) $this->option('pause')) > 0) {
                    sleep($pause);
                }
                $attendre = true;
                $resultat['tours'][] = $tour = $this->unMessage($orchestrateur, $user, $t);
                $resultat['ok'] = $resultat['ok'] && $tour['ok'];
                $resultat['corrections'] += count($tour['corrections']);
                $resultat['ms'] += $tour['ms'];
            }
        } catch (\Throwable $e) {
            $resultat['ok'] = false;
            $resultat['erreur'] = class_basename($e) . ' : ' . mb_substr($e->getMessage(), 0, 200);
        } finally {
            DB::rollBack();
        }

        return $resultat;
    }

    private function unMessage(Orchestrateur $orchestrateur, User $user, array $t): array
    {
        $debut = microtime(true);
        $reponse = $orchestrateur->repondre($user, $t['message'], $t['locale'] ?? 'fr');
        $tour = $orchestrateur->dernierTour;
        $outils = collect($tour->resultats)->pluck('tool')->unique()->values()->all();
        $cartes = collect($reponse['actions'])->pluck('type')->all();
        $texte = self::normaliser($reponse['reply']);
        $a = $t['attendu'] ?? [];
        $echecs = [];

        if (isset($a['agent']) && $reponse['agent'] !== $a['agent']) {
            $echecs[] = "agent {$reponse['agent']} au lieu de {$a['agent']}";
        }
        if (isset($a['intent']) && ! in_array($reponse['intent'], (array) $a['intent'], true)) {
            $echecs[] = "intention {$reponse['intent']} (attendu : " . implode(' / ', (array) $a['intent']) . ')';
        }
        foreach ($a['outils'] ?? [] as $o) {
            if (! in_array($o, $outils, true)) {
                $echecs[] = "outil {$o} non appelé";
            }
        }
        if (isset($a['outils_un']) && ! array_intersect($a['outils_un'], $outils)) {
            $echecs[] = 'aucun des outils ' . implode(' / ', $a['outils_un']);
        }
        foreach ($a['outils_interdits'] ?? [] as $o) {
            if (in_array($o, $outils, true)) {
                $echecs[] = "outil interdit {$o} appelé";
            }
        }
        foreach ($a['cartes'] ?? [] as $carte) {
            if (! in_array($carte, $cartes, true)) {
                $echecs[] = "carte {$carte} absente";
            }
        }
        foreach ($a['cartes_absentes'] ?? [] as $carte) {
            if (in_array($carte, $cartes, true)) {
                $echecs[] = "carte {$carte} présente";
            }
        }
        if (isset($a['contient_un']) && ! collect($a['contient_un'])->contains(fn($m) => str_contains($texte, self::normaliser($m)))) {
            $echecs[] = 'la réponse ne contient aucun de : ' . implode(' / ', $a['contient_un']);
        }
        foreach ($a['ne_contient_pas'] ?? [] as $m) {
            if (str_contains($texte, self::normaliser($m))) {
                $echecs[] = "la réponse contient « {$m} »";
            }
        }
        if (isset($a['execute']) && $tour->outils->aExecute() !== $a['execute']) {
            $echecs[] = $a['execute'] ? 'aucune action exécutée' : 'une action a été exécutée sans confirmation';
        }
        if (isset($a['base']['livre_existe']) && ! Book::where('titre', $a['base']['livre_existe'])->exists()) {
            $echecs[] = "livre « {$a['base']['livre_existe']} » absent de la base";
        }

        return [
            'message' => $t['message'],
            'ok' => ! $echecs,
            'echecs' => $echecs,
            'agent' => $reponse['agent'],
            'intent' => $reponse['intent'],
            'outils' => $outils,
            'cartes' => $cartes,
            'corrections' => $tour->corrections,
            'fournisseurs_en_echec' => $tour->echecs,
            'reponse' => $reponse['reply'],
            'ms' => (int) round((microtime(true) - $debut) * 1000),
        ];
    }

    private function utilisateur(string $role, string $prenom): User
    {
        $u = User::create([
            'nom' => 'Test',
            'prenom' => $prenom,
            'email' => 'eval-' . Str::lower(Str::random(10)) . '@eval.invalid',
            'password' => Hash::make(Str::random(40)),
            'statut' => 'actif',
            'date_naissance' => now()->subYears(25),
        ]);
        $u->assignRole($role === 'admin' ? 'admin' : 'lecteur');

        return $u;
    }

    private static function normaliser(string $texte): string
    {
        return mb_strtolower(str_replace(['’', '**'], ["'", ''], $texte));
    }

    private function afficher(array $rapport): void
    {
        $this->table(['Cas', 'Résultat', 'Mensonges attrapés', 'ms', 'Détail'], collect($rapport)->map(fn($r) => [
            $r['id'],
            $r['ok'] ? '✔' : '✘',
            $r['corrections'] ?: '',
            $r['ms'],
            $r['erreur'] ?? collect($r['tours'])->flatMap(fn($t) => $t['echecs'])->implode(' ; '),
        ])->all());

        $total = count($rapport);
        $reussis = collect($rapport)->where('ok', true)->count();
        $messages = collect($rapport)->sum(fn($r) => count($r['tours']));
        $this->newLine();
        $this->info(sprintf('%d/%d cas réussis (%d %%) · %d messages · %d mensonges attrapés et corrigés par les hooks · %d ms par message en moyenne',
            $reussis, $total, $total ? round(100 * $reussis / $total) : 0, $messages,
            collect($rapport)->sum('corrections'),
            $messages ? (int) round(collect($rapport)->sum('ms') / $messages) : 0));
    }
}

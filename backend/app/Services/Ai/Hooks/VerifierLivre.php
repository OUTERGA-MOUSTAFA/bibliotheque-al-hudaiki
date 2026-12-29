<?php

namespace App\Services\Ai\Hooks;

use App\Models\Book;
use App\Services\Ai\BookRetriever;
use App\Services\Ai\RechercheTitre;
use Illuminate\Support\Facades\Log;

// Le livre dont parle l'utilisateur existe-t-il vraiment ? Le serveur le vérifie dans la base AVANT le modèle.
// S'il n'existe pas : le modèle reçoit le fait « pas dans le catalogue » + les livres les plus proches, et
// si sa réponse ne le dit pas clairement, elle est remplacée par une réponse du serveur.
class VerifierLivre extends Hook
{
    // Outils qui renvoient « Book not found » quand le modèle se trompe d'identifiant
    private const OUTILS_LIVRE = ['get_book', 'check_availability', 'propose_book_request', 'prepare_add_copies',
        'prepare_archive_book', 'prepare_update_book', 'find_cover_images', 'find_book_info'];

    // Pas de vérification : confirmation (« oui ») et messages sans rapport avec un livre
    private const SANS_VERIFICATION = ['confirm_request', 'smalltalk', 'out_of_scope', 'library_info', 'admin_stats'];

    // L'admin veut AJOUTER un livre (« zid ktab », « ajoute », « أضف »…)
    private const AJOUT = '/\\b(zid|zido|ajout\\w*|add|nouveau|nouvel|new|crée|creer|créer)\\b|أضف|اضف|زيد|زيدو|إضافة|اضافة|جديد/iu';

    public function __construct(private RechercheTitre $titres, private BookRetriever $retriever) {}

    // L'admin qui ajoute un nouveau livre : qu'il n'existe pas encore est normal
    private static function ajoutDeLivre(Tour $tour): bool
    {
        return $tour->admin() && (($tour->analyse['new_book'] ?? false) === true
            || ($tour->intention() === 'admin_catalog' && preg_match(self::AJOUT, $tour->message)));
    }

    public function avant(Tour $tour): void
    {
        $titre = $tour->analyse['book_title'] ?? null;
        if (! is_string($titre) || trim($titre) === '' || in_array($tour->intention(), self::SANS_VERIFICATION, true) || self::ajoutDeLivre($tour)) {
            return;
        }
        $titre = trim($titre);

        $trouve = $this->titres->trouver($titre, avecArchives: $tour->admin());
        if ($trouve['livre']) {
            $b = $tour->livre = $trouve['livre'];
            $tour->faits[] = "The book the user names EXISTS in the catalogue: book_id {$b->id} \"{$b->titre}\", "
                . max(0, (int) $b->stock) . ' copies available now, status ' . $b->statut . '.'
                . ($b->stock < 1 ? ' It can NOT be borrowed now: never say it is available.' : '');

            return;
        }

        $proches = $this->proches($titre, $trouve['proches'], $tour->admin());
        $tour->introuvable = ['titre' => $titre, 'proches' => array_map(fn(Book $b) => $b->titre, $proches)];
        $tour->outils->afficherLivres($proches);
        $tour->outils->actions[] = ['type' => 'book_not_found', 'query' => $titre, 'suggestions' => $tour->introuvable['proches']];
        $tour->faits[] = "NOT IN THE CATALOGUE: there is NO book titled \"{$titre}\" in this library (checked in the database). "
            . 'Say it clearly FIRST (never pretend it exists, never invent its stock or details), then propose the closest books: '
            . ($proches ? json_encode($tour->introuvable['proches'], JSON_UNESCAPED_UNICODE) : 'none found — offer another search') . '.'
            . ($tour->admin() ? ' If the admin wants to ADD it as a new book, that is fine: use prepare_create_book.' : '');
    }

    public function apresOutil(Tour $tour, string $outil, array $args, array $resultat): array
    {
        // Recherche sans résultat : le modèle doit le dire, avec les titres proches
        if ($outil === 'search_books' && ($resultat['count'] ?? null) === 0) {
            $requete = (string) ($args['query'] ?? '');
            $proches = $this->proches($requete, $this->titres->trouver($requete, $tour->admin())['proches'], $tour->admin());

            return $resultat + [
                'closest_books' => array_map(fn(Book $b) => $b->titre, $proches),
                'note' => 'Nothing in the catalogue matches. Say so clearly, then propose closest_books if any.',
            ];
        }

        $introuvable = ($resultat['error'] ?? $resultat['reason'] ?? null) === 'Book not found';
        if ($introuvable && in_array($outil, self::OUTILS_LIVRE, true)) {
            return $resultat + ['note' => 'This book_id does not exist. Use the book_id from RETRIEVED BOOKS or search_books; never invent an id.']
                + ($tour->introuvable ? ['closest_books' => $tour->introuvable['proches']] : []);
        }

        return $resultat;
    }

    public function apres(Tour $tour, string $texte): string
    {
        // L'admin a finalement préparé l'ajout de ce livre : rien à corriger
        $ajoutPrepare = collect($tour->resultats)->contains(fn($r) => $r['tool'] === 'prepare_create_book');
        if ($tour->introuvable && ! $ajoutPrepare && ! self::ditIntrouvable($texte)) {
            Log::warning('Assistant IA : livre introuvable non signalé par le modèle, réponse corrigée', ['titre' => $tour->introuvable['titre']]);
            $tour->corrections[] = 'livre_introuvable';

            return self::reponseIntrouvable($tour->langue(), $tour->introuvable['titre'], $tour->introuvable['proches']);
        }

        // Livre trouvé mais sans exemplaire : le modèle ne doit pas dire qu'il est disponible
        if ($tour->livre && $tour->livre->stock < 1 && ! $tour->admin() && self::ditDisponible($texte)) {
            Log::warning('Assistant IA : livre sans stock annoncé disponible, réponse corrigée', ['book_id' => $tour->livre->id]);
            $tour->corrections[] = 'stock_zero';

            return $texte . "\n\n" . ($tour->langue() === 'ar'
                ? "⚠️ تصحيح: **{$tour->livre->titre}** غير متوفر حالياً (0 نسخة)."
                : "⚠️ Correction : **{$tour->livre->titre}** n’a aucun exemplaire disponible pour le moment.");
        }

        return $texte;
    }

    // Titres proches : par le titre d'abord, puis par le sens (pgvector), sans doublon
    private function proches(string $titre, $parTitre, bool $admin): array
    {
        $livres = collect($parTitre)->keyBy('id');
        if ($livres->count() < 4 && trim($titre) !== '') {
            try {
                foreach ($this->retriever->rechercher($titre, avecArchives: $admin, limite: 4) as $b) {
                    $livres->put($b->id, $livres[$b->id] ?? $b);
                }
            } catch (\Throwable $e) {
                // recherche indisponible : les titres proches suffisent
            }
        }

        return $livres->take(4)->values()->all();
    }

    public static function ditIntrouvable(string $texte): bool
    {
        return (bool) preg_match('/(n[\'’]est pas (dans|disponible dans|au|présent|référencé)|n[\'’]existe pas|pas (été )?trouvé|introuvable|ne figure pas|'
            . 'n[\'’]avons pas|ne (le |la |les )?(possède|possédons|trouve) pas|pas dans (le|notre|nos) catalogue|aucun livre (intitulé|nommé|de ce titre)|'
            . 'غير موجود|ليس (موجود|متوفر|ا? ?في|لدينا|ضمن)|لا يوجد|لم (أجد|نجد|أعثر|نعثر)|ليس لدينا|لا نملك|غير مسجل|'
            . 'ma ?kayn(e)?ch|ma ?kaynach|ma ?l9it(ch|ouch|hach)?|ماكاين(ش)?|ما كاين(ش)?|مكاين(ش)?|ما لقيت(ش|هاش|وش)?|ملقيت|'
            . 'not in (the|our) catalog|we don[\'’]t have|do not have|not found|couldn[\'’]t find|could not find)/iu', $texte);
    }

    private static function ditDisponible(string $texte): bool
    {
        $nie = preg_match('/(pas|plus|non|aucun|غير|ليس|لا|ma ?kayn|ماكاين|ما كاين)\s*\S*\s*(disponible|متوفر|متاح|available)/iu', $texte);

        return ! $nie && (bool) preg_match('/(est disponible|disponible maintenant|متوفر|متاح|kayn f stock|is available)/iu', $texte);
    }

    public static function reponseIntrouvable(string $langue, string $titre, array $proches): string
    {
        $liste = implode("\n", array_map(fn($t) => "- **{$t}**", $proches));

        return match ($langue) {
            'ar' => "لم أجد «{$titre}» في فهرس المكتبة."
                . ($proches ? "\nهذه أقرب الكتب إليه:\n{$liste}\nهل يهمك أحدها؟" : "\nهل تريد أن أبحث عن كتاب آخر؟"),
            'en' => "I couldn't find “{$titre}” in the library catalogue."
                . ($proches ? "\nHere are the closest books:\n{$liste}\nIs one of them what you're looking for?" : "\nShall I look for another book?"),
            default => "Je n’ai pas trouvé « {$titre} » dans le catalogue de la bibliothèque."
                . ($proches ? "\nVoici les livres les plus proches :\n{$liste}\nL’un d’eux vous intéresse ?" : "\nVoulez-vous que je cherche un autre livre ?"),
        };
    }
}

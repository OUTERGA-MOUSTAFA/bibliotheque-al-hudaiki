<?php

namespace App\Services\Ai;

use App\Models\Book;
use Illuminate\Support\Collection;

// Retrouve un livre par son TITRE (pas par le sens) : sert aux hooks anti-mensonge pour savoir si le
// livre dont parle l'utilisateur existe vraiment, et sinon lesquels s'en approchent.
// Tolère les accents, la casse, les hamzas et voyelles arabes, et les petites fautes de frappe.
class RechercheTitre
{
    // À partir de ce score, c'est le même livre (titre identique, contenu dans l'autre, ou 1-2 fautes)
    public const MEME_LIVRE = 0.85;
    // En dessous, le titre ne ressemble pas assez pour être proposé comme « proche »
    private const PROCHE = 0.4;

    /**
     * @return array{livre: ?Book, score: float, proches: Collection<int, Book>}
     */
    public function trouver(string $titre, bool $avecArchives): array
    {
        $cherche = self::normaliser($titre);
        if (mb_strlen($cherche) < 2) {
            return ['livre' => null, 'score' => 0.0, 'proches' => collect()];
        }

        $scores = Book::query()
            ->when(! $avecArchives, fn($q) => $q->where('statut', '!=', 'archive'))
            ->limit(5000)
            ->get(['id', 'titre'])
            ->map(fn(Book $b) => ['id' => $b->id, 'score' => self::score($cherche, self::normaliser($b->titre))])
            ->filter(fn($s) => $s['score'] >= self::PROCHE)
            ->sortByDesc('score')
            ->take(5)
            ->values();

        $livres = Book::with('categorie')->whereIn('id', $scores->pluck('id'))->get()->keyBy('id');
        $meilleur = $scores->first();
        $trouve = $meilleur && $meilleur['score'] >= self::MEME_LIVRE ? $livres[$meilleur['id']] ?? null : null;

        return [
            'livre' => $trouve,
            'score' => (float) ($meilleur['score'] ?? 0),
            'proches' => $scores->map(fn($s) => $livres[$s['id']] ?? null)->filter()
                ->reject(fn(Book $b) => $trouve && $b->is($trouve))->values(),
        ];
    }

    public static function normaliser(string $texte): string
    {
        $t = mb_strtolower(trim($texte));
        // Voyelles et signes arabes, tatweel ; formes de alef / ya / ta marbouta / hamza
        $t = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $t) ?? $t;
        $t = strtr($t, [
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ئ' => 'ي', 'ؤ' => 'و', 'ة' => 'ه',
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'í' => 'i', 'ô' => 'o', 'ö' => 'o', 'ó' => 'o', 'û' => 'u', 'ù' => 'u', 'ü' => 'u',
            'ú' => 'u', 'ÿ' => 'y', 'œ' => 'oe', 'æ' => 'ae', '’' => "'",
        ]);
        // Ponctuation → espace, espaces multiples → un seul
        $t = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t) ?? $t;

        return trim(preg_replace('/\s+/u', ' ', $t) ?? $t);
    }

    // 1 = même titre. Contenu dans l'autre (« LangChain4j » / « LangChain4j in Action ») ou presque pareil (fautes).
    public static function score(string $a, string $b): float
    {
        if ($a === '' || $b === '') {
            return 0.0;
        }
        if ($a === $b) {
            return 1.0;
        }
        $courte = mb_strlen($a) <= mb_strlen($b) ? $a : $b;
        $longue = $courte === $a ? $b : $a;
        if (mb_strlen($courte) >= 4 && preg_match('/(^|\s)' . preg_quote($courte, '/') . '(\s|$)/u', $longue)) {
            return 0.9;
        }

        // Longueurs trop différentes : la distance ne peut pas donner un score utile (et elle coûte cher)
        $la = mb_strlen($a);
        $lb = mb_strlen($b);
        $lettres = abs($la - $lb) / max($la, $lb) > 0.5 ? 0.0 : 1 - self::distance($a, $b) / max($la, $lb);
        // Mots en commun (ordre différent, mot en plus…)
        $motsA = array_unique(explode(' ', $a));
        $motsB = array_unique(explode(' ', $b));
        $mots = count(array_intersect($motsA, $motsB)) / max(count(array_unique([...$motsA, ...$motsB])), 1);

        return round(max($lettres, $mots * 0.8), 3);
    }

    // Distance de Levenshtein sur les caractères (levenshtein() de PHP compte les octets : faux en arabe)
    private static function distance(string $a, string $b): int
    {
        $x = mb_str_split($a);
        $y = mb_str_split($b);
        $precedente = range(0, count($y));
        foreach ($x as $i => $ca) {
            $ligne = [$i + 1];
            foreach ($y as $j => $cb) {
                $ligne[] = min($precedente[$j + 1] + 1, $ligne[$j] + 1, $precedente[$j] + ($ca === $cb ? 0 : 1));
            }
            $precedente = $ligne;
        }

        return $precedente[count($y)];
    }
}

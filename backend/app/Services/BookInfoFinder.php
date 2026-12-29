<?php

namespace App\Services;

use App\Models\Book;
use App\Services\Ai\RechercheTitre;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

// Cherche les informations d'un livre (description, nombre de pages, auteurs, année) sur Google Books et
// Open Library, pour que l'admin les choisisse dans la conversation (human-in-the-loop) : rien n'est
// enregistré sans son choix puis son « oui ».
// Sécurité : seulement ces deux services, à des adresses fixées ici (le modèle ne choisit aucune URL), et le
// titre trouvé doit ressembler au titre du livre (sinon ce serait les infos d'un autre livre).
class BookInfoFinder
{
    // Titre trouvé assez proche du titre du livre pour être le même livre (« LangGraph4j » / « LangGraph4j in Action »)
    private const RESSEMBLANCE = 0.6;
    private const MAX_GOOGLE = 3;

    /**
     * @return list<array{source: string, titre: string, auteurs: list<string>, annee: ?string, langue: ?string, pages: ?int, texte: ?string}>
     */
    public function chercher(Book $book, ?string $requete = null): array
    {
        $titre = trim($requete ?: $book->titre);
        if ($titre === '') {
            return [];
        }
        $timeout = (int) config('services.google_books.timeout', 8);

        $reponses = Http::pool(fn (Pool $pool) => [
            $pool->as('google')->timeout($timeout)->acceptJson()->get('https://www.googleapis.com/books/v1/volumes', array_filter([
                'q' => 'intitle:' . $titre,
                'maxResults' => 8,
                'printType' => 'books',
                'fields' => 'items(volumeInfo(title,subtitle,authors,publishedDate,description,pageCount,language))',
                'key' => config('services.google_books.key'),
            ])),
            $pool->as('openlibrary')->timeout($timeout)->acceptJson()->withHeaders(['User-Agent' => 'BibliothequeAlHudaiki/1.0'])
                ->get('https://openlibrary.org/search.json', ['title' => $titre, 'limit' => 5,
                    'fields' => 'key,title,author_name,first_publish_year,number_of_pages_median,language']),
        ]);

        $cherche = RechercheTitre::normaliser($book->titre);
        $meme = fn(string $t) => RechercheTitre::score($cherche, RechercheTitre::normaliser($t)) >= self::RESSEMBLANCE;

        return [
            ...collect($this->google($reponses['google'] ?? null))->filter(fn($c) => $meme($c['titre']))->take(self::MAX_GOOGLE)->values()->all(),
            ...$this->openLibrary($reponses['openlibrary'] ?? null, $meme, $timeout),
        ];
    }

    private function google($reponse): array
    {
        if (! $reponse instanceof Response || ! $reponse->successful()) {
            $this->noter('Google Books', $reponse);

            return [];
        }

        return collect($reponse->json('items', []))->map(function ($item) {
            $v = $item['volumeInfo'] ?? [];

            return [
                'source' => 'Google Books',
                'titre' => trim(($v['title'] ?? '') . (! empty($v['subtitle']) ? ' : ' . $v['subtitle'] : '')),
                'auteurs' => array_slice(array_values(array_filter((array) ($v['authors'] ?? []), 'is_string')), 0, 3),
                'annee' => isset($v['publishedDate']) ? mb_substr((string) $v['publishedDate'], 0, 4) : null,
                'langue' => $v['language'] ?? null,
                'pages' => self::pages($v['pageCount'] ?? null),
                'texte' => self::texte($v['description'] ?? null),
            ];
        })->filter(fn($c) => $c['titre'] !== '')->values()->all();
    }

    // Open Library : la recherche donne les pages ; la description est sur la fiche de l'œuvre (un appel de plus)
    private function openLibrary($reponse, callable $meme, int $timeout): array
    {
        if (! $reponse instanceof Response || ! $reponse->successful()) {
            $this->noter('Open Library', $reponse);

            return [];
        }
        $doc = collect($reponse->json('docs', []))->first(fn($d) => is_string($d['title'] ?? null) && $meme($d['title']));
        if (! $doc) {
            return [];
        }

        $texte = null;
        // La clé doit être exactement /works/OL…W : on ne construit jamais une autre adresse
        if (is_string($doc['key'] ?? null) && preg_match('#^/works/OL\d+W$#', $doc['key'])) {
            try {
                $oeuvre = Http::timeout($timeout)->acceptJson()->withHeaders(['User-Agent' => 'BibliothequeAlHudaiki/1.0'])
                    ->get('https://openlibrary.org' . $doc['key'] . '.json');
                $description = $oeuvre->successful() ? $oeuvre->json('description') : null;
                $texte = self::texte(is_array($description) ? ($description['value'] ?? null) : $description);
            } catch (\Throwable $e) {
                $this->noter('Open Library', $e);
            }
        }

        return [[
            'source' => 'Open Library',
            'titre' => (string) $doc['title'],
            'auteurs' => array_slice(array_values(array_filter((array) ($doc['author_name'] ?? []), 'is_string')), 0, 3),
            'annee' => isset($doc['first_publish_year']) ? (string) (int) $doc['first_publish_year'] : null,
            'langue' => is_array($doc['language'] ?? null) ? ($doc['language'][0] ?? null) : null,
            'pages' => self::pages($doc['number_of_pages_median'] ?? null),
            'texte' => $texte,
        ]];
    }

    // Texte brut : sans HTML (Google en met), sans entités, espaces normalisés
    public static function texte(mixed $brut): ?string
    {
        if (! is_string($brut)) {
            return null;
        }
        $t = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", $brut)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = trim(preg_replace("/[ \t]+/u", ' ', preg_replace("/\n{3,}/u", "\n\n", str_replace("\r", '', $t)) ?? $t) ?? $t);

        return mb_strlen($t) >= 20 ? $t : null;
    }

    private static function pages(mixed $n): ?int
    {
        return is_numeric($n) && (int) $n >= 1 && (int) $n <= 20000 ? (int) $n : null;
    }

    // Coupe proprement à la fin d'une phrase (ou d'un mot) sans dépasser $max caractères
    public static function couper(string $texte, int $max): string
    {
        if (mb_strlen($texte) <= $max) {
            return $texte;
        }
        $debut = mb_substr($texte, 0, $max);
        $fin = max(mb_strrpos($debut, '. ') ?: 0, mb_strrpos($debut, '! ') ?: 0, mb_strrpos($debut, '? ') ?: 0);
        if ($fin > $max * 0.5) {
            return mb_substr($debut, 0, $fin + 1);
        }

        return rtrim(mb_substr($debut, 0, (mb_strrpos($debut, ' ') ?: $max - 1)), " ,;:") . '…';
    }

    private function noter(string $source, $reponse): void
    {
        Log::warning("Infos livre : {$source} ne répond pas", [
            'status' => $reponse instanceof Response ? $reponse->status() : null,
            'error' => $reponse instanceof \Throwable ? mb_substr($reponse->getMessage(), 0, 200) : null,
        ]);
    }
}

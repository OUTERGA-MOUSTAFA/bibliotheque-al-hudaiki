<?php

namespace App\Services;

use App\Models\Book;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

// Cherche des couvertures pour un livre sur Google Books et Open Library (gratuits, sans compte),
// pour que l'admin en choisisse une dans la conversation avec l'assistant.
// Sécurité : seules des images de ces deux services sont proposées puis téléchargées (HOTES_AUTORISES) ;
// le modèle d'IA ne peut jamais faire télécharger une adresse de son choix au serveur (SSRF).
class CoverFinder
{
    public const HOTES_AUTORISES = ['books.google.com', 'books.googleusercontent.com', 'covers.openlibrary.org'];
    private const MAX = 6;

    /** @return array<int, array{n: int, url: string, source: string, label: string}> */
    public function chercher(Book $book, ?string $requete = null): array
    {
        $titre = trim($requete ?: $book->titre);
        if ($titre === '') {
            return [];
        }

        $cle = config('services.google_books.key');
        $timeout = (int) config('services.google_books.timeout', 8);

        // Les deux services en parallèle : la recherche ne dure pas plus que le plus lent des deux
        $reponses = Http::pool(fn (Pool $pool) => [
            $pool->as('google')->timeout($timeout)->acceptJson()->get('https://www.googleapis.com/books/v1/volumes', array_filter([
                'q' => 'intitle:' . $titre,
                'maxResults' => 8,
                'printType' => 'books',
                'key' => $cle,
            ])),
            $pool->as('openlibrary')->timeout($timeout)->acceptJson()->withHeaders(['User-Agent' => 'BibliothequeAlHudaiki/1.0'])
                ->get('https://openlibrary.org/search.json', ['title' => $titre, 'limit' => 6, 'fields' => 'title,author_name,cover_i']),
        ]);

        $candidats = [...$this->google($reponses['google'] ?? null), ...$this->openLibrary($reponses['openlibrary'] ?? null)];

        // Sans doublon, adresses sûres seulement, numérotées 1..N pour que l'admin choisisse
        $vus = [];
        $resultat = [];
        foreach ($candidats as $c) {
            if (count($resultat) >= self::MAX || isset($vus[$c['url']]) || ! self::adresseAutorisee($c['url'])) {
                continue;
            }
            $vus[$c['url']] = true;
            $resultat[] = ['n' => count($resultat) + 1] + $c;
        }

        return $resultat;
    }

    public static function adresseAutorisee(string $url): bool
    {
        $parts = parse_url($url);

        return ($parts['scheme'] ?? null) === 'https'
            && in_array(strtolower($parts['host'] ?? ''), self::HOTES_AUTORISES, true)
            && ! isset($parts['user']) && ! isset($parts['port']);
    }

    private function google($reponse): array
    {
        if (! $reponse instanceof \Illuminate\Http\Client\Response || ! $reponse->successful()) {
            $this->noter('Google Books', $reponse);
            return [];
        }

        return collect($reponse->json('items', []))->map(function ($item) {
            $liens = $item['volumeInfo']['imageLinks'] ?? [];
            $url = $liens['extraLarge'] ?? $liens['large'] ?? $liens['medium'] ?? $liens['small'] ?? $liens['thumbnail'] ?? null;
            if (! $url) {
                return null;
            }
            // https, sans le coin corné ajouté par Google, et la plus grande taille proposée
            $url = str_replace(['http://', '&edge=curl'], ['https://', ''], $url);
            if (isset($liens['thumbnail']) && $url === str_replace(['http://', '&edge=curl'], ['https://', ''], $liens['thumbnail'])) {
                $url = preg_replace('/([?&])zoom=\d/', '$1zoom=0', $url);
            }

            return ['url' => $url, 'source' => 'Google Books', 'label' => $this->libelle($item['volumeInfo']['title'] ?? '', $item['volumeInfo']['authors'] ?? [])];
        })->filter()->values()->all();
    }

    private function openLibrary($reponse): array
    {
        if (! $reponse instanceof \Illuminate\Http\Client\Response || ! $reponse->successful()) {
            $this->noter('Open Library', $reponse);
            return [];
        }

        return collect($reponse->json('docs', []))->filter(fn ($d) => ! empty($d['cover_i']))->map(fn ($d) => [
            'url' => 'https://covers.openlibrary.org/b/id/' . (int) $d['cover_i'] . '-L.jpg',
            'source' => 'Open Library',
            'label' => $this->libelle($d['title'] ?? '', $d['author_name'] ?? []),
        ])->values()->all();
    }

    private function libelle(string $titre, array $auteurs): string
    {
        return mb_substr(trim($titre . ($auteurs ? ' — ' . implode(', ', array_slice($auteurs, 0, 2)) : '')), 0, 120);
    }

    private function noter(string $source, $reponse): void
    {
        Log::warning("Couvertures : {$source} ne répond pas", [
            'status' => $reponse instanceof \Illuminate\Http\Client\Response ? $reponse->status() : null,
            'error' => $reponse instanceof \Throwable ? mb_substr($reponse->getMessage(), 0, 200) : null,
        ]);
    }
}

<?php

namespace App\Services;

use App\Models\Book;
use App\Models\HeroSlide;
use App\Models\Sponsor;
use Cloudinary\Api\Upload\UploadApi;
use Cloudinary\Configuration\Configuration;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;

class ImageUploader
{
    // Dossier Cloudinary du site : on ne supprime jamais rien en dehors
    private const DOSSIER = 'al-hudaiki';

    // Images envoyées par l'admin ou les lecteurs : Cloudinary les réduit dès l'envoi, les recompresse
    // et les ENREGISTRE EN WEBP (« format »), quel que soit le fichier reçu (jpg, png ou webp).
    // Le WebP pèse 25 à 35 % de moins qu'un JPEG de même qualité : premier affichage plus rapide.
    // Formats limités côté Cloudinary aussi : un fichier qui passerait la validation Laravel
    // sans être une vraie image est refusé une seconde fois.
    private const OPTIONS = [
        // Couvertures : une photo de 6000 px devient ~1200 px
        'books' => [
            'allowed_formats' => ['jpg', 'jpeg', 'png', 'webp'],
            'format' => 'webp',
            'transformation' => [['width' => 1200, 'height' => 1600, 'crop' => 'limit', 'quality' => 'auto:good']],
        ],
        // Photos de profil : carré 400 px centré sur le visage s'il y en a un
        'avatars' => [
            'allowed_formats' => ['jpg', 'jpeg', 'png', 'webp'],
            'format' => 'webp',
            'transformation' => [['width' => 400, 'height' => 400, 'crop' => 'fill', 'gravity' => 'auto', 'quality' => 'auto:good']],
        ],
        // Bannières de l'accueil : grandes images, largeur limitée à 2000 px
        'hero' => [
            'allowed_formats' => ['jpg', 'jpeg', 'png', 'webp'],
            'format' => 'webp',
            'transformation' => [['width' => 2000, 'crop' => 'limit', 'quality' => 'auto:good']],
        ],
    ];

    // Envoie l'image sur Cloudinary et renvoie son URL https. Le détail d'une erreur reste dans les logs.
    public function upload(UploadedFile $file, string $folder): string
    {
        return $this->envoyer($file, $folder)['url'];
    }

    /** @return array{url: string, public_id: string} */
    public function envoyer(UploadedFile $file, string $folder): array
    {
        try {
            $this->configurer();
            $upload = (new UploadApi())->upload($file->getRealPath(), array_merge(
                ['folder' => self::DOSSIER . "/{$folder}", 'resource_type' => 'image'],
                self::OPTIONS[$folder] ?? [],
            ));

            return ['url' => $upload['secure_url'], 'public_id' => $upload['public_id']];
        } catch (\Throwable $e) {
            Log::error('Upload Cloudinary échoué', ['folder' => $folder, 'error' => $e->getMessage()]);
            abort(502, __("L'envoi de l'image a échoué. Réessayez plus tard."));
        }
    }

    // Envoi depuis une adresse https d'un service autorisé (couverture choisie par l'admin dans l'assistant) :
    // Cloudinary télécharge l'image lui-même, puis applique les mêmes réglages (WebP, taille max…)
    /** @return array{url: string, public_id: string} */
    public function envoyerDepuisUrl(string $url, string $folder): array
    {
        if (! CoverFinder::adresseAutorisee($url)) {
            abort(422, __('Adresse d\'image non autorisée.'));
        }

        try {
            $this->configurer();
            $upload = (new UploadApi())->upload($url, array_merge(
                ['folder' => self::DOSSIER . "/{$folder}", 'resource_type' => 'image'],
                self::OPTIONS[$folder] ?? [],
            ));

            return ['url' => $upload['secure_url'], 'public_id' => $upload['public_id']];
        } catch (\Throwable $e) {
            Log::error('Upload Cloudinary (adresse) échoué', ['folder' => $folder, 'error' => $e->getMessage()]);
            abort(502, __("L'envoi de l'image a échoué. Réessayez plus tard."));
        }
    }

    // Efface une image par son public_id (photos de profil : une image n'appartient qu'à un lecteur).
    // Jamais en dehors du dossier du site ; un échec est seulement noté dans les logs.
    public function supprimerParId(?string $publicId): void
    {
        if (! $publicId || ! str_starts_with($publicId, self::DOSSIER . '/')) {
            return;
        }

        try {
            $this->detruire($publicId);
        } catch (\Throwable $e) {
            Log::warning('Suppression Cloudinary échouée', ['public_id' => $publicId, 'error' => $e->getMessage()]);
        }
    }

    // Efface de Cloudinary une image qui n'est plus utilisée nulle part sur le site.
    // Ne fait rien pour une image externe (Unsplash, logo collé par URL…) ou encore utilisée ailleurs.
    // Un échec n'empêche jamais l'action de l'admin : il est seulement noté dans les logs.
    public function supprimerSiInutilisee(?string $url): void
    {
        $publicId = $this->publicId($url);
        if ($publicId === null || $this->encoreUtilisee($url)) {
            return;
        }

        try {
            $this->detruire($publicId);
        } catch (\Throwable $e) {
            Log::warning('Suppression Cloudinary échouée', ['public_id' => $publicId, 'error' => $e->getMessage()]);
        }
    }

    // « https://res.cloudinary.com/<compte>/image/upload/v123/al-hudaiki/books/abc.jpg » → « al-hudaiki/books/abc »
    public function publicId(?string $url): ?string
    {
        $compte = config('services.cloudinary.cloud_name');
        if (! $url || ! $compte) {
            return null;
        }

        $motif = '#^https?://res\.cloudinary\.com/' . preg_quote($compte, '#')
            . '/image/upload/(?:[^/]+/)*?(' . self::DOSSIER . '/[^?\#]+?)(?:\.[a-z0-9]+)?(?:[?\#].*)?$#i';

        return preg_match($motif, $url, $m) ? $m[1] : null;
    }

    protected function detruire(string $publicId): void
    {
        $this->configurer();
        $resultat = (new UploadApi())->destroy($publicId, ['invalidate' => true]);

        // « not found » : déjà supprimée, rien à signaler
        if (! in_array($resultat['result'] ?? null, ['ok', 'not found'], true)) {
            Log::warning('Suppression Cloudinary refusée', ['public_id' => $publicId, 'result' => $resultat['result'] ?? null]);
        }
    }

    private function encoreUtilisee(string $url): bool
    {
        return Book::withTrashed()->where('image', $url)->exists()
            || HeroSlide::where('image', $url)->exists()
            || Sponsor::where('logo', $url)->exists();
    }

    private function configurer(): void
    {
        Configuration::instance([
            'cloud' => [
                'cloud_name' => config('services.cloudinary.cloud_name'),
                'api_key' => config('services.cloudinary.api_key'),
                'api_secret' => config('services.cloudinary.api_secret'),
            ],
            'url' => ['secure' => true],
        ]);
    }
}

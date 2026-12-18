<?php

namespace App\Models;

use App\Services\ImageUploader;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Photo de profil d'un lecteur (voir la migration create_photos_table).
// Donnée personnelle : jamais transmise à l'assistant IA (ni ses outils, ni sa mémoire ne la lisent).
class Photo extends Model
{
    // Avatars dessinés du site : frontend/public/avatars/<clé>.svg
    public const AVATARS = ['livre', 'lune', 'etoile', 'palmier', 'plume', 'montagne', 'lampe', 'globe'];

    protected $fillable = ['type', 'avatar', 'url', 'public_id'];

    // Seul ce qu'il faut pour l'afficher sort de l'API
    protected $visible = ['type', 'avatar', 'url'];

    protected static function booted(): void
    {
        // Image envoyée remplacée ou supprimée : on libère aussi Cloudinary (après la réponse)
        static::deleted(function (Photo $photo) {
            if ($photo->public_id) {
                $publicId = $photo->public_id;
                defer(fn () => app(ImageUploader::class)->supprimerParId($publicId));
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

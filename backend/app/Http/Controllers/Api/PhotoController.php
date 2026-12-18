<?php

namespace App\Http\Controllers\Api;

use App\Models\Photo;
use App\Services\ImageUploader;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;

// Photo de profil du lecteur connecté : avatar du site, image envoyée (convertie en WebP), ou initiales.
// Chacun ne modifie que SA photo (aucun identifiant dans l'URL).
class PhotoController extends Controller
{
    // Choisir un des avatars dessinés du site
    public function avatar(Request $request)
    {
        $validated = $request->validate(['avatar' => ['required', 'string', Rule::in(Photo::AVATARS)]]);

        return $this->remplacer($request, ['type' => 'avatar', 'avatar' => $validated['avatar']]);
    }

    // Envoyer sa propre photo : jpeg / png / webp, 2 Mo max, enregistrée en .webp 400×400 sur Cloudinary
    public function upload(Request $request, ImageUploader $uploader)
    {
        $request->validate([
            'image' => 'required|image|mimes:jpeg,jpg,png,webp|max:2048|dimensions:min_width=64,min_height=64,max_width=6000,max_height=6000',
        ]);

        $image = $uploader->envoyer($request->file('image'), 'avatars');

        try {
            return $this->remplacer($request, ['type' => 'upload', 'url' => $image['url'], 'public_id' => $image['public_id']]);
        } catch (\Throwable $e) {
            $uploader->supprimerParId($image['public_id']); // pas d'image orpheline si l'enregistrement échoue
            throw $e;
        }
    }

    // Retirer sa photo : le site affiche de nouveau les initiales
    public function destroy(Request $request)
    {
        $request->user()->photo()->first()?->delete();
        $request->user()->setRelation('photo', null);

        return response()->json(['photo' => null]);
    }

    private function remplacer(Request $request, array $donnees)
    {
        $user = $request->user();

        // L'ancienne ligne est supprimée (son image Cloudinary aussi, après la réponse) puis remplacée
        // (lu en base, pas dans la relation déjà chargée : toujours l'état réel)
        $user->photo()->first()?->delete();
        $photo = $user->photo()->create($donnees + ['avatar' => null, 'url' => null, 'public_id' => null]);
        $user->setRelation('photo', $photo);

        return response()->json(['photo' => $photo]);
    }
}

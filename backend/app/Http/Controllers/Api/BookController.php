<?php

namespace App\Http\Controllers\Api;

use App\Models\Book;
use App\Models\Review;
use App\Support\Like;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controller;
use App\Services\CatalogueService;
use App\Services\ImageUploader;

class BookController extends Controller
{
    // Couverture : vraie image (contenu vérifié, pas seulement l'extension), formats web courants,
    // 5 Mo maximum, dimensions raisonnables (une image géante ou minuscule est refusée).
    // Le SVG est exclu : il peut contenir du script.
    private const REGLE_IMAGE = 'nullable|image|mimes:jpeg,jpg,png,webp|max:5120|dimensions:min_width=100,min_height=100,max_width=8000,max_height=8000';

    // Public : les livres archivés ne sont jamais visibles
    public function index(Request $request)
    {
        $query = Book::with('categorie')->where('statut', '!=', 'archive');

        if (in_array($request->statut, ['disponible', 'emprunte'], true)) {
            $query->where('statut', $request->statut);
        }

        return response()->json($this->filtrer($query, $request)->paginate($this->perPage($request)));
    }

    // Admin : tous les livres, archivés compris (filtre ?statut=archive possible)
    public function adminIndex(Request $request)
    {
        $query = Book::with('categorie');

        if (in_array($request->statut, ['disponible', 'emprunte', 'archive'], true)) {
            $query->where('statut', $request->statut);
        } elseif ($request->statut === 'actifs') {
            // Page « Livres » de l'admin : tout sauf les archivés (qui ont leur propre page)
            $query->where('statut', '!=', 'archive');
        }

        return response()->json($this->filtrer($query, $request)->paginate($this->perPage($request)));
    }

    // Public : combien de livres sont arrivés aujourd'hui, ces 7 jours, ces 30 jours (une seule requête)
    public function nouveautes()
    {
        $colonnes = [];
        $valeurs = [];
        foreach (Book::PERIODES_NOUVEAUTES as $periode) {
            $colonnes[] = "COUNT(*) FILTER (WHERE created_at >= ?) AS {$periode}";
            $valeurs[] = Book::debutNouveautes($periode);
        }
        $ligne = Book::where('statut', '!=', 'archive')
            ->where('created_at', '>=', Book::debutNouveautes('mois'))
            ->selectRaw(implode(', ', $colonnes), $valeurs)
            ->toBase()->first();

        return response()->json(collect(Book::PERIODES_NOUVEAUTES)->mapWithKeys(fn($p) => [$p => (int) ($ligne->{$p} ?? 0)]));
    }

    public function show(Book $book)
    {
        abort_if($book->statut === 'archive', 404);

        // Les 30 avis les plus récents seulement (un livre très lu peut en avoir des milliers) ;
        // le nombre total vient de la base
        $book->load([
            'categorie',
            'reviews' => fn($q) => $q->latest()->limit(30),
            'reviews.user:id,nom,prenom',
            'reviews.user.photo',
        ])->loadCount('reviews');

        // Route publique : si un token est envoyé, on personnalise la réponse pour ce lecteur.
        // Le @var indique à l'éditeur le vrai type (sinon il ne voit que l'interface Authenticatable).
        /** @var \App\Models\User|null $user */
        $user = auth('sanctum')->user();

        // Son propre avis, même s'il n'est pas parmi les 30 derniers
        $monAvis = $user ? ($book->reviews->firstWhere('user_id', $user->id) ?? $book->reviews()->with('user.photo')->where('user_id', $user->id)->first()) : null;

        return response()->json(array_merge($book->toArray(), [
            // Auteurs des avis : prénom + initiale, avatar dessiné seulement (Review::pourLePublic)
            'reviews' => $book->reviews->map(fn(Review $r) => $r->pourLePublic())->values(),
            'is_favorited' => $user ? $book->favorites()->where('user_id', $user->id)->exists() : false,
            'can_review' => $user ? Review::peutNoter($user, $book) : false,
            'my_review' => $monAvis?->pourLePublic(),
        ]));
    }

    public function store(Request $request)
    {
        // Mêmes règles et même création que l'assistant IA (CatalogueService)
        $validated = $request->validate(CatalogueService::reglesLivre() + ['image' => self::REGLE_IMAGE]);

        $image = $request->hasFile('image') ? $this->uploadImage($request->file('image')) : null;
        $donnees = \Illuminate\Support\Arr::except($validated, 'image');

        $book = $this->enregistrerAvecImage(['image' => $image], fn() => app(CatalogueService::class)->creerLivre($donnees, $image));

        return response()->json($book->load('categorie'), 201);
    }

    // PUT JSON, ou POST multipart avec _method=PUT pour changer l'image.
    // Mêmes règles que l'assistant (CatalogueService). stock_initial : le stock affiché à l'ouverture du
    // formulaire ; un stock changé entre-temps (prêt, retour…) n'est jamais écrasé sans le savoir (409).
    public function update(Request $request, Book $book, CatalogueService $catalogue)
    {
        $request->validate(['image' => self::REGLE_IMAGE, 'stock_initial' => 'nullable|integer|min:0']);
        $donnees = $catalogue->validerModification($request->except(['image', 'stock_initial', '_method']));

        $image = $request->hasFile('image') ? $this->uploadImage($request->file('image')) : null;
        if ($image) {
            $donnees['image'] = $image;
        }

        $book = $this->enregistrerAvecImage(['image' => $image],
            fn() => $catalogue->modifierSansConflit($book->id, $donnees, $request->input('stock_initial')));

        return response()->json($book->load('categorie'));
    }

    public function archive(Book $book)
    {
        $book->update(['statut' => 'archive']);
        return response()->json($book);
    }

    public function restore(Book $book)
    {
        $book->update(['statut' => $book->stock > 0 ? 'disponible' : 'emprunte']);
        return response()->json(['message' => __('Livre restauré'), 'book' => $book]);
    }

    public function destroy(Book $book)
    {
        if ($book->loans()->whereNull('date_retour_reelle')->exists()) {
            abort(422, __('Ce livre a des exemplaires non rendus : archivez-le plutôt.'));
        }

        $book->delete();
        return response()->noContent();
    }

    // ───────────────────────── Helpers ─────────────────────────

    private function filtrer($query, Request $request)
    {
        // Paramètres lus comme du texte : un tableau (?q[]=x) est ignoré au lieu de faire planter la requête
        if ($search = $this->texte($request, 'q', 100)) {
            // whereLike = insensible à la casse (ILIKE sur PostgreSQL)
            $query->where(function ($q) use ($search) {
                $motif = Like::contient($search);
                $q->whereLike('titre', $motif)
                    ->orWhereLike('resume', $motif)
                    ->orWhereLike('description', $motif);
            });
        }
        if ($categorie = $this->texte($request, 'categorie', 10)) $query->where('categorie_id', (int) $categorie);
        if ($langue = $this->texte($request, 'langue', 5)) $query->where('langue', $langue);
        if ($request->disponible === 'true') $query->where('stock', '>', 0);
        if ($request->disponible === 'false') $query->where('stock', '<=', 0);
        // ?nouveau=jour|semaine|mois : livres ajoutés aujourd'hui, ces 7 jours, ces 30 jours
        if (in_array($request->input('nouveau'), Book::PERIODES_NOUVEAUTES, true)) $query->nouveautes($request->input('nouveau'));

        match ($request->tri) {
            'populaire' => $query->orderByDesc('nb_emprunts'),
            'alpha' => $query->orderBy('titre'),
            default => $query->latest(),
        };

        return $query;
    }

    // Valeur texte d'un paramètre, coupée à $max caractères ; null si absente, vide ou envoyée en tableau
    private function texte(Request $request, string $cle, int $max): ?string
    {
        $valeur = $request->input($cle);

        return is_string($valeur) && trim($valeur) !== '' ? mb_substr(trim($valeur), 0, $max) : null;
    }

    private function perPage(Request $request): int
    {
        return min(max((int) ($request->per_page ?: 12), 1), 50);
    }

    // Si l'enregistrement échoue après l'envoi de la nouvelle image, elle est effacée de Cloudinary
    // (sinon elle y resterait sans être utilisée). L'ancienne image, elle, n'est effacée
    // qu'une fois le livre réellement mis à jour (voir LibereImageCloudinary).
    private function enregistrerAvecImage(array $validated, callable $enregistrer): mixed
    {
        try {
            return $enregistrer();
        } catch (\Throwable $e) {
            if (isset($validated['image']) && $validated['image'] !== Book::IMAGE_PAR_DEFAUT) {
                app(ImageUploader::class)->supprimerSiInutilisee($validated['image']);
            }
            throw $e;
        }
    }

    private function uploadImage(UploadedFile $file): string
    {
        return app(ImageUploader::class)->upload($file, 'books');
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Models\AiConversation;
use App\Models\LoanRequest;
use App\Services\LoanService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

// Demandes d'emprunt créées depuis l'assistant IA, validées ou refusées par l'admin
class LoanRequestController extends Controller
{
    public function __construct(private LoanService $loans) {}

    // Lecteur : ses demandes (les plus récentes d'abord)
    public function mine(Request $request)
    {
        $this->loans->expirerSiBesoin();
        $demandes = $request->user()->loanRequests()
            ->with('book:id,titre,slug,image,stock,statut')
            ->latest()
            ->limit(50)
            ->get()
            ->map(fn(LoanRequest $d) => $this->format($d));

        return response()->json(['data' => $demandes]);
    }

    // Lecteur : confirme la demande proposée par l'assistant (le bouton « Confirmer »)
    public function store(Request $request)
    {
        $validated = $request->validate([
            'book_id' => 'required|integer|exists:books,id',
            'borrow_days' => 'required|integer|min:1|max:365',
            'date_retrait' => 'nullable|date_format:Y-m-d',
        ]);

        $demande = $this->loans->demander($request->user()->id, $validated['book_id'], $validated['borrow_days'], $validated['date_retrait'] ?? null);

        // La proposition de l'assistant pour ce livre est réglée : un « oui » plus tard ne la renverra pas
        $conversation = AiConversation::where('user_id', $request->user()->id)->first();
        $proposition = $conversation?->proposition ?? [];
        $livre = $proposition['data']['book_id'] ?? $proposition['book_id'] ?? 0;
        if ($conversation && (int) $livre === (int) $validated['book_id']) {
            $conversation->update(['proposition' => null]);
        }

        return response()->json([
            'message' => __("Demande envoyée. L'administrateur va la confirmer."),
            'request' => $this->format($demande->load('book')),
        ], 201);
    }

    // Lecteur : annule sa propre demande tant qu'elle n'est pas traitée
    public function cancel(Request $request, LoanRequest $loanRequest)
    {
        abort_if($loanRequest->user_id !== $request->user()->id, 404);
        if ($loanRequest->statut !== LoanRequest::EN_ATTENTE) {
            abort(422, __('Cette demande a déjà été traitée.'));
        }

        $loanRequest->update(['statut' => LoanRequest::ANNULEE]);

        return response()->json(['message' => __('Demande annulée')]);
    }

    // Admin : demandes en attente (par défaut) ou historique (?statut=tous)
    public function index(Request $request)
    {
        $this->loans->expirerSiBesoin();

        $query = LoanRequest::with(['book:id,titre,slug,image,stock,statut,max_borrow_days', 'user:id,nom,prenom,telephone,statut', 'user.photo'])
            ->orderBy('created_at');

        if ($request->statut !== 'tous') {
            $query->enAttente();
        }

        return response()->json(['data' => $query->limit(200)->get()->map(fn(LoanRequest $d) => $this->format($d, admin: true))]);
    }

    public function approve(Request $request, LoanRequest $loanRequest)
    {
        $demande = $this->loans->approuver($loanRequest, $request->user());

        return response()->json(['message' => __('Demande approuvée'), 'request' => $this->format($demande->load(['book', 'user']), admin: true)]);
    }

    public function reject(Request $request, LoanRequest $loanRequest)
    {
        $validated = $request->validate(['motif' => 'nullable|string|max:255']);
        $demande = $this->loans->refuser($loanRequest, $request->user(), $validated['motif'] ?? null);

        return response()->json(['message' => __('Demande refusée'), 'request' => $this->format($demande->load(['book', 'user']), admin: true)]);
    }

    private function format(LoanRequest $d, bool $admin = false): array
    {
        $data = [
            'id' => $d->id,
            'statut' => $d->statut,
            'borrow_days' => $d->borrow_days,
            'date_retrait' => $d->date_retrait?->toDateString(),
            'motif_refus' => $d->motif_refus,
            'created_at' => $d->created_at?->toIso8601String(),
            'decided_at' => $d->decided_at?->toIso8601String(),
            'book' => $d->book ? [
                'id' => $d->book->id,
                'titre' => $d->book->titre,
                'slug' => $d->book->slug,
                'image' => $d->book->image,
                'stock' => $d->book->stock,
                'statut' => $d->book->statut,
            ] : null,
        ];

        if ($admin) {
            $data['lecteur'] = $d->user ? [
                'id' => $d->user->id,
                'nom' => $d->user->nom,
                'prenom' => $d->user->prenom,
                'photo' => $d->user->photo,
                'telephone' => $d->user->telephone,
            ] : null;
        }

        return $data;
    }
}

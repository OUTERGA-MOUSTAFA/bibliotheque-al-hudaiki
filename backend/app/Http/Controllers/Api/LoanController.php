<?php

namespace App\Http\Controllers\Api;

use App\Models\Book;
use App\Models\Loan;
use App\Services\LoanService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

class LoanController extends Controller
{
    public function __construct(private LoanService $loans) {}

    // Mes emprunts (lecteur)
    public function myLoans(Request $request)
    {
        $this->loans->expirerSiBesoin();
        $loans = $request->user()
            ->loans()
            ->with('book')
            ->latest()
            ->get()
            ->map(fn(Loan $loan) => [
                'id' => $loan->id,
                'book' => $loan->book,
                'date_pret' => $loan->date_pret?->toDateString(),
                'date_retour_prevue' => $loan->date_retour_prevue?->toDateString(),
                'date_retour_reelle' => $loan->date_retour_reelle?->toDateString(),
                'a_retirer' => ! $loan->retire_at && ! $loan->date_retour_reelle,
                'statut' => $this->statut($loan),
                'jours_restants' => $loan->date_retour_reelle ? null
                    : max(0, (int) today()->diffInDays($loan->date_retour_prevue, false)),
                'jours_retard' => $loan->date_retour_reelle ? null : $this->joursRetard($loan),
            ]);

        return response()->json(['data' => $loans]);
    }

    // Emprunt par le lecteur connecté (règles et verrous : voir LoanService)
    public function store(Request $request, LoanService $loans)
    {
        $validated = $request->validate([
            'book_id' => 'required|integer|exists:books,id',
            'borrow_duration' => 'required|integer|min:1',
        ]);

        // Le livre est réservé à partir d'aujourd'hui et doit être retiré au comptoir : sinon le prêt est annulé
        // automatiquement après LIBRARY_PICKUP_GRACE_DAYS jours et l'exemplaire revient au stock. Avant, il était
        // marqué « retiré » tout de suite : un compte pouvait bloquer des livres sans jamais venir.
        $loan = $loans->emprunter($request->user()->id, $validated['book_id'], $validated['borrow_duration'], \Illuminate\Support\Carbon::parse(LoanService::aujourdhui()->toDateString()));

        return response()->json($loan->load('book'), 201);
    }

    // Admin : liste des prêts en cours (les livres « à retirer » d'abord, puis par date de retour)
    public function index()
    {
        $this->loans->expirerSiBesoin();
        $loans = Loan::with(['book', 'user.photo'])
            ->enCours()
            ->orderByRaw('retire_at IS NOT NULL')
            ->orderBy('date_retour_prevue')
            ->get()
            ->map(fn(Loan $l) => [
                'id' => $l->id,
                'lecteur' => $l->user ? [
                    'id' => $l->user->id,
                    'nom' => $l->user->nom,
                    'prenom' => $l->user->prenom,
                    'photo' => $l->user->photo,
                    'telephone' => $l->user->telephone,
                ] : null,
                'livre' => $l->book ? [
                    'id' => $l->book->id,
                    'titre' => $l->book->titre,
                    'image' => $l->book->image,
                ] : null,
                'date_pret' => $l->date_pret?->toDateString(),
                'date_retour_prevue' => $l->date_retour_prevue?->toDateString(),
                // Livre réservé mais pas encore retiré : annulé automatiquement après ce jour-là
                'a_retirer' => ! $l->retire_at,
                'annule_apres' => $l->retire_at ? null : $l->date_pret?->copy()->addDays((int) config('library.pickup_grace_days', 2))->toDateString(),
                'jours_retard' => $this->joursRetard($l),
            ]);

        return response()->json(['data' => $loans]);
    }

    // Admin : le lecteur est venu chercher le livre réservé
    public function pickedUp(Loan $loan)
    {
        $loan = $this->loans->marquerRetire($loan);

        return response()->json(['message' => __('Retrait enregistré'), 'loan' => $loan]);
    }

    // Admin : enregistrer le retour d'un livre
    public function returnBook(Loan $loan)
    {
        // Même règle que l'assistant de l'admin (LoanService)
        $loan = $this->loans->rendre($loan);

        return response()->json(['message' => __('Livre retourné'), 'loan' => $loan->fresh('book')]);
    }

    // Admin : supprimer un prêt (erreur de saisie). Rend le stock si le livre n'était pas rendu.
    public function destroy(Loan $loan)
    {
        DB::transaction(function () use ($loan) {
            if (!$loan->date_retour_reelle) {
                $this->rendreAuStock($loan);
            }
            $loan->delete();
        });

        return response()->noContent();
    }

    private function rendreAuStock(Loan $loan): void
    {
        $book = Book::withTrashed()->lockForUpdate()->find($loan->book_id);
        if (!$book) return;

        $book->increment('stock');
        // Un livre archivé reste archivé même après le retour
        if ($book->statut === 'emprunte') {
            $book->update(['statut' => 'disponible']);
        }
    }

    private function joursRetard(Loan $loan): int
    {
        return max(0, (int) $loan->date_retour_prevue->diffInDays(today(), false));
    }

    private function statut(Loan $loan): string
    {
        if ($loan->date_retour_reelle) return 'retourné';
        if (! $loan->retire_at) return 'à retirer';
        return $loan->date_retour_prevue->lt(today()) ? 'en retard' : 'en cours';
    }
}

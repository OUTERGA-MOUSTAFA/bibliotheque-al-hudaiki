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
    // Mes emprunts (lecteur)
    public function myLoans(Request $request)
    {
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

        $loan = $loans->emprunter($request->user()->id, $validated['book_id'], $validated['borrow_duration']);

        return response()->json($loan->load('book'), 201);
    }

    // Admin : liste des prêts en cours
    public function index()
    {
        $loans = Loan::with(['book', 'user.photo'])
            ->enCours()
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
                'jours_retard' => $this->joursRetard($l),
            ]);

        return response()->json(['data' => $loans]);
    }

    // Admin : enregistrer le retour d'un livre
    public function returnBook(Loan $loan)
    {
        if ($loan->date_retour_reelle) {
            abort(422, __("Ce livre a déjà été rendu."));
        }

        return DB::transaction(function () use ($loan) {
            $loan->update(['date_retour_reelle' => today()]);
            $this->rendreAuStock($loan);

            return response()->json(['message' => __('Livre retourné'), 'loan' => $loan->fresh('book')]);
        });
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
        return $loan->date_retour_prevue->lt(today()) ? 'en retard' : 'en cours';
    }
}

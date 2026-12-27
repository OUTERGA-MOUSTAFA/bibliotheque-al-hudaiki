<?php

namespace App\Services\Ai\Hooks;

use App\Models\Loan;
use App\Services\Ai\RechercheTitre;
use Illuminate\Support\Facades\Log;

// L'utilisateur parle de rendre / prolonger / suivre un livre qu'il n'a PAS emprunté (ou, pour l'admin,
// d'un livre sans prêt en cours) : le serveur le vérifie dans la base et le modèle doit le dire.
class VerifierEmprunt extends Hook
{
    private const INTENTIONS_LECTEUR = ['return_book', 'renew_loan', 'my_account'];

    public function avant(Tour $tour): void
    {
        $titre = $tour->analyse['book_title'] ?? null;
        // Livre inexistant : VerifierLivre s'en charge déjà
        if (! is_string($titre) || trim($titre) === '' || $tour->introuvable) {
            return;
        }
        $titre = trim($titre);
        $intention = $tour->intention();

        if (! $tour->admin() && in_array($intention, self::INTENTIONS_LECTEUR, true)) {
            $prets = $tour->user->loans()->whereNull('date_retour_reelle')->with('book:id,titre')->get();
            $cherche = RechercheTitre::normaliser($titre);
            $concerne = $prets->first(fn(Loan $l) => ($tour->livre && $l->book_id === $tour->livre->id)
                || RechercheTitre::score($cherche, RechercheTitre::normaliser((string) $l->book?->titre)) >= RechercheTitre::MEME_LIVRE);
            if ($concerne) {
                $tour->faits[] = "The user DOES have a current loan of \"{$concerne->book?->titre}\": loan_id {$concerne->id}, due on "
                    . $concerne->date_retour_prevue?->toDateString() . '.';

                return;
            }

            $liste = $prets->map(fn(Loan $l) => ['book' => $l->book?->titre, 'due_on' => $l->date_retour_prevue?->toDateString()])->all();
            $tour->sansEmprunt = ['titre' => $tour->livre?->titre ?? $titre, 'prets' => $liste];
            $tour->faits[] = "The user has NO current loan of \"{$tour->sansEmprunt['titre']}\" (checked in the database): they cannot return or renew it. "
                . 'Say it clearly first. Their current loans: ' . ($liste ? json_encode($liste, JSON_UNESCAPED_UNICODE) : 'none') . '.';

            return;
        }

        // Admin : « X a rendu tel livre » alors qu'aucun exemplaire de ce livre n'est prêté
        if ($tour->admin() && $intention === 'admin_loans' && $tour->livre) {
            $enCours = Loan::where('book_id', $tour->livre->id)->whereNull('date_retour_reelle')->count();
            if ($enCours === 0) {
                $tour->sansEmprunt = ['titre' => $tour->livre->titre, 'prets' => []];
                $tour->faits[] = "There is NO unreturned loan of \"{$tour->livre->titre}\" (checked in the database): nothing to return or pick up for this book. Say it clearly.";
            }
        }
    }

    public function apres(Tour $tour, string $texte): string
    {
        if (! $tour->sansEmprunt || self::ditPasEmprunte($texte)) {
            return $texte;
        }
        Log::warning('Assistant IA : emprunt inexistant non signalé par le modèle, réponse corrigée', ['titre' => $tour->sansEmprunt['titre']]);
        $tour->corrections[] = 'emprunt_inexistant';

        return self::reponse($tour->langue(), $tour->sansEmprunt['titre'], $tour->sansEmprunt['prets'], $tour->admin());
    }

    public static function ditPasEmprunte(string $texte): bool
    {
        return (bool) preg_match('/(pas d[\'’](emprunt|prêt)|aucun (emprunt|prêt)|n[\'’]avez pas (emprunté|ce livre|de prêt|d[\'’]emprunt)|pas emprunté|n[\'’]est pas emprunté|'
            . 'ليس لديك|لا يوجد لديك|لم تستعر|لا تملك|ليست لديك|لا توجد أي? ?(إعارة|استعارة)|غير مُ?عار|لا توجد إعارة|'
            . 'ma ?3and(e)?k(ch|ach)|ma ?3ndekch|machi 3nd(e)?k|ما عندكش|ماعندكش|ما عندك حتى|'
            . 'you have no|you don[\'’]t have|did not borrow|didn[\'’]t borrow|no (current )?loan)/iu', $texte);
    }

    private static function reponse(string $langue, string $titre, array $prets, bool $admin): string
    {
        $liste = implode("\n", array_map(fn($p) => "- **{$p['book']}** ({$p['due_on']})", $prets));

        if ($admin) {
            return $langue === 'ar'
                ? "لا توجد أي إعارة جارية لكتاب «{$titre}»: لا شيء لإرجاعه أو استلامه."
                : "Il n’y a aucun prêt en cours pour « {$titre} » : rien à enregistrer pour ce livre.";
        }

        return match ($langue) {
            'ar' => "ليس لديك أي استعارة جارية لكتاب «{$titre}»."
                . ($prets ? "\nاستعاراتك الحالية:\n{$liste}" : "\nليست لديك أي استعارة حالياً."),
            'en' => "You don't have a current loan of “{$titre}”."
                . ($prets ? "\nYour current loans:\n{$liste}" : "\nYou have no loan at the moment."),
            default => "Vous n’avez pas d’emprunt en cours pour « {$titre} »."
                . ($prets ? "\nVos emprunts en cours :\n{$liste}" : "\nVous n’avez aucun emprunt pour le moment."),
        };
    }
}

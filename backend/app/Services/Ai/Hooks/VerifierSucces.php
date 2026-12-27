<?php

namespace App\Services\Ai\Hooks;

use Illuminate\Support\Facades\Log;

// Le modèle annonce qu'une action est faite (ajout, approbation, envoi, prolongation…) alors que rien n'a été
// exécuté pendant ce tour : un avertissement est ajouté, l'utilisateur sait que rien n'a changé.
class VerifierSucces extends Hook
{
    // Intentions où l'agent prépare / fait des actions
    private const AVEC_ACTIONS = ['request_book', 'confirm_request', 'renew_loan', 'return_book',
        'admin_catalog', 'admin_requests', 'admin_loans', 'admin_readers'];

    public function apres(Tour $tour, string $texte): string
    {
        if ($tour->outils->aExecute() || ! in_array($tour->intention(), self::AVEC_ACTIONS, true) || ! self::annonceUnSucces($texte)) {
            return $texte;
        }
        Log::warning('Assistant IA : succès annoncé sans action exécutée', ['intent' => $tour->intention()]);
        $tour->corrections[] = 'succes_sans_action';

        return $texte . "\n\n" . ($tour->langue() === 'ar'
            ? '⚠️ تنبيه: لم يُنفَّذ أي إجراء في هذه الرسالة. لا شيء تغيّر قبل أن تؤكد ويظهر «✅ تم».'
            : '⚠️ Attention : aucune action n’a été exécutée dans ce message. Rien n’est fait tant que vous n’avez pas confirmé et que « ✅ Fait » ne s’affiche pas.');
    }

    // Le texte annonce qu'une action est faite (ajout, création, approbation, envoi…)
    public static function annonceUnSucces(string $texte): bool
    {
        return (bool) preg_match('/(c\'est fait|c’est fait|a été (ajouté|créé|approuvé|refusé|archivé|envoyé|modifié|prolongé|enregistré|rendu|réactivé)e?s?|ajouté au catalogue|demande envoyée|c\'est envoyé|c’est envoyé|'
            . 'تمت? (إضافت|الإضافة|إنشاء|الموافقة|قبول|رفض|أرشفة|إرسال|الإرسال|تسجيل|تمديد|التمديد|تعديل|التعديل|إرجاع|تفعيل)|أضفت|مددت|عدلت|تمت العملية|'
            . 'tzad|tzadt|zedto|zedtha|tsifet|t-accepta|tqbel|tmedd|tbeddel)/iu', $texte);
    }
}

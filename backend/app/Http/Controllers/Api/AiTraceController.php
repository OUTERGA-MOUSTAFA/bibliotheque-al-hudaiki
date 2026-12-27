<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiTrace;
use Illuminate\Http\Request;

// Journal IA (admin) : ce que l'assistant a fait, message par message, sans le texte des messages
class AiTraceController extends Controller
{
    public function index(Request $request)
    {
        $request->validate([
            'agent' => 'nullable|in:admin_agent,user_agent',
            'filtre' => 'nullable|in:corrige,secours,erreur,action',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $traces = AiTrace::with('user:id,prenom,nom')
            ->when($request->agent, fn($q, $a) => $q->where('agent', $a))
            ->when($request->filtre === 'corrige', fn($q) => $q->whereNotNull('corrections'))
            ->when($request->filtre === 'secours', fn($q) => $q->where(fn($w) => $w->where('secours', true)->orWhereNotNull('echecs')))
            ->when($request->filtre === 'erreur', fn($q) => $q->whereNotNull('erreur'))
            ->when($request->filtre === 'action', fn($q) => $q->where('action_executee', true))
            ->latest('id')
            ->paginate((int) ($request->per_page ?: 25));

        // Prénom + initiale du nom : assez pour reconnaître le lecteur (loi 09-08)
        $traces->getCollection()->transform(fn(AiTrace $t) => [
            'id' => $t->id,
            'created_at' => $t->created_at?->toIso8601String(),
            'user' => $t->user ? trim($t->user->prenom . ' ' . mb_substr((string) $t->user->nom, 0, 1) . '.') : null,
            'agent' => $t->agent,
            'intent' => $t->intent,
            'langue' => $t->langue,
            'outils' => $t->outils ?? [],
            'corrections' => $t->corrections ?? [],
            'echecs' => $t->echecs ?? [],
            'secours' => $t->secours,
            'action_executee' => $t->action_executee,
            'erreur' => $t->erreur,
            'temps' => $t->temps ?? [],
            'ms' => $t->ms,
        ]);

        return response()->json($traces);
    }

    // Chiffres des N derniers jours : volume, vitesse, mensonges attrapés, pannes, outils les plus utilisés
    public function stats(Request $request)
    {
        $jours = min(max((int) ($request->jours ?: 7), 1), 90);
        $traces = AiTrace::where('created_at', '>=', now()->subDays($jours))->latest('id')->limit(5000)
            ->get(['agent', 'intent', 'outils', 'corrections', 'echecs', 'secours', 'action_executee', 'erreur', 'ms']);
        $total = $traces->count();
        $ms = $traces->pluck('ms')->sort()->values();
        $taux = fn(int $n) => $total ? round(100 * $n / $total, 1) : 0.0;

        return response()->json([
            'jours' => $jours,
            'messages' => $total,
            'par_agent' => $traces->countBy('agent'),
            'ms_moyen' => $total ? (int) round($ms->avg()) : 0,
            'ms_p95' => $total ? (int) $ms[(int) floor(0.95 * ($total - 1))] : 0,
            'corriges' => $traces->whereNotNull('corrections')->count(),
            'taux_corriges' => $taux($traces->whereNotNull('corrections')->count()),
            'taux_secours' => $taux($traces->filter(fn($t) => $t->secours || $t->echecs)->count()),
            'erreurs' => $traces->whereNotNull('erreur')->count(),
            'actions' => $traces->where('action_executee', true)->count(),
            'corrections' => $traces->flatMap(fn($t) => $t->corrections ?? [])->countBy()->sortDesc(),
            'intentions' => $traces->countBy('intent')->sortDesc()->take(8),
            'outils' => $traces->flatMap(fn($t) => collect($t->outils ?? [])->pluck('tool'))->countBy()->sortDesc()->take(10),
        ]);
    }
}

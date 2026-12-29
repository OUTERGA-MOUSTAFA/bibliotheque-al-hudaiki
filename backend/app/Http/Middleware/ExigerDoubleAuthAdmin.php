<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// Routes /api/admin : un administrateur sans double authentification ne peut rien y faire.
// Un mot de passe volé (ou deviné) ne suffit donc plus pour gérer la bibliothèque.
// Le frontend reconnaît le code « two_factor_required » et envoie l'admin activer la 2FA dans son compte.
class ExigerDoubleAuthAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->peutAdministrer()) {
            return response()->json([
                'message' => __('Activez la double authentification dans votre compte pour accéder à l\'administration.'),
                'code' => 'two_factor_required',
            ], 403);
        }

        return $next($request);
    }
}

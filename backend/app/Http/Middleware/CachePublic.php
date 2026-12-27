<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// Lectures publiques (catalogue, catégories, bannière, partenaires) : le navigateur — et un CDN si on en
// ajoute un — peut garder la réponse 60 s et la resservir 5 min pendant qu'il la rafraîchit. Moins de
// requêtes sur la base quand beaucoup de visiteurs arrivent en même temps.
// Jamais pour un utilisateur connecté (réponse personnalisée : favori, avis…) ni pour une erreur.
class CachePublic
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->isMethod('GET') && ! $request->bearerToken() && $response->getStatusCode() === 200) {
            $response->headers->set('Cache-Control', 'public, max-age=60, stale-while-revalidate=300');
            // La réponse change avec la langue et avec la connexion
            $response->headers->set('Vary', 'Accept-Language, Authorization');
        }

        return $response;
    }
}

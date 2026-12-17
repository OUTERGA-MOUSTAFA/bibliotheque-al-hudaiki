<?php

// Assistant IA de la bibliothèque (Google Gemini).
// Sans GEMINI_API_KEY, l'assistant est désactivé proprement (l'API répond 503, le site fonctionne).
return [
    'enabled' => (bool) env('AI_ENABLED', true) && filled(env('GEMINI_API_KEY')),

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        // Versions stables précises (recommandé par Google en production) ; si l'une n'est pas
        // ouverte à votre clé, l'assistant bascule tout seul sur fallback_model
        // Free tier de Google : gemini-3.5-flash-lite = 15 requêtes/min et 500/jour (3.6 Flash : 5/min et 20/jour,
        // trop peu pour un site). Avec la facturation activée, gemini-3.6-flash ou 3.7-flash sont possibles.
        'chat_model' => env('AI_CHAT_MODEL', 'gemini-3.5-flash-lite'),// model principale qui donne reponce
        // Modèle léger : analyse de la question (étape 1), résumé de la mémoire
        'router_model' => env('AI_ROUTER_MODEL', 'gemini-3.5-flash-lite'),//gemini-3.5-flash-lite dyale comprandre le question
        // Transcription des messages vocaux
        'transcribe_model' => env('AI_TRANSCRIBE_MODEL', env('AI_ROUTER_MODEL', 'gemini-3.5-flash-lite')),
        'fallback_model' => env('AI_FALLBACK_MODEL', 'gemini-3.5-flash-lite'),
        'embedding_model' => env('AI_EMBEDDING_MODEL', 'gemini-embedding-001'),
        'timeout' => (int) env('AI_TIMEOUT', 30),
    ],

    // Niveau de réflexion des modèles Gemini 3 : « low » = réponses rapides (recommandé ici),
    // « high » = plus de raisonnement mais plusieurs secondes de plus. Vide = réglage de Google.
    'thinking_level' => env('AI_THINKING_LEVEL', 'low'),

    // Délais par étape (secondes). Si le modèle principal dépasse chat_timeout, le modèle léger
    // répond à sa place (fallback_timeout). Total < 60 s : le délai du navigateur.
    'router_timeout' => (int) env('AI_ROUTER_TIMEOUT', 12),
    'chat_timeout' => (int) env('AI_CHAT_TIMEOUT', 25),
    'fallback_timeout' => (int) env('AI_FALLBACK_TIMEOUT', 20),

    // Taille des vecteurs stockés dans book_embeddings (pgvector). Changer cette valeur
    // demande une nouvelle migration et une réindexation (php artisan ai:index-books --force).
    'embedding_dimensions' => 768,

    // Garde-fous
    'max_message_length' => 1000,  // caractères par message
    'max_history' => 12,           // derniers messages envoyés tels quels au modèle
    'summarize_after' => 16,       // au-delà, les plus anciens sont résumés (mémoire longue)
    'max_audio_kb' => 4096,        // message vocal : 4 Mo max (~2 min en opus)
    'max_audio_seconds' => 90,
    'max_tool_rounds' => 5,        // appels d'outils enchaînés par réponse
    'retrieval_limit' => 6,        // livres injectés dans le contexte (RAG)
    'min_similarity' => 0.55,      // similarité cosinus minimale pour qu'un livre soit jugé pertinent
];

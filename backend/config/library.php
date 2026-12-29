<?php

// Règles de la bibliothèque pour le retrait des livres demandés (assistant IA et page des demandes).
return [
    // Fuseau de la bibliothèque : « aujourd'hui », « demain »… sont calculés à Tafraout, pas en UTC
    'timezone' => env('LIBRARY_TIMEZONE', 'Africa/Casablanca'),

    // Le lecteur choisit son jour de retrait entre aujourd'hui et aujourd'hui + N jours
    'pickup_max_days' => (int) env('LIBRARY_PICKUP_MAX_DAYS', 7),

    // Livre non retiré N jours après la date prévue : la demande ou le prêt est annulé, l'exemplaire revient au stock
    'pickup_grace_days' => (int) env('LIBRARY_PICKUP_GRACE_DAYS', 2),

    // Prolongation d'un prêt par le lecteur : N jours de plus, au plus X fois par prêt
    'renew_days' => (int) env('LIBRARY_RENEW_DAYS', 7),
    'max_renewals' => (int) env('LIBRARY_MAX_RENEWALS', 1),

    // Webhook « book.created » envoyé quand un livre est ajouté (page admin ou assistant). Vide = désactivé.
    'book_webhook' => [
        'url' => env('BOOK_WEBHOOK_URL', ''),
        'secret' => env('BOOK_WEBHOOK_SECRET', ''),
    ],

    // Jours de fermeture (anglais, séparés par des virgules), ex. « sunday » ou « friday,sunday »
    'closed_days' => array_values(array_filter(array_map(
        fn ($j) => strtolower(trim($j)),
        explode(',', (string) env('LIBRARY_CLOSED_DAYS', '')),
    ))),
];

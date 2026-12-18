<?php

// Fonctionnalités activables sans toucher au code.
return [
    // CIN et numéro Massar : désactivés tant que la commune n'a pas donné son autorisation.
    // Désactivés = ni demandés à l'inscription, ni modifiables, ni exigés pour les majeurs.
    // Les valeurs déjà enregistrées restent en base, cachées (jamais renvoyées par l'API publique),
    // et figurent seulement dans l'export des données du lecteur lui-même (Loi 09-08, droit d'accès).
    'identite' => (bool) env('FEATURE_IDENTITY_FIELDS', false),
];

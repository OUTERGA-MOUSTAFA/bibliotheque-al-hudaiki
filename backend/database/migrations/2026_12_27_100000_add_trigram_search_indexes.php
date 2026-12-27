<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Recherche du catalogue (« contient », ILIKE '%…%') : sans index adapté, PostgreSQL lit TOUS les livres à
// chaque recherche. Les index trigrammes (pg_trgm, disponible sur Neon) gardent la recherche rapide quand le
// catalogue grandit. Sans l'extension, la migration ne fait rien (la recherche marche, juste moins vite).
return new class extends Migration
{
    private const INDEX = [
        'books_titre_trgm' => ['books', 'titre'],
        'books_resume_trgm' => ['books', 'resume'],
        'books_description_trgm' => ['books', 'description'],
        'users_nom_trgm' => ['users', 'nom'],
        'users_prenom_trgm' => ['users', 'prenom'],
        'users_email_trgm' => ['users', 'email'],
    ];

    // CREATE EXTENSION ne peut pas être annulé proprement dans une transaction en échec : chaque ordre à part
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        try {
            DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        } catch (\Throwable $e) {
            Log::warning('pg_trgm indisponible : index de recherche non créés', ['error' => $e->getMessage()]);

            return;
        }
        foreach (self::INDEX as $nom => [$table, $colonne]) {
            DB::statement("CREATE INDEX IF NOT EXISTS {$nom} ON {$table} USING gin ({$colonne} gin_trgm_ops)");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        foreach (array_keys(self::INDEX) as $nom) {
            DB::statement("DROP INDEX IF EXISTS {$nom}");
        }
    }
};

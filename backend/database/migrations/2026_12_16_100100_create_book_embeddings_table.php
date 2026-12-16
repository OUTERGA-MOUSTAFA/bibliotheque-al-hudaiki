<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

// Vecteurs des livres pour l'assistant IA (RAG), stockés avec l'extension pgvector (Neon la fournit).
// Si la base n'a pas pgvector, la table n'est pas créée : l'assistant cherche alors par mots-clés.
return new class extends Migration
{
    // CREATE EXTENSION peut échouer : hors transaction, l'échec n'annule pas les autres migrations
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        try {
            DB::statement('CREATE EXTENSION IF NOT EXISTS vector');
        } catch (\Throwable $e) {
            Log::warning('pgvector indisponible : recherche IA par mots-clés seulement', ['error' => $e->getMessage()]);
            return;
        }

        $dimensions = (int) config('ai.embedding_dimensions', 768);

        DB::statement("
            CREATE TABLE IF NOT EXISTS book_embeddings (
                book_id BIGINT PRIMARY KEY REFERENCES books(id) ON DELETE CASCADE,
                embedding vector({$dimensions}) NOT NULL,
                content_hash CHAR(64) NOT NULL,
                model VARCHAR(100) NOT NULL,
                created_at TIMESTAMP(0) NULL,
                updated_at TIMESTAMP(0) NULL
            )
        ");

        // Index HNSW : recherche des plus proches voisins rapide même avec des milliers de livres
        DB::statement('CREATE INDEX IF NOT EXISTS book_embeddings_hnsw ON book_embeddings USING hnsw (embedding vector_cosine_ops)');
    }

    public function down(): void
    {
        Schema::dropIfExists('book_embeddings');
    }
};

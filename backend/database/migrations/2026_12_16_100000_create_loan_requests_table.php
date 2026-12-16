<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Demandes d'emprunt faites par l'assistant IA : elles attendent la décision de l'admin.
// Le stock ne bouge qu'au moment où l'admin approuve (le prêt est alors créé).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loan_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('book_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('borrow_days');
            // en_attente → approuvee | refusee | annulee (par le lecteur)
            $table->string('statut', 20)->default('en_attente');
            $table->string('source', 20)->default('assistant');
            $table->string('motif_refus', 255)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('loan_id')->nullable()->constrained('loans')->nullOnDelete();
            $table->timestamps();

            $table->index(['statut', 'created_at']);
            $table->index('user_id');
            $table->index('book_id');
        });

        // Une seule demande en attente par lecteur et par livre, garanti par la base elle-même
        // (deux clics simultanés ne peuvent pas créer deux demandes)
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("CREATE UNIQUE INDEX loan_requests_une_en_attente ON loan_requests (user_id, book_id) WHERE statut = 'en_attente'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('loan_requests');
    }
};

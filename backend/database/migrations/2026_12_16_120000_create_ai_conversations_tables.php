<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Mémoire de l'assistant IA, par utilisateur : la conversation est gardée côté serveur
// (le client ne peut plus envoyer un faux historique) et suit l'utilisateur d'un appareil à l'autre.
// Supprimée avec le compte (cascade) et purgée après 90 jours d'inactivité (ai:prune).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            // Résumé des anciens échanges (mémoire longue), mis à jour par le modèle léger
            $table->text('resume')->nullable();
            $table->unsignedBigInteger('resume_jusqua')->default(0); // dernier message inclus dans le résumé
            // Livres déjà évoqués : « le deuxième », « celui-là »… restent compréhensibles
            $table->json('livres_evoques')->nullable();
            // Demande proposée par l'assistant, en attente du « oui » du lecteur
            $table->json('proposition')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_conversation_id')->constrained()->cascadeOnDelete();
            $table->string('role', 10); // user | assistant
            $table->text('content');
            $table->boolean('vocal')->default(false); // message dicté (l'audio n'est jamais gardé)
            $table->json('books')->nullable();
            $table->json('actions')->nullable();
            $table->json('done')->nullable(); // boutons déjà utilisés
            $table->string('intent', 30)->nullable();
            $table->timestamps();

            $table->index(['ai_conversation_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_messages');
        Schema::dropIfExists('ai_conversations');
    }
};

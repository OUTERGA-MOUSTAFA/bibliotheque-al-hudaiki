<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Journal de l'assistant IA (traçage) : une ligne par message, SANS le texte du message.
// Agent, intention, outils appelés, mensonges corrigés par les hooks, pannes des fournisseurs, temps par étape.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_traces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('agent', 20);
            $table->string('intent', 30)->nullable();
            $table->string('langue', 5)->nullable();
            $table->json('outils')->nullable();
            $table->json('corrections')->nullable();
            $table->json('echecs')->nullable();
            $table->boolean('secours')->default(false);
            $table->boolean('action_executee')->default(false);
            $table->string('erreur', 255)->nullable();
            $table->json('temps')->nullable();
            $table->unsignedInteger('ms');
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_traces');
    }
};

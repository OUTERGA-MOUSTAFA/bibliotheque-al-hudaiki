<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Retrait des livres à la bibliothèque :
//  - loan_requests.date_retrait : jour où le lecteur dit qu'il viendra chercher le livre
//  - loans.retire_at : moment où l'admin a constaté le retrait. NULL = « à retirer » ;
//    au-delà de la date + le délai de grâce, le prêt est annulé et l'exemplaire revient au stock.
// Les prêts existants sont considérés comme déjà retirés (sinon ils seraient annulés à tort).
// ai_actions : journal des actions faites par l'assistant après le « oui » de l'utilisateur.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loan_requests', function (Blueprint $table) {
            $table->date('date_retrait')->nullable()->after('borrow_days');
        });

        Schema::table('loans', function (Blueprint $table) {
            $table->timestamp('retire_at')->nullable()->after('date_retour_reelle');
        });
        DB::table('loans')->update(['retire_at' => DB::raw('created_at')]);

        Schema::create('ai_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 40);
            $table->json('data');
            $table->json('result')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['action', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_actions');
        Schema::table('loans', fn (Blueprint $table) => $table->dropColumn('retire_at'));
        Schema::table('loan_requests', fn (Blueprint $table) => $table->dropColumn('date_retrait'));
    }
};

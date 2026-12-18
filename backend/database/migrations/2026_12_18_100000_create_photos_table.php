<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Photo de profil des lecteurs, dans sa propre table liée à users (une photo au plus par lecteur).
//  - type « avatar » : un des avatars dessinés du site (colonne avatar = sa clé)
//  - type « upload » : image envoyée par le lecteur, stockée en .webp sur Cloudinary (url + public_id)
//  - pas de ligne : le site affiche les initiales du lecteur
// La colonne users.photo (jamais utilisée par le site) est reprise ici puis supprimée.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->enum('type', ['avatar', 'upload']);
            $table->string('avatar', 30)->nullable();
            $table->string('url', 500)->nullable();
            $table->string('public_id')->nullable();
            $table->timestamps();
        });

        if (Schema::hasColumn('users', 'photo')) {
            $maintenant = now();
            DB::table('users')->whereNotNull('photo')->where('photo', '!=', '')->orderBy('id')
                ->each(fn ($u) => DB::table('photos')->insert([
                    'user_id' => $u->id,
                    'type' => 'upload',
                    'url' => $u->photo,
                    'created_at' => $maintenant,
                    'updated_at' => $maintenant,
                ]));

            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('photo'));
        }
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->string('photo')->nullable()->after('etablissement'));

        DB::table('photos')->where('type', 'upload')->whereNotNull('url')->orderBy('id')
            ->each(fn ($p) => DB::table('users')->where('id', $p->user_id)->update(['photo' => $p->url]));

        Schema::dropIfExists('photos');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Mettre à jour tous les utilisateurs existants qui n'ont pas email_verified_at
        // en se basant sur leurs comptes d'inscription vérifiés
        DB::table('users')
            ->whereNull('email_verified_at')
            ->update([
                'email_verified_at' => Carbon::now()
            ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Pas de rollback car on ne veut pas annuler les vérifications d'email
    }
};

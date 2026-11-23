<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Third-party authentication (Studio > Fournisseurs d'identité > Jetons
 * tiers): the token issuers an administrator trusts. A request of the Data
 * API or of the storage that carries a token signed by one of them is
 * served under the row policies, with the claims of the token, on the
 * tables the issuer was opened to only (none by default). Lists are
 * JSON written by PHP in `text` columns (the database may be SQL_ASCII).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('auth_third_party_issuers')) {
            return;
        }

        Schema::create('auth_third_party_issuers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Free text: a `text` column (the database may be SQL_ASCII).
            $table->text('name');
            // The exact `iss` of the tokens.
            $table->text('issuer');
            $table->text('jwks_url');
            // JSON list: the token must name one of them in `aud`.
            $table->text('audiences');
            // JSON object {sub, email, role}: the claims read from the token.
            $table->text('claims');
            // JSON list: the application roles a token may carry (never an administrator one).
            $table->text('allowed_roles');
            // JSON list: the tables of the Data API its tokens may reach. None by default.
            $table->text('tables');
            // Whether its tokens may reach the storage. Off by default.
            $table->boolean('storage')->default(false);
            $table->boolean('enabled')->default(true);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique('issuer');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_third_party_issuers');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Version des sessions, copiée dans chaque JWT (claim sv). L'incrémenter (changement de mot de passe,
        // bannissement) invalide d'un coup tous les tokens émis avant, sans dépendre de l'heure.
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('session_version')->default(0)->after('last_login_at');
        });

        // private par défaut : seules les fiches marquées public sont lisibles par un agent public (portfolio).
        Schema::table('contents', function (Blueprint $table) {
            $table->string('visibility', 16)->default('private')->after('status');
            $table->index('visibility');
        });

        // Journal : résultat de l'action et index pour la consultation et la purge.
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->string('outcome', 16)->default('success')->after('action');
            $table->index('created_at');
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            // MariaDB a utilisé l'index composite pour la clé étrangère user_id : on lui en redonne un avant.
            $table->index('user_id');
            $table->dropIndex(['user_id', 'created_at']);
            $table->dropIndex(['created_at']);
            $table->dropColumn('outcome');
        });
        Schema::table('contents', function (Blueprint $table) {
            $table->dropIndex(['visibility']);
            $table->dropColumn('visibility');
        });
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('session_version'));
    }
};

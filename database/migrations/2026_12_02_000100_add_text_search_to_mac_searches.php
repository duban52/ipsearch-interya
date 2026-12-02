<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Búsqueda por texto (nombre, documento, número de abonado).
 * Aditiva: no borra ni transforma datos existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mac_searches', function (Blueprint $table) {
            $table->string('search_type', 10)->default('mac')->after('user_id');
            $table->string('mac_normalized', 17)->nullable()->change();
            $table->string('mac_input', 100)->change();
        });

        Schema::table('mac_search_results', function (Blueprint $table) {
            // Una sesión PPPoE puede no informar la MAC del cliente.
            $table->string('mac_address', 17)->nullable()->change();
            $table->string('matched_field', 40)->nullable()->after('comment');
            $table->string('matched_value', 255)->nullable()->after('matched_field');
        });
    }

    public function down(): void
    {
        Schema::table('mac_search_results', function (Blueprint $table) {
            $table->dropColumn(['matched_field', 'matched_value']);
        });

        Schema::table('mac_searches', function (Blueprint $table) {
            $table->dropColumn('search_type');
        });
    }
};

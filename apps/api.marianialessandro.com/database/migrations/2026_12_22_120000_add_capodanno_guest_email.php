<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('capodanno_guests', function (Blueprint $table) {
            $table->string('email', 254)->nullable();
            $table->string('phone', 21)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('capodanno_guests')->whereNotNull('email')->exists()) {
            throw new RuntimeException('Guest email migration cannot be rolled back after emails have been saved.');
        }

        Schema::table('capodanno_guests', function (Blueprint $table) {
            $table->string('phone', 21)->nullable(false)->change();
            $table->dropColumn('email');
        });
    }
};

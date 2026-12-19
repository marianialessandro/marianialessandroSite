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
            $table->char('identity_key', 64)->nullable()->change();
            $table->softDeletes();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('capodanno_guests')->whereNotNull('deleted_at')->exists()) {
            throw new RuntimeException('Guest deletion cannot be rolled back after guests have been archived.');
        }

        Schema::table('capodanno_guests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('deleted_by');
            $table->dropSoftDeletes();
            $table->char('identity_key', 64)->nullable(false)->change();
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('capodanno_guests', function (Blueprint $table) {
            $table->string('surname', 160)->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->restrictOnDelete();
        });

        Schema::create('capodanno_ticket_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('guest_id')->constrained('capodanno_guests')->restrictOnDelete();
            $table->dateTime('issued_at');
            $table->foreignId('issued_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('checked_in_at')->nullable();
            $table->foreignId('checked_in_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('deleted_at');
            $table->foreignId('deleted_by')->constrained('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('capodanno_ticket_history');
        Schema::table('capodanno_guests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('revoked_by');
            $table->dropColumn(['surname', 'revoked_at']);
        });
    }
};

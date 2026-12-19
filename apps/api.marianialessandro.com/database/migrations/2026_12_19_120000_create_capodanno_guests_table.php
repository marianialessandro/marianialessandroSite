<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('can_access_capodanno')->default(false);
        });

        Schema::create('capodanno_guests', function (Blueprint $table) {
            $table->id();
            $table->string('name', 160);
            $table->string('phone', 21);
            $table->char('identity_key', 64)->unique();
            $table->foreignId('added_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('added_at');
            $table->char('ticket_code', 40)->nullable()->unique();
            $table->foreignId('issued_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('issued_at')->nullable();
            $table->foreignId('checked_in_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('checked_in_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('capodanno_guests');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('can_access_capodanno');
        });
    }
};

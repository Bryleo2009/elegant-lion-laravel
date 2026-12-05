<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->boolean('booking_restricted')->default(false)->index();
        });
        Schema::create('client_booking_restrictions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->foreignId('appointment_id')->constrained()->restrictOnDelete();
            $table->foreignId('restricted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 500);
            $table->dateTime('restricted_at');
            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('released_at')->nullable();
            $table->string('release_reason', 500)->nullable();
            $table->index(['client_id', 'released_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_booking_restrictions');
        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn('booking_restricted');
        });
    }
};

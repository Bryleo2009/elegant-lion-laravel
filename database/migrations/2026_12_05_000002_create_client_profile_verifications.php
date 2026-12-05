<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('client_profile_verifications', function (Blueprint $table) {
            $table->string('bucket', 66)->primary();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('reset_at')->index();
            $table->text('challenge')->nullable();
        });
        Schema::create('client_profile_sessions', function (Blueprint $table) {
            $table->char('token_hash', 64)->primary();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->dateTime('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_profile_sessions');
        Schema::dropIfExists('client_profile_verifications');
    }
};

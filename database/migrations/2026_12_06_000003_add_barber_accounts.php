<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('barber_id')->nullable()->unique()->constrained('barbers')->nullOnDelete();
            $table->boolean('barber_access_enabled')->default(false);
            $table->unsignedInteger('barber_access_version')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['barber_id']);
            $table->dropUnique(['barber_id']);
            $table->dropColumn(['barber_id','barber_access_enabled','barber_access_version']);
        });
    }
};

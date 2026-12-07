<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('barbers', function (Blueprint $table) {
            $table->string('photo_path')->nullable();
        });
        Schema::table('appointments', function (Blueprint $table) {
            $table->unsignedBigInteger('barber_original_id')->nullable()->index();
            $table->string('barber_name', 100)->nullable();
        });
        DB::table('appointments')->select('id', 'barber_id')->orderBy('id')->chunkById(500, function ($rows) {
            $names = DB::table('barbers')->whereIn('id', $rows->pluck('barber_id')->unique())->pluck('name', 'id');
            foreach ($rows as $row) {
                DB::table('appointments')->where('id', $row->id)->update([
                    'barber_original_id' => $row->barber_id,
                    'barber_name' => $names[$row->barber_id] ?? 'Profesional',
                ]);
            }
        });
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropForeign(['barber_id']);
        });
        Schema::table('appointments', function (Blueprint $table) {
            $table->unsignedBigInteger('barber_id')->nullable()->change();
        });
        Schema::table('appointments', function (Blueprint $table) {
            $table->foreign('barber_id')->references('id')->on('barbers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('appointments')->whereNull('barber_id')->exists()) {
            throw new \RuntimeException('No se puede revertir: existen reservas históricas de barberos eliminados.');
        }
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropForeign(['barber_id']);
        });
        Schema::table('appointments', function (Blueprint $table) {
            $table->unsignedBigInteger('barber_id')->nullable(false)->change();
        });
        Schema::table('appointments', function (Blueprint $table) {
            $table->foreign('barber_id')->references('id')->on('barbers')->restrictOnDelete();
            $table->dropIndex(['barber_original_id']);
            $table->dropColumn(['barber_original_id', 'barber_name']);
        });
        Schema::table('barbers', function (Blueprint $table) {
            $table->dropColumn('photo_path');
        });
    }
};

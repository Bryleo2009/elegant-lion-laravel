<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->string('title', 120);
            $table->text('message');
            $table->string('type', 20)->default('info');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index(['active','starts_on','ends_on']);
        });
        Schema::create('temporary_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('price_cents');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index(['service_id','active','starts_on','ends_on']);
        });
        Schema::table('appointments', function (Blueprint $table) {
            // Las citas antiguas no tienen un importe histórico verificable.
            $table->unsignedInteger('price_cents')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('appointments', fn (Blueprint $table) => $table->dropColumn('price_cents'));
        Schema::dropIfExists('temporary_prices');
        Schema::dropIfExists('announcements');
    }
};

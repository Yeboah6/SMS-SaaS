<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('category', 50);
            $table->string('setting_key', 100);
            $table->text('setting_value')->nullable();
            $table->string('value_type', 20)->default('string');
            $table->timestamps();

            $table->unique(['school_id', 'category', 'setting_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('school_settings');
    }
};

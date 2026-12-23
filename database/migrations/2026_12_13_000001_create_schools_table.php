<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schools', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('name');
            $table->string('slug', 63)->unique();
            $table->string('code', 20)->nullable()->unique();
            $table->string('type', 20)->default('private');
            $table->string('status', 20)->default('onboarding');
            $table->string('email')->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('address_line')->nullable();
            $table->string('city', 100)->nullable();
            $table->string('region', 100)->nullable();
            $table->string('digital_address', 16)->nullable();
            $table->char('country', 2)->default('GH');
            $table->string('timezone', 64)->default('Africa/Accra');
            $table->char('currency', 3)->default('GHS');
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('status');
            $table->index(['country', 'region']);
            $table->index('name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('schools');
    }
};

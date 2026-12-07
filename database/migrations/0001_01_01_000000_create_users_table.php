<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Login hanya lewat GitHub, jadi tidak ada password. Token OAuth sengaja tidak disimpan.
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('github_id')->unique();
            $table->string('github_login', 39)->index();
            $table->string('name', 120)->nullable();
            $table->string('email', 190)->nullable();
            $table->string('avatar_url')->nullable();
            $table->string('cv_url')->nullable();
            $table->string('role', 20)->default('contributor');
            $table->json('areas')->nullable();
            $table->string('level', 20)->default('beginner');
            $table->boolean('profile_public')->default(true);
            $table->timestamp('consented_at')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('users');
    }
};

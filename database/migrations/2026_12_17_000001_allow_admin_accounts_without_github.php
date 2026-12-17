<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Akun admin masuk dengan email + password (bawaan Laravel), jadi tidak punya akun GitHub.
 * Kolom github_id dan github_login karena itu boleh kosong. Akun user biasa tetap selalu
 * mengisinya saat login GitHub; indeks unik github_id tidak berubah (NULL boleh berulang).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('github_id')->nullable()->change();
            $table->string('github_login', 39)->nullable()->change();
        });
    }

    /** Gagal bila sudah ada admin tanpa GitHub; hapus atau lengkapi akun itu dulu. */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('github_id')->nullable(false)->change();
            $table->string('github_login', 39)->nullable(false)->change();
        });
    }
};

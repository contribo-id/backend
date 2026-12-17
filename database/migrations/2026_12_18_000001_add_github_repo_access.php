<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Token OAuth user (scope public_repo), disimpan terenkripsi lewat cast `encrypted` di model User.
        Schema::table('users', function (Blueprint $table) {
            $table->text('github_token')->nullable()->after('github_login');
        });

        // Installation GitHub App milik pemilik repo; null berarti memakai installation org default.
        Schema::table('projects', function (Blueprint $table) {
            $table->unsignedBigInteger('github_installation_id')->nullable()->after('github_repo_id');
        });
    }

    public function down(): void
    {
        Schema::table('projects', fn (Blueprint $table) => $table->dropColumn('github_installation_id'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('github_token'));
    }
};

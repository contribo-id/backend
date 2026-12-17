<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->whereIn('role', ['contributor', 'maintainer'])->update(['role' => 'user']);

        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 20)->default('user')->change();
        });
    }

    public function down(): void
    {
        DB::table('users')
            ->where('role', 'user')
            ->whereIn('id', DB::table('project_maintainers')->select('user_id'))
            ->update(['role' => 'maintainer']);
        DB::table('users')->where('role', 'user')->update(['role' => 'contributor']);

        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 20)->default('contributor')->change();
        });
    }
};

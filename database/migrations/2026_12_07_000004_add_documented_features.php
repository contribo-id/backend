<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Kolom dan tabel tambahan: bidang issue, pengingat klaim, analisis PR, kuota email, snapshot metrik. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issues', fn (Blueprint $table) => $table->string('area', 20)->nullable());
        Schema::table('issue_claims', fn (Blueprint $table) => $table->timestamp('reminded_at')->nullable());
        Schema::table('pull_requests', function (Blueprint $table) {
            $table->string('files_signature', 40)->nullable();
            $table->timestamp('files_analyzed_at')->nullable();
        });

        // Dasar hitungan batas kirim email per jam dan per hari.
        Schema::create('email_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 30);
            $table->timestamp('sent_at')->index();
        });

        Schema::create('metric_snapshots', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->string('metric', 50);
            $table->decimal('value', 12, 2)->nullable();
            $table->unique(['date', 'metric']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('metric_snapshots');
        Schema::dropIfExists('email_logs');
        Schema::table('pull_requests', fn (Blueprint $table) => $table->dropColumn(['files_signature', 'files_analyzed_at']));
        Schema::table('issue_claims', fn (Blueprint $table) => $table->dropColumn('reminded_at'));
        Schema::table('issues', fn (Blueprint $table) => $table->dropColumn('area'));
    }
};

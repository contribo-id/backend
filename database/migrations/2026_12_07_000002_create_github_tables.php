<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Proyeksi data GitHub (issue, PR, aktivitas), klaim issue, dan antrean webhook. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('github_issue_id')->unique();
            $table->unsignedInteger('number');
            $table->string('title', 300);
            $table->string('state', 10);
            $table->string('difficulty', 20)->nullable();
            $table->boolean('is_good_first')->default(false);
            $table->json('labels')->nullable();
            $table->timestamp('github_updated_at');
            $table->unique(['project_id', 'number']);
            $table->index(['state', 'is_good_first', 'github_updated_at']);
        });

        Schema::create('issue_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('active');
            // Hanya satu klaim aktif per issue; nilai NULL tidak ikut constraint unique.
            $table->unsignedBigInteger('active_issue_id')->nullable()
                ->virtualAs("case when status = 'active' then issue_id end");
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->unique('active_issue_id');
            $table->index(['user_id', 'status']);
        });

        Schema::create('pull_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('github_pr_id')->unique();
            $table->unsignedInteger('number');
            $table->unsignedBigInteger('author_github_id')->index();
            $table->string('author_login', 39);
            $table->foreignId('author_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 300);
            $table->string('state', 10);
            $table->string('head_sha', 40);
            $table->unsignedInteger('additions')->nullable();
            $table->unsignedInteger('deletions')->nullable();
            $table->unsignedInteger('linked_issue_number')->nullable();
            $table->json('quality_flags')->nullable();
            $table->string('review_state', 20)->default('none');
            $table->timestamp('review_state_at')->nullable();
            $table->timestamp('first_review_at')->nullable();
            // Status verifikasi diturunkan dari dua kolom ini (lihat VerificationService).
            $table->foreignId('valid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('invalid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('verification_status', 20)->default('pending');
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('hidden_at')->nullable();
            $table->timestamp('opened_at');
            $table->timestamp('merged_at')->nullable();
            $table->timestamp('github_updated_at');
            $table->unique(['project_id', 'number']);
            $table->index(['author_user_id', 'verification_status']);
            $table->index(['project_id', 'state', 'opened_at']);
        });

        // Sumber activity heatmap. dedupe_key mencegah aktivitas terhitung dua kali.
        Schema::create('activities', function (Blueprint $table) {
            $table->id();
            $table->string('dedupe_key', 100)->unique();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('actor_github_id')->index();
            $table->string('type', 30);
            $table->timestamp('occurred_at')->index();
        });

        Schema::create('webhook_deliveries', function (Blueprint $table) {
            $table->id();
            $table->uuid('delivery_guid')->unique();
            $table->string('event', 50);
            $table->string('action', 50)->nullable();
            $table->json('payload');
            $table->string('status', 20)->default('received');
            $table->string('error', 500)->nullable();
            $table->timestamp('received_at')->index();
            $table->timestamp('processed_at')->nullable();
            $table->index(['status', 'received_at']);
        });
    }

    public function down(): void
    {
        foreach (['webhook_deliveries', 'activities', 'pull_requests', 'issue_claims', 'issues'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

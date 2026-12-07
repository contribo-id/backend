<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Follow, notifikasi, forum, kanban, moderasi, reward, dan modul belajar. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_follows', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['user_id', 'project_id']);
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        Schema::create('threads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            // Isi forum tetap ada walau akun penulisnya dihapus.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title', 200);
            $table->text('body');
            $table->boolean('is_locked')->default(false);
            $table->timestamp('hidden_at')->nullable();
            $table->timestamp('last_activity_at');
            $table->timestamps();
            $table->index(['project_id', 'last_activity_at']);
        });

        Schema::create('replies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('thread_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('replies')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->timestamp('hidden_at')->nullable();
            $table->timestamps();
        });

        Schema::create('board_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->string('status', 10)->default('todo');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
            $table->index(['project_id', 'status', 'position']);
        });

        Schema::create('reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reporter_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('target_type', 20);
            $table->unsignedBigInteger('target_id');
            $table->string('reason', 30);
            $table->string('details', 1000)->nullable();
            $table->string('status', 20)->default('open')->index();
            $table->string('resolution', 20)->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('handled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('user_badges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('badge', 40);
            $table->timestamp('awarded_at');
            $table->unique(['user_id', 'badge']);
        });

        Schema::create('testimonials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mentor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('body', 1000);
            $table->boolean('is_recommendation')->default(false);
            $table->timestamp('hidden_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'mentor_id', 'project_id']);
        });

        Schema::create('learning_modules', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 80)->unique();
            $table->string('title', 120);
            $table->string('summary', 300);
            $table->text('body');
            $table->string('video_url')->nullable();
            $table->string('example_pr_url')->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('is_published')->default(false);
            $table->timestamps();
        });

        Schema::create('learning_progress', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('learning_module_id')->constrained()->cascadeOnDelete();
            $table->timestamp('completed_at');
            $table->primary(['user_id', 'learning_module_id']);
        });
    }

    public function down(): void
    {
        foreach (['learning_progress', 'learning_modules', 'testimonials', 'user_badges', 'reports', 'board_tasks', 'replies', 'threads', 'notifications', 'project_follows'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

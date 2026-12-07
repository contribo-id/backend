<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Katalog project, tag, maintainer, anggota tim, usulan, dan progres checklist. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('github_repo_id')->nullable()->unique();
            $table->string('full_name', 140)->unique();
            $table->string('slug', 80)->unique();
            $table->string('title', 120);
            $table->string('summary', 300);
            $table->text('description')->nullable();
            $table->string('category', 20);
            $table->string('difficulty', 20);
            $table->unsignedSmallInteger('estimated_effort_hours')->nullable();
            $table->string('contributing_url')->nullable();
            $table->string('chat_platform', 20)->nullable();
            $table->string('chat_url')->nullable();
            $table->json('contribution_steps')->nullable();
            $table->boolean('is_active')->default(false);
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
            $table->index(['is_active', 'category', 'difficulty']);
        });

        Schema::create('project_tags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('name', 40)->index();
            $table->unique(['project_id', 'name']);
        });

        Schema::create('project_maintainers', function (Blueprint $table) {
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('mentoring_hours', 200)->nullable();
            $table->string('office_hours', 200)->nullable();
            $table->primary(['project_id', 'user_id']);
        });

        // Anggota tim mahasiswa yang boleh mengelola kanban project.
        Schema::create('project_members', function (Blueprint $table) {
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['project_id', 'user_id']);
        });

        Schema::create('project_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('category', 20);
            $table->string('description', 500);
            $table->string('status', 20)->default('pending')->index();
            $table->string('note', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('checklist_progress', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->json('completed_steps');
            $table->timestamps();
            $table->unique(['user_id', 'project_id']);
        });
    }

    public function down(): void
    {
        foreach (['checklist_progress', 'project_proposals', 'project_members', 'project_maintainers', 'project_tags', 'projects'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

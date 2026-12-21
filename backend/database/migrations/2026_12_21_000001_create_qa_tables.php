<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('test_suites', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $t->string('name');
            $t->text('description')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('archived_at')->nullable();
            $t->unique(['project_id', 'name']);
            $t->timestamps();
        });
        Schema::create('test_cases', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('lock_version')->default(1);
            $t->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $t->foreignId('suite_id')->constrained('test_suites')->cascadeOnDelete();
            $t->foreignId('task_id')->nullable()->constrained('tasks')->nullOnDelete();
            $t->string('title');
            $t->text('preconditions')->nullable();
            $t->string('type');
            $t->json('tags')->nullable();
            $t->string('priority');
            $t->string('status');
            $t->unsignedInteger('revision');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->text('review_note')->nullable();
            $t->index(['project_id', 'suite_id', 'status']);
            $t->timestamps();
        });
        Schema::create('test_case_steps', function (Blueprint $t) {
            $t->id();
            $t->foreignId('test_case_id')->constrained('test_cases')->cascadeOnDelete();
            $t->unsignedInteger('position');
            $t->text('action');
            $t->text('test_data')->nullable();
            $t->text('expected_result');
            $t->unique(['test_case_id', 'position']);
            $t->timestamps();
        });
        Schema::create('test_runs', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('lock_version')->default(1);
            $t->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $t->string('name');
            $t->string('build');
            $t->string('environment_label');
            $t->string('status');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->json('selected_case_ids');
            $t->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->text('cancellation_reason')->nullable();
            $t->uuid('request_id');
            $t->string('request_hash');
            $t->unique(['project_id', 'request_id']);
            $t->index(['project_id', 'status', 'build']);
            $t->timestamps();
        });
        Schema::create('test_results', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('lock_version')->default(1);
            $t->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $t->foreignId('test_run_id')->constrained('test_runs')->cascadeOnDelete();
            $t->foreignId('test_case_id')->constrained('test_cases')->cascadeOnDelete();
            $t->unsignedInteger('attempt_no');
            $t->unsignedInteger('case_revision');
            $t->json('case_snapshot');
            $t->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('executed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('outcome');
            $t->text('actual_result')->nullable();
            $t->text('reason')->nullable();
            $t->foreignId('retest_of_id')->nullable()->constrained('test_results')->nullOnDelete();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->unique(['test_run_id', 'test_case_id', 'attempt_no']);
            $t->index(['test_run_id', 'outcome']);
            $t->index(['assigned_to', 'outcome']);
            $t->timestamps();
        });
        Schema::create('test_step_results', function (Blueprint $t) {
            $t->id();
            $t->foreignId('test_result_id')->constrained('test_results')->cascadeOnDelete();
            $t->unsignedInteger('position');
            $t->string('outcome');
            $t->text('actual_result')->nullable();
            $t->timestamp('executed_at')->nullable();
            $t->unique(['test_result_id', 'position']);
            $t->timestamps();
        });
        Schema::create('bugs', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('lock_version')->default(1);
            $t->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $t->foreignId('task_id')->constrained('tasks')->cascadeOnDelete();
            $t->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('severity');
            $t->string('status');
            $t->text('reproduction');
            $t->text('expected_result');
            $t->text('actual_result');
            $t->string('affected_build');
            $t->string('environment_label');
            $t->foreignId('verified_result_id')->nullable()->constrained('test_results')->nullOnDelete();
            $t->string('fixed_build')->nullable();
            $t->foreignId('duplicate_of_id')->nullable()->constrained('bugs')->nullOnDelete();
            $t->text('resolution_note')->nullable();
            $t->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('verified_at')->nullable();
            $t->uuid('request_id');
            $t->string('request_hash');
            $t->unique(['task_id']);
            $t->unique(['project_id', 'request_id']);
            $t->index(['project_id', 'status', 'severity']);
            $t->timestamps();
        });
        Schema::create('bug_test_results', function (Blueprint $t) {
            $t->id();
            $t->foreignId('bug_id')->constrained('bugs')->cascadeOnDelete();
            $t->foreignId('test_result_id')->constrained('test_results')->cascadeOnDelete();
            $t->string('relation');
            $t->foreignId('linked_by')->nullable()->constrained('users')->nullOnDelete();
            $t->unique(['bug_id', 'test_result_id']);
            $t->index(['test_result_id']);
            $t->timestamps();
        });
        Schema::create('test_attachments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $t->foreignId('test_result_id')->constrained('test_results')->cascadeOnDelete();
            $t->foreignId('test_step_result_id')->nullable()->constrained('test_step_results')->nullOnDelete();
            $t->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('disk');
            $t->string('path');
            $t->string('original_name');
            $t->string('mime');
            $t->unsignedInteger('size_bytes');
            $t->timestamp('removed_at')->nullable();
            $t->unique(['disk', 'path']);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('test_attachments');
        Schema::dropIfExists('bug_test_results');
        Schema::dropIfExists('bugs');
        Schema::dropIfExists('test_step_results');
        Schema::dropIfExists('test_results');
        Schema::dropIfExists('test_runs');
        Schema::dropIfExists('test_case_steps');
        Schema::dropIfExists('test_cases');
        Schema::dropIfExists('test_suites');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function projectRecord(Blueprint $table): void
    {
        $table->id();
        $table->foreignId('project_id')->constrained()->cascadeOnDelete();
        $table->unsignedInteger('lock_version')->default(1);
        $table->timestamps();
    }

    public function up(): void
    {
        Schema::create('requirements', function (Blueprint $t) {
            $this->projectRecord($t);
            $t->foreignId('task_id')->nullable()->constrained()->nullOnDelete();
            $t->string('title');
            $t->text('description')->nullable();
            $t->text('acceptance_criteria');
            $t->string('priority');
            $t->string('status');
            $t->unsignedInteger('revision')->default(1);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->index(['project_id', 'status']);
        });
        Schema::create('test_case_requirements', function (Blueprint $t) {
            $t->foreignId('test_case_id')->constrained()->cascadeOnDelete();
            $t->foreignId('requirement_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('requirement_revision');
            $t->unsignedInteger('case_revision');
            $t->primary(['test_case_id', 'requirement_id']);
            $t->index('requirement_id');
        });
        Schema::create('test_plans', function (Blueprint $t) {
            $this->projectRecord($t);
            $t->string('name');
            $t->text('scope');
            $t->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $t->date('starts_on')->nullable();
            $t->date('ends_on')->nullable();
            $t->string('status');
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->json('scope_snapshot');
        });
        Schema::create('test_plan_cases', function (Blueprint $t) {
            $t->foreignId('test_plan_id')->constrained()->cascadeOnDelete();
            $t->foreignId('test_case_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('case_revision');
            $t->boolean('required');
            $t->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $t->json('case_snapshot');
            $t->primary(['test_plan_id', 'test_case_id']);
        });
        Schema::create('test_environments', function (Blueprint $t) {
            $this->projectRecord($t);
            $t->string('name', 100);
            $t->string('base_url', 2048)->nullable();
            $t->text('description')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->unique(['project_id', 'name']);
        });
        Schema::create('releases', function (Blueprint $t) {
            $this->projectRecord($t);
            $t->foreignId('test_plan_id')->constrained()->cascadeOnDelete();
            $t->string('version', 100);
            $t->string('build', 100);
            $t->string('status');
            $t->unsignedInteger('candidate_revision')->default(1);
            $t->json('required_environment_ids');
            $t->json('environment_snapshot');
            $t->boolean('uat_required')->default(true);
            $t->date('target_date')->nullable();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('released_at')->nullable();
            $t->text('cancellation_reason')->nullable();
            $t->json('decision_snapshot')->nullable();
            $t->json('decision_history')->nullable();
            $t->unique(['project_id', 'version']);
        });
        Schema::create('uat_approvals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('release_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('candidate_revision');
            $t->string('build');
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('decision');
            $t->text('comment')->nullable();
            $t->timestamp('decided_at');
            $t->json('evidence_snapshot');
            $t->timestamps();
            $t->index(['release_id', 'candidate_revision', 'decided_at']);
        });
        Schema::table('test_runs', function (Blueprint $t) {
            $t->foreignId('test_plan_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('release_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('environment_id')->nullable()->constrained('test_environments')->nullOnDelete();
            $t->unsignedInteger('candidate_revision')->nullable();
            $t->index(['release_id', 'candidate_revision', 'environment_id'], 'qa_candidate_runs');
        });
        Schema::table('bugs', fn (Blueprint $t) => $t->foreignId('release_id')->nullable()->constrained()->nullOnDelete());
    }

    public function down(): void
    {
        Schema::table('bugs', fn (Blueprint $t) => $t->dropConstrainedForeignId('release_id'));
        Schema::table('test_runs', function (Blueprint $t) {
            $t->dropIndex('qa_candidate_runs');
            foreach (['release_id', 'environment_id', 'test_plan_id'] as $key) {
                $t->dropConstrainedForeignId($key);
            }
            $t->dropColumn('candidate_revision');
        });
        foreach (['uat_approvals', 'releases', 'test_environments', 'test_plan_cases', 'test_plans', 'test_case_requirements', 'requirements'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('qa_automations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('test_plan_id')->constrained()->cascadeOnDelete();
            $t->foreignId('environment_id')->constrained('test_environments')->cascadeOnDelete();
            $t->unsignedInteger('environment_version');
            $t->string('name', 100);
            $t->string('token_hash', 64)->unique();
            $t->boolean('allow_releases')->default(false);
            $t->string('cadence', 12)->nullable();
            $t->dateTime('next_due_at')->nullable()->index();
            $t->uuid('pending_job')->nullable();
            $t->dateTime('queued_at')->nullable();
            $t->dateTime('last_import_at')->nullable();
            $t->dateTime('revoked_at')->nullable();
            $t->timestamps();
        });
        Schema::table('test_runs', function (Blueprint $t) {
            $t->foreignId('qa_automation_id')->nullable()->constrained()->nullOnDelete();
            $t->string('source', 24)->default('manual');
            $t->string('external_id', 150)->nullable();
            $t->unique(['qa_automation_id', 'external_id'], 'qa_import_key');
        });
        Schema::table('test_results', function (Blueprint $t) {
            $t->unsignedInteger('duration_ms')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('test_results', fn (Blueprint $t) => $t->dropColumn('duration_ms'));
        Schema::table('test_runs', function (Blueprint $t) {
            $t->dropForeign(['qa_automation_id']);
            $t->dropUnique('qa_import_key');
            $t->dropColumn(['qa_automation_id', 'source', 'external_id']);
        });
        Schema::dropIfExists('qa_automations');
    }
};

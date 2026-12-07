<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_attachments', function (Blueprint $table) {
            $table->string('disk', 32)->default('local');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->string('avatar_disk', 32)->nullable();
            $table->string('avatar_path')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('task_attachments', fn (Blueprint $table) => $table->dropColumn('disk'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['avatar_disk', 'avatar_path']));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_branding', function (Blueprint $table) {
            $table->string('app_name', 100)->default('Task Manager');
        });
    }

    public function down(): void
    {
        Schema::table('app_branding', fn (Blueprint $table) => $table->dropColumn('app_name'));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_branding', function (Blueprint $table) {
            $table->string('accent', 7)->nullable();
            $table->string('background', 7)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('app_branding', fn (Blueprint $table) => $table->dropColumn(['accent', 'background']));
    }
};

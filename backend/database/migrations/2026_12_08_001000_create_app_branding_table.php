<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_branding', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->longText('logo');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_branding');
    }
};

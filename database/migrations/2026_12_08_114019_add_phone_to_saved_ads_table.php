<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migration.
     */
    public function up(): void
    {
        Schema::table('saved_ads', function (Blueprint $table): void {
            $table->string('phone')->nullable()->after('url');
        });
    }

    /**
     * Reverse the migration.
     */
    public function down(): void
    {
        Schema::table('saved_ads', function (Blueprint $table): void {
            $table->dropColumn('phone');
        });
    }
};

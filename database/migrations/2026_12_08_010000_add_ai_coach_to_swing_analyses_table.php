<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Analisis AI Coach (Claude) untuk hasil Golf Analyzer.
 * Disimpan sekali, supaya membuka ulang halaman hasil tidak memanggil Claude lagi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('swing_analyses', function (Blueprint $table) {
            $table->json('ai_coach')->nullable()->after('captures');
            $table->timestamp('ai_coach_at')->nullable()->after('ai_coach');
        });
    }

    public function down(): void
    {
        Schema::table('swing_analyses', function (Blueprint $table) {
            $table->dropColumn(['ai_coach', 'ai_coach_at']);
        });
    }
};

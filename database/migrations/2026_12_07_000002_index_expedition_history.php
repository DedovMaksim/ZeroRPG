<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expedition_reports', function (Blueprint $table): void {
            $table->index(['robot_id', 'finished_at', 'id'], 'expedition_reports_robot_finished');
        });
    }

    public function down(): void
    {
        Schema::table('expedition_reports', function (Blueprint $table): void {
            $table->dropIndex('expedition_reports_robot_finished');
        });
    }
};

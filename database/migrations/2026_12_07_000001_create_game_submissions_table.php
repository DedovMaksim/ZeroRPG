<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('game_submissions', function (Blueprint $table): void {
            $table->foreignId('robot_id')->constrained()->cascadeOnDelete();
            $table->uuid('token');
            $table->primary(['robot_id', 'token']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_submissions');
    }
};

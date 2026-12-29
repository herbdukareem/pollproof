<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Photographs of result sheets, one per ballot per unit. Stored apart from results and never
     * counted as one. A retake is a new row pointing at the first photo, which is kept.
     */
    public function up(): void
    {
        Schema::create('result_sheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->foreignId('election_id')->constrained()->cascadeOnDelete();
            $table->foreignId('polling_unit_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('form', 8)->default('EC8A');
            $table->string('photo_path');
            $table->string('photo_sha256', 64);
            $table->foreignId('retake_of_id')->nullable()->constrained('result_sheets')->nullOnDelete();
            $table->string('retake_reason')->nullable();
            $table->timestamp('captured_at');
            $table->timestamps();
            $table->unique(['polling_unit_id', 'election_id', 'photo_sha256']);
            $table->index(['campaign_id', 'election_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('result_sheets');
    }
};

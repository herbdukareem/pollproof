<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** One on/off switch per new feature per campaign. No row means off. */
    public function up(): void
    {
        Schema::create('campaign_features', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->string('feature', 40);
            $table->boolean('enabled')->default(false);
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['campaign_id', 'feature']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_features');
    }
};

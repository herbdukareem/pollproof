<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The agent's taps through polling day (arrived, officials present, ... EC8A pasted) and the
     * problems a No opens, which a desk marks handled.
     */
    public function up(): void
    {
        Schema::create('unit_status_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->foreignId('polling_unit_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('step', 32);
            $table->boolean('answer');
            $table->string('note', 500)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->timestamp('captured_at');
            $table->uuid('client_id')->nullable()->unique()->comment('The phone\'s id for the tap, so a retried send is not counted twice');
            $table->timestamps();
            $table->index(['polling_unit_id', 'step']);
            $table->index(['campaign_id', 'step', 'answer']);
        });

        Schema::create('unit_problems', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->foreignId('polling_unit_id')->constrained()->cascadeOnDelete();
            $table->string('step', 32);
            $table->foreignId('event_id')->nullable()->constrained('unit_status_events')->nullOnDelete();
            $table->string('note', 500)->nullable();
            $table->timestamp('opened_at');
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('handled_at')->nullable();
            $table->string('handled_note', 500)->nullable();
            $table->timestamps();
            $table->unique(['polling_unit_id', 'step']);
            $table->index(['campaign_id', 'handled_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unit_problems');
        Schema::dropIfExists('unit_status_events');
    }
};

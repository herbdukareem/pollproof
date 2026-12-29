<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Escalating an incident to its LGA's incident manager: who manages each LGA, and on each
     * incident why it went up, what was already tried, the manager's answer and the stand-down.
     */
    public function up(): void
    {
        Schema::create('incident_managers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lga_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['campaign_id', 'lga_id']);
        });

        Schema::table('incidents', function (Blueprint $table) {
            $table->timestamp('escalated_at')->nullable()->after('responded_at');
            $table->foreignId('escalated_by')->nullable()->after('escalated_at')->constrained('users')->nullOnDelete();
            $table->string('escalation_reason', 500)->nullable()->after('escalated_by');
            $table->string('escalation_tried', 500)->nullable()->after('escalation_reason');
            $table->foreignId('manager_id')->nullable()->after('escalation_tried')->constrained('users')->nullOnDelete();
            $table->foreignId('manager_notice_id')->nullable()->after('manager_id')->constrained('notices')->nullOnDelete();
            $table->text('manager_response')->nullable()->after('manager_notice_id');
            $table->timestamp('manager_responded_at')->nullable()->after('manager_response');
            $table->timestamp('stood_down_at')->nullable()->after('manager_responded_at');
            $table->index(['campaign_id', 'escalated_at']);
        });
    }

    public function down(): void
    {
        Schema::table('incidents', function (Blueprint $table) {
            $table->dropIndex(['campaign_id', 'escalated_at']);
            $table->dropConstrainedForeignId('escalated_by');
            $table->dropConstrainedForeignId('manager_id');
            $table->dropConstrainedForeignId('manager_notice_id');
            $table->dropColumn(['escalated_at', 'escalation_reason', 'escalation_tried', 'manager_response', 'manager_responded_at', 'stood_down_at']);
        });
        Schema::dropIfExists('incident_managers');
    }
};

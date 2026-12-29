<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Figures typed from the EC8A beyond the party votes, a second filing held out of the totals,
     * a result filed on an agent's behalf, and a verifier's decision. All optional, so existing
     * rows and older apps are unaffected.
     */
    public function up(): void
    {
        Schema::table('result_submissions', function (Blueprint $table) {
            $table->unsignedInteger('registered')->nullable()->after('accredited')->comment('Registered voters as written on the form');
            $table->unsignedInteger('written_total_valid')->nullable()->after('total_cast')->comment('Total valid votes as written on the form');
            $table->unsignedInteger('written_total_cast')->nullable()->after('written_total_valid')->comment('Total votes cast as written on the form');
            $table->boolean('as_written')->default(false)->after('written_total_cast')->comment('Sent as written although a check failed');
            $table->boolean('held')->default(false)->index()->after('is_current')->comment('A second filing, held out of every total until decided');
            $table->foreignId('filed_by')->nullable()->after('user_id')->constrained('users')->nullOnDelete()->comment('Who typed it, when filed on the agent\'s behalf');
            $table->string('decision')->nullable()->after('review_note')->comment('kept, replaced, used, entered, set_aside');
            $table->foreignId('decided_by')->nullable()->after('decision')->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable()->after('decided_by');
            $table->string('decision_reason', 500)->nullable()->after('decided_at');
        });
    }

    public function down(): void
    {
        Schema::table('result_submissions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('filed_by');
            $table->dropConstrainedForeignId('decided_by');
            $table->dropIndex(['held']);
            $table->dropColumn(['registered', 'written_total_valid', 'written_total_cast', 'as_written', 'held', 'decision', 'decided_at', 'decision_reason']);
        });
    }
};

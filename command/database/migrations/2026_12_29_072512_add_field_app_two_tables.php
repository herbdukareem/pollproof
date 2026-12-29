<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * For agent app 2.0: incidents sent to an agent to check (with their answer), crash reports
     * from phones, and six-digit sign-in codes kept only as hashes.
     */
    public function up(): void
    {
        Schema::table('incidents', function (Blueprint $table) {
            $table->foreignId('assigned_user_id')->nullable()->after('assigned_to')->constrained('users')->nullOnDelete();
            $table->string('instruction', 500)->nullable()->after('assigned_user_id');
            $table->text('response')->nullable()->after('instruction');
            $table->timestamp('responded_at')->nullable()->after('response');
        });

        Schema::create('crash_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('fingerprint', 64)->comment('The fault: the error type and its top frames, hashed');
            $table->string('error', 500);
            $table->text('stack')->nullable();
            $table->string('screen', 80)->nullable();
            $table->string('build', 40)->nullable();
            $table->boolean('offline')->default(false);
            $table->unsignedInteger('count')->default(1);
            $table->unsignedInteger('phones')->default(1);
            $table->json('reporters')->nullable()->comment('The accounts that hit it, to count phones');
            $table->timestamp('first_seen');
            $table->timestamp('last_seen');
            $table->timestamps();
            $table->unique(['campaign_id', 'fingerprint', 'build']);
        });

        Schema::create('sign_in_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('code_hash');
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->unsignedTinyInteger('tries')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sign_in_codes');
        Schema::dropIfExists('crash_reports');
        Schema::table('incidents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assigned_user_id');
            $table->dropColumn(['instruction', 'response', 'responded_at']);
        });
    }
};

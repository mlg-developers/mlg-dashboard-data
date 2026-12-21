<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Duplicate-SMS guard. Adds three NEW nullable/default columns to sms_campaigns; nothing existing is
 * changed, rewritten or dropped, and each column is only added when it is missing.
 *  - idempotency_key: one send click = one key; a repeated request with the same key returns the
 *                     campaign that already exists instead of sending again.
 *  - skipped_count:   recipients left out because they already received an SMS recently.
 *  - uncertain:       the gateway did not answer in time, so the messages may or may not have gone out.
 * down() only removes these columns and is never run by a deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sms_campaigns')) {
            return;
        }
        Schema::table('sms_campaigns', function (Blueprint $table) {
            if (! Schema::hasColumn('sms_campaigns', 'idempotency_key')) {
                $table->string('idempotency_key', 80)->nullable()->unique();
            }
            if (! Schema::hasColumn('sms_campaigns', 'skipped_count')) {
                $table->unsignedInteger('skipped_count')->default(0);
            }
            if (! Schema::hasColumn('sms_campaigns', 'uncertain')) {
                $table->boolean('uncertain')->default(false);
            }
        });
    }

    public function down(): void
    {
        Schema::table('sms_campaigns', function (Blueprint $table) {
            foreach (['idempotency_key', 'skipped_count', 'uncertain'] as $column) {
                if (Schema::hasColumn('sms_campaigns', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};

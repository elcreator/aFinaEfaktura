<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EF07: the package's deadline watch (Deadlines\DeadlineWatcher) until a kernel card holds it (EKR-8).
 *
 * - `report_by` (only when `deadlines.report_days` is set) and `status_by` (a Peppol send not confirmed within
 *   `peppol.status_alert_hours`) rows of a recorded document, by `document_id` and `invoice_id`; `due_at` is the
 *   exact instant of an hourly deadline;
 * - `warned_at` and `alerted_at`: each stage raises its review once;
 * - the operator's decision on a buyer outside Peppol, on the order's `issue_by` row: `send_anyway` or
 *   `alternative`, who and when, and for the alternative path the channel, the way the buyer consented and the
 *   date (tokens and a date only, never the correspondence).
 */
return new class () extends Migration {
    private const COLUMNS = ['due_at', 'document_id', 'invoice_id', 'warned_at', 'alerted_at', 'decision', 'decision_review_id', 'decided_by', 'decided_at', 'decision_details'];

    public function up(): void
    {
        if (!Schema::hasTable('efaktura_deadlines') || Schema::hasColumn('efaktura_deadlines', 'due_at')) {
            return;
        }

        Schema::table('efaktura_deadlines', function (Blueprint $table) {
            $table->timestamp('due_at')->nullable();
            $table->char('document_id', 36)->nullable();
            $table->string('invoice_id', 64)->nullable();
            $table->timestamp('warned_at')->nullable();
            $table->timestamp('alerted_at')->nullable();
            $table->string('decision', 16)->nullable(); // send_anyway|alternative
            $table->unsignedBigInteger('decision_review_id')->nullable();
            $table->string('decided_by', 64)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->json('decision_details')->nullable();
            $table->index(['status', 'due_at'], 'efaktura_deadlines_status_due_at');
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('efaktura_deadlines', 'due_at')) {
            return;
        }

        Schema::table('efaktura_deadlines', function (Blueprint $table) {
            $table->dropIndex('efaktura_deadlines_status_due_at');
        });

        foreach (self::COLUMNS as $column) {
            Schema::table('efaktura_deadlines', function (Blueprint $table) use ($column) {
                $table->dropColumn($column);
            });
        }
    }
};

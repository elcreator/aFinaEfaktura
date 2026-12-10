<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EF08: one row per refund part (a refund of one order) the package issues a credit note for, recorded before it is
 * sent: the refund's ref (idempotency), the amount (the sum of an invoice's refunds is capped at its total), the frozen
 * draft (sent again unchanged under the same `Idempotency-Key`) and what came of it. No personal data: the draft
 * holds no buyer, who is copied from the original invoice when the request is made.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('efaktura_credit_notes')) {
            return;
        }

        Schema::create('efaktura_credit_notes', function (Blueprint $table) {
            $table->id();
            $table->char('connection_id', 36);
            $table->string('environment', 32);
            $table->string('refund_ref', 191);
            $table->string('commerce_source', 191);
            $table->string('order_local_id', 191);
            $table->string('invoice_id', 64);
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->unsignedInteger('attempt')->default(1);
            $table->json('draft');
            $table->string('status', 16)->default('pending'); // pending|created|failed
            $table->string('credit_note_id', 64)->nullable();
            $table->json('credit_note')->nullable();
            $table->char('document_id', 36)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['connection_id', 'refund_ref']);
            $table->index(['connection_id', 'invoice_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('efaktura_credit_notes');
    }
};

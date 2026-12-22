<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ACC-13: one row per refund part of an invoice of several VAT rates or treatments, which a person allocates to the
 * invoice's lines (Refunds\RefundAllocations): the lines as efaktura.sk showed them, the credit notes of the invoice
 * the package did not issue, the allocation by line, the credit note's lines proposed from it and who confirmed them.
 * No personal data: line descriptions are the goods', the buyer is never stored.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('efaktura_refund_allocations')) {
            return;
        }

        Schema::create('efaktura_refund_allocations', function (Blueprint $table) {
            $table->id();
            $table->char('connection_id', 36);
            $table->string('environment', 32);
            $table->string('refund_ref', 191);
            $table->string('review_subject', 128);
            $table->string('commerce_source', 191);
            $table->string('order_local_id', 191);
            $table->string('invoice_id', 64);
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->date('refunded_on'); // in the shop's time zone: the correction's deadline counts from its month
            $table->boolean('prices_include_vat');
            $table->json('lines');
            $table->json('credits')->nullable();
            $table->json('allocation')->nullable();
            $table->json('items')->nullable();
            $table->string('proposal', 16)->nullable();
            $table->string('status', 16)->default('open'); // open|proposed|confirmed
            $table->string('reason', 32);
            $table->string('proposed_by', 64)->nullable();
            $table->string('confirmed_by', 64)->nullable();
            $table->dateTime('confirmed_at')->nullable();
            $table->timestamps();
            $table->unique(['connection_id', 'refund_ref']);
            $table->index(['connection_id', 'invoice_id']);
            $table->index(['connection_id', 'review_subject']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('efaktura_refund_allocations');
    }
};

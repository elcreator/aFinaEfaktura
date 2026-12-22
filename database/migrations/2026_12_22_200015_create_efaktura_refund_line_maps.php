<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ACC-13ef-remap: a line of an earlier confirmed refund allocation mapped by a person to the invoice's line now, after
 * the lines were edited or reordered in efaktura.sk (Refunds\RefundAllocations::confirmRemap()). Rows are only added,
 * never changed: the allocation row stays as it was confirmed. No personal data: the actor is an operator id.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('efaktura_refund_line_maps')) {
            return;
        }

        Schema::create('efaktura_refund_line_maps', function (Blueprint $table) {
            $table->id();
            $table->char('connection_id', 36);
            $table->string('invoice_id', 64);
            $table->unsignedBigInteger('allocation_id'); // efaktura_refund_allocations.id of the earlier refund
            $table->string('refund_ref', 191); // the earlier refund's
            $table->unsignedSmallInteger('old_line');
            $table->unsignedSmallInteger('new_line');
            $table->char('old_fingerprint', 16);
            $table->char('new_fingerprint', 16);
            $table->char('content_fingerprint', 16);
            $table->string('code', 16);
            $table->string('confirmed_for', 191); // the refund whose review the person confirmed it from
            $table->string('confirmed_by', 64);
            $table->text('reason')->nullable();
            $table->dateTime('created_at');
            $table->index(['connection_id', 'invoice_id']);
            $table->index('allocation_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('efaktura_refund_line_maps');
    }
};

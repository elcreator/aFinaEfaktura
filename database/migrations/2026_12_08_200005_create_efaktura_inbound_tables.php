<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EF06: the invoices the package sent through Peppol, with the schedule of their status reads (aFina has no query of
 * documents by status), and the facts verified webhooks and the Peppol event list told about them or about the
 * organisation's Peppol participant. Ids, states and provider times only: no personal data.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('efaktura_sent_documents')) {
            Schema::create('efaktura_sent_documents', function (Blueprint $table) {
                $table->id();
                $table->char('connection_id', 36);
                $table->string('environment', 32);
                $table->string('invoice_id', 64);
                $table->string('document_id', 64);
                $table->string('commerce_source', 64)->default('');
                $table->string('order_local_id', 64)->default('');
                $table->string('subject_key', 128)->default('');
                // The send: the anchor of the status read schedule (spec §16.2).
                $table->timestamp('sent_at')->useCurrent();
                $table->timestamp('next_poll_at')->nullable();
                $table->unsignedInteger('polls')->default(0);
                $table->string('state', 16)->nullable(); // the last Peppol send state read
                $table->timestamp('settled_at')->nullable(); // the send is SENT or ERROR: no more status reads
                $table->string('reporting', 16)->nullable(); // the last report state applied
                $table->string('evidence', 16)->nullable(); // sent|delivered (stored), sent_none|delivered_none (given up)
                // The stage being read again after a missing answer: since, tries, next read.
                $table->string('evidence_want', 16)->nullable();
                $table->timestamp('evidence_since')->nullable();
                $table->unsignedInteger('evidence_tries')->default(0);
                $table->timestamp('evidence_next_at')->nullable();
                $table->timestamp('status_unknown_at')->nullable(); // PEPPOL_STATUS_UNKNOWN raised
                $table->unsignedInteger('revision')->default(0);
                $table->timestamps();
                $table->unique(['connection_id', 'invoice_id']);
                // Named: the generated name is over MySQL's 64 characters.
                $table->index(['connection_id', 'settled_at', 'next_poll_at'], 'efaktura_sent_documents_poll');
            });
        }

        if (!Schema::hasTable('efaktura_inbound_facts')) {
            Schema::create('efaktura_inbound_facts', function (Blueprint $table) {
                $table->id();
                $table->char('connection_id', 36);
                $table->string('environment', 32);
                $table->string('invoice_id', 64)->default(''); // '' for the organisation's participant
                $table->string('kind', 16); // delivered|delivery_failed|reporting|participant
                $table->string('status', 16);
                // The provider's time, RFC 3339 UTC with milliseconds: the order facts are applied in.
                $table->string('occurred_at', 32);
                $table->string('message_id', 191)->nullable();
                $table->string('transaction_id', 191)->nullable();
                $table->string('code', 64)->nullable();
                $table->string('source', 16); // webhook|events
                $table->string('event_id', 191)->nullable();
                // What makes two facts one (InboundFacts::identity()): the invoice, kind, state, provider time and
                // message id, or with `webhooks.event_identity` the provider's event id.
                $table->char('identity', 64);
                $table->timestamp('applied_at')->nullable();
                $table->string('outcome', 16)->nullable(); // applied|stale (older than the state held)
                $table->timestamp('created_at')->nullable();
                $table->unique(['connection_id', 'identity'], 'efaktura_inbound_facts_unique');
                $table->index(['connection_id', 'invoice_id', 'applied_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('efaktura_inbound_facts');
        Schema::dropIfExists('efaktura_sent_documents');
    }
};

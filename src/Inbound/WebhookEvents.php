<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Inbound;

use Elcreator\aFinaEfaktura\Peppol\PeppolStatus;

/**
 * efaktura.sk's webhook events the package listens to (A.22, A.45, A.50, A.65) and what each means here. The names
 * of the report and participant events in a body are not verified (U until the sandbox gate): both spellings of the
 * report events are read, and every `participant.*` event counts.
 */
final class WebhookEvents
{
    public const SENT = 'peppol.document.sent';
    public const DELIVERED = 'peppol.document.delivered';
    public const FAILED = 'peppol.document.failed';
    public const INVOICE_PAID = 'invoice.paid';
    public const INVOICE_UPDATED = 'invoice.updated';
    public const PARTICIPANT_FAILED = 'participant.failed';
    public const HELD_ELSEWHERE = 'PARTICIPANT_HELD_ELSEWHERE';

    /** The invoice events the processor handles besides the reports. */
    public const DOCUMENTS = [self::SENT, self::DELIVERED, self::FAILED, self::INVOICE_PAID, self::INVOICE_UPDATED];

    /** The participant events the package knows (the processor takes any `participant.*`). */
    public const PARTICIPANTS = ['participant.activated', self::PARTICIPANT_FAILED, 'participant.deactivated', 'participant.reception_moved'];

    /**
     * What `efaktura:webhooks:install` subscribes the endpoint to: every event the processor handles, the reports in
     * both spellings (which one efaktura.sk sends is U). An endpoint subscribed to another list is replaced by the
     * next install or rotation.
     */
    public const SUBSCRIBED = [
        self::SENT, self::DELIVERED, self::FAILED, self::INVOICE_PAID, self::INVOICE_UPDATED,
        'peppol.document.fs_report_submitted', 'peppol.document.fs_report_accepted', 'peppol.document.fs_report_rejected', 'peppol.document.fs_report_failed',
        'fs_report.submitted', 'fs_report.accepted', 'fs_report.rejected', 'fs_report.failed',
        'participant.activated', self::PARTICIPANT_FAILED, 'participant.deactivated', 'participant.reception_moved',
    ];

    /** Report events in the partner spelling (A.45) and the event list's (A.17), to the K44 `reporting` value (LB-SK-EINV-REPORT). */
    public const REPORTS = [
        'peppol.document.fs_report_submitted' => 'pending',
        'peppol.document.fs_report_accepted' => 'reported',
        'peppol.document.fs_report_rejected' => 'rejected',
        'peppol.document.fs_report_failed' => 'failed',
        'fs_report.submitted' => 'pending',
        'fs_report.accepted' => 'reported',
        'fs_report.rejected' => 'rejected',
        'fs_report.failed' => 'failed',
    ];

    /** Participant states the facts keep. */
    public const ACTIVATED = 'activated';
    public const PARTICIPANT_STATE_FAILED = 'failed';
    public const HELD = 'held_elsewhere';
    public const DEACTIVATED = 'deactivated';
    public const MOVED = 'moved';

    /** Whether the event is about one invoice. */
    public static function document(string $event): bool
    {
        return in_array($event, self::DOCUMENTS, true) || isset(self::REPORTS[$event]);
    }

    public static function participant(string $event): bool
    {
        return str_starts_with($event, 'participant.');
    }

    /** The participant state a `participant.*` event stands for; null for one the package does not know. */
    public static function participantState(string $event, ?string $code): ?string
    {
        return match (true) {
            in_array($event, ['participant.activated', 'participant.enrolled'], true) => self::ACTIVATED,
            $event === self::PARTICIPANT_FAILED => $code === self::HELD_ELSEWHERE ? self::HELD : self::PARTICIPANT_STATE_FAILED,
            $event === 'participant.deactivated' => self::DEACTIVATED,
            str_contains($event, 'moved') || str_contains($event, 'held_elsewhere') || str_contains($event, 'transferred') => self::MOVED,
            default => null,
        };
    }

    /** Whether a failed delivery names a buyer outside Peppol (A.19), by its code or its text. */
    public static function notRegistered(?string $code, ?string $text): bool
    {
        return ($code !== null && strtoupper($code) === 'RECEIVER_NOT_REGISTERED')
            || ($text !== null && preg_match(PeppolStatus::NOT_REGISTERED, $text) === 1);
    }
}

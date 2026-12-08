<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Peppol;

use Elcreator\aFina\Documents\DocumentRecipient;
use Elcreator\aFinaEfaktura\Buyers\Buyer;

/**
 * A Slovak Peppol participant (spec §14.2, A.20): the buyer's DIČ under scheme `0245` on live and `9915` in the
 * sandbox. Never the IČO, never digits taken from the IČ DPH: Peppol routes an eFaktúra by the DIČ only.
 */
final readonly class ParticipantId
{
    public const LIVE = '0245';
    public const TEST = '9915';

    /** A Slovak DIČ: 10 digits. */
    public const DIC = '~^\d{10}$~';

    private function __construct(public string $scheme, public string $value)
    {
    }

    /** The scheme of an environment: `9915` on test, `0245` otherwise. */
    public static function scheme(string $environment): string
    {
        return $environment === 'test' ? self::TEST : self::LIVE;
    }

    /** The participant of a buyer's DIČ in an environment; null without a DIČ of 10 digits. */
    public static function forBuyer(?string $dic, string $environment): ?self
    {
        $dic = $dic === null ? '' : trim($dic);

        return preg_match(self::DIC, $dic) === 1 ? new self(self::scheme($environment), $dic) : null;
    }

    /** `0245:2099000001` or `9915:2099000001`; null for anything else. */
    public static function parse(string $id): ?self
    {
        if (preg_match('~^(0245|9915):(\d{10})$~', trim($id), $m) !== 1) {
            return null;
        }

        return new self($m[1], $m[2]);
    }

    public function __toString(): string
    {
        return $this->scheme . ':' . $this->value;
    }

    /**
     * The recipient as the K44 document names them, each id apart: IČO as the company id, DIČ as the tax id, IČ DPH
     * as the VAT id, and the participant when Peppol is expected.
     */
    public static function recipient(Buyer $buyer, ?self $participant = null): DocumentRecipient
    {
        $name = $buyer->customer['name'] ?? null;

        return new DocumentRecipient(
            is_string($name) && $name !== '' ? mb_substr($name, 0, 191) : null,
            $buyer->country,
            $buyer->ids->ico,
            $buyer->ids->dic === null ? null : mb_substr($buyer->ids->dic, 0, 191),
            $buyer->ids->icDph === null ? null : mb_substr($buyer->ids->icDph, 0, 191),
            $participant?->scheme,
            $participant?->value,
        );
    }
}

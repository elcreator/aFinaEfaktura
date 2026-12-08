<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Http;

/**
 * A downloaded invoice file (`GET …/pdf` or `…/xml`, A.12). `ublSource` is the `X-Efaktura-Ubl-Source` header of an
 * XML: `preview` before the Peppol send, `archive` after; null when absent or unknown. Only an `archive` UBL is the
 * legal original (spec §15.3).
 */
final class Download
{
    public const PREVIEW = 'preview';
    public const ARCHIVE = 'archive';

    public function __construct(
        public readonly string $bytes,
        public readonly string $contentType,
        public readonly ?string $filename = null,
        public readonly ?string $ublSource = null,
        public readonly ?string $requestId = null,
    ) {
    }

    public function sha256(): string
    {
        return hash('sha256', $this->bytes);
    }

    public function isArchive(): bool
    {
        return $this->ublSource === self::ARCHIVE;
    }

    /** The UBL source a header names, or null. */
    public static function source(?string $header): ?string
    {
        $value = strtolower(trim((string) $header));

        return in_array($value, [self::PREVIEW, self::ARCHIVE], true) ? $value : null;
    }

    /** The file name of a `Content-Disposition` header, reduced to a safe base name; null without one. */
    public static function filename(?string $header): ?string
    {
        $header = (string) $header;
        $name = null;

        if (preg_match("~filename\\*\\s*=\\s*(?:UTF-8|utf-8)''([^;]+)~", $header, $m) === 1) {
            $name = rawurldecode(trim($m[1]));
        } elseif (preg_match('~filename\\s*=\\s*"([^"]*)"~', $header, $m) === 1 || preg_match('~filename\\s*=\\s*([^;\\s]+)~', $header, $m) === 1) {
            $name = $m[1];
        }

        if ($name === null) {
            return null;
        }

        $name = basename(str_replace('\\', '/', $name));
        $name = (string) preg_replace('~[^\\w.\\-]+~u', '_', $name);

        return $name === '' || $name === '.' || $name === '..' ? null : mb_substr($name, 0, 120);
    }
}

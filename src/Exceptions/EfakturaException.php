<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

use Elcreator\aFinaEfaktura\Http\Redactor;
use Elcreator\aFinaEfaktura\Support\Lang;

/**
 * Base of every aFinaEfaktura error. `errorCode` is stable and upper-case (`RATE_LIMITED`, `VALIDATION_ITEMS`);
 * the message is redacted on construction, so it is safe for logs, the delivery error and the UI. `apiCode` is
 * efaktura.sk's own code when it sent one (`INSUFFICIENT_CREDIT`), `requestId` its `X-Request-Id`.
 *
 * No exception keeps the transport exception as `previous`: it carries the request with its credentials.
 */
abstract class EfakturaException extends \RuntimeException
{
    public ?string $apiCode = null;

    public ?string $requestId = null;

    /**
     * @param string $errorCode upper-case code, the prefix of the delivery reason
     * @param int|null $httpStatus efaktura.sk's HTTP status, when there was an answer
     * @param list<string> $secrets credential values to remove from the message
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly ?int $httpStatus = null,
        array $secrets = [],
    ) {
        parent::__construct(Redactor::text($message, $secrets));
    }

    /** Whether the same request may simply be sent again later. */
    abstract public function retryable(): bool;

    /** Adds what efaktura.sk said about the answer (its code and request id). */
    public function withAnswer(?string $apiCode, ?string $requestId): static
    {
        $this->apiCode = $apiCode;
        $this->requestId = $requestId;

        return $this;
    }

    /** Translation key of the operator text for this error. */
    public function messageKey(): string
    {
        return Lang::key('error_' . strtolower($this->errorCode));
    }

    /** Translation key telling the operator what to change, for permanent failures; null when none applies. */
    public function remedy(): ?string
    {
        $key = Lang::key('remedy_' . strtolower($this->errorCode));

        return Lang::has($key) ? $key : null;
    }

    /** `CODE: message`, the form the kernel reads its error code column from. */
    public function deliveryReason(): string
    {
        return $this->errorCode . ': ' . $this->getMessage();
    }
}

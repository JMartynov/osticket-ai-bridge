<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: every refusal as defined in docs/api-contract.md, section 4.

namespace AiBridge;

final class ApiError extends \RuntimeException
{
    private const CODES = array(
        'INVALID_REQUEST' => array(400, 'The request cannot be read.'),
        'UNAUTHORIZED' => array(401, 'The key is missing or wrong.'),
        'FORBIDDEN_IP' => array(403, "The caller's address is not allowed."),
        'HTTPS_REQUIRED' => array(403, 'HTTPS is required.'),
        'KEY_NOT_ALLOWED' => array(403, 'This key may not use this address.'),
        'FEATURE_DISABLED' => array(403, 'This function is switched off or not set up.'),
        'NOT_FOUND' => array(404, 'It does not exist or is not visible.'),
        'METHOD_NOT_ALLOWED' => array(405, 'Another method is needed.'),
        'STALE_CONTEXT' => array(409, 'The ticket changed after it was read.'),
        'REPLY_NOT_POSSIBLE' => array(409, 'A reply is not possible.'),
        'ACTION_NOT_POSSIBLE' => array(409, 'The action is not possible.'),
        'PAYLOAD_TOO_LARGE' => array(413, 'The request or attachment is too large.'),
        'VALIDATION_ERROR' => array(422, 'A value is not valid.'),
        'TEXT_NOT_STORABLE' => array(422, 'The text contains something osTicket would remove or replace.'),
        'INTERNAL_ERROR' => array(500, 'Unexpected failure.'),
        'SEARCH_TIMEOUT' => array(504, 'The search took too long. Use rarer or more words; the same search would fail again.'),
        'BUSY' => array(503, 'Another call is working on this ticket.'),
    );

    /** @param string[] $reasons short labels, never values of a request */
    public function __construct(
        public readonly string $errorCode,
        public readonly array $reasons = array(),
        ?string $message = null,
        public readonly string $stored = 'no'
    ) {
        parent::__construct($message ?? self::CODES[$errorCode][1]);
    }

    public function status(): int
    {
        return self::CODES[$this->errorCode][0];
    }

    public static function invalid(string $field, string $problem): self
    {
        return new self('VALIDATION_ERROR', array(), "$field: $problem.");
    }
}

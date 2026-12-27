<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: position in a list of tickets, valid only for the same filters and order.

namespace AiBridge;

final class ListCursor
{
    /** @param int $contact time of the last contact as the database shows it: 20261223091502 */
    public function __construct(
        public readonly int $contact,
        public readonly int $ticketId,
        private readonly string $fingerprint
    ) {
    }

    public function encode(): string
    {
        return Cursor::pack(array('v' => 2, 'p' => array($this->contact, $this->ticketId), 'q' => $this->fingerprint));
    }

    public static function decode(string $text, string $fingerprint): self
    {
        $data = Cursor::unpack($text);
        if (($data['v'] ?? null) !== 2 || !Cursor::numbers($data['p'] ?? null, 2)) {
            throw ApiError::invalid('cursor', 'is not one of a ticket list');
        }
        if (($data['q'] ?? null) !== $fingerprint) {
            throw ApiError::invalid('cursor', 'belongs to other filters or another order');
        }
        return new self($data['p'][0], $data['p'][1], $fingerprint);
    }
}

<?php
// SPDX-License-Identifier: GPL-2.0-only
// osTicket 1.17

return new class extends OsTicketWithInstances {
    public function tested(): array
    {
        return array('1.17.9');
    }
};

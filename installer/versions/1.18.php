<?php
// SPDX-License-Identifier: GPL-2.0-only
// osTicket 1.18

return new class extends OsTicketWithInstances {
    public function tested(): array
    {
        return array('1.18.5', '1.18.1');
    }

    public function outdated(): array
    {
        return array('1.18.1');
    }
};

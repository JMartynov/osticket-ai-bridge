<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: after osTicket was asked to write, a failure means "unknown", never "no".

namespace AiBridge;

final class Write
{
    private static bool $hasStarted = false;

    /** From here on no error of this request may say "nothing stored". */
    public static function hasStarted(): bool
    {
        return self::$hasStarted;
    }

    /** Runs osTicket's writing function; an empty result counts as a failure. */
    public static function once(callable $write): mixed
    {
        return self::check($write) ?: throw new ApiError('INTERNAL_ERROR', array(), null, 'unknown');
    }

    /** For everything that follows a write. */
    public static function check(callable $work): mixed
    {
        self::$hasStarted = true;
        try {
            return $work();
        } catch (\Throwable $e) {
            Log::failure($e);
            throw new ApiError('INTERNAL_ERROR', array(), null, 'unknown');
        }
    }
}

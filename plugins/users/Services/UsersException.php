<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Users\Services;

use RuntimeException;

/**
 * Account-store failure with a machine-readable code.
 *
 * Validation and conflict failures are expected operator input problems, so
 * they carry one of the public codes consumers can branch on; unexpected
 * database failures bubble up as plain exceptions instead.
 */
final class UsersException extends RuntimeException
{
    public const INVALID_USERNAME = 'invalid_username';
    public const INVALID_EMAIL = 'invalid_email';
    public const INVALID_INPUT = 'invalid_input';
    public const DUPLICATE_USERNAME = 'duplicate_username';
    public const DUPLICATE_EMAIL = 'duplicate_email';
    public const NOT_FOUND = 'not_found';
    public const LAST_ADMIN = 'last_admin';

    /** @param string $errorCode one of the public constants declared above */
    public function __construct(private readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}

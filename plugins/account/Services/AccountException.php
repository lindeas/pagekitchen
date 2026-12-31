<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Account\Services;

/**
 * Account plugin domain exception. Message text is operator-facing; it is
 * never echoed to visitors because registration answers are non-enumerating.
 */
final class AccountException extends \RuntimeException
{
}

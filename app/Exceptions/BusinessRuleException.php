<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A business-rule violation whose message is written in Arabic for staff
 * and is safe to show in the UI as-is.
 *
 * Anything else that goes wrong is treated as an internal error: it is
 * logged, and the user only sees a generic message.
 */
class BusinessRuleException extends RuntimeException {}

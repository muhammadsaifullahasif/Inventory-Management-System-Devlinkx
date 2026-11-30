<?php

namespace App\Exceptions;

use Exception;

/**
 * Thrown when no eBay store can obtain an application (client_credentials) token —
 * no store has credentials configured, or eBay rejected all of them. Retrying
 * cannot succeed until credentials are fixed, so jobs treat this as non-retryable.
 */
class EbayApplicationAuthException extends Exception
{
}

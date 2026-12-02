<?php

namespace App\Exceptions;

use Exception;

/**
 * eBay answered 429: the Browse API quota or rate limit is used up. Retrying straight away cannot
 * succeed, so the comparison job stops and pauses further comparisons for a while.
 */
class EbayRateLimitException extends Exception
{
}

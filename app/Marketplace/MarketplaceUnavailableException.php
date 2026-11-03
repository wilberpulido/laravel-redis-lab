<?php

declare(strict_types=1);

namespace App\Marketplace;

use RuntimeException;

/**
 * Transient failure of the marketplace API: the only error the job retries.
 */
class MarketplaceUnavailableException extends RuntimeException {}

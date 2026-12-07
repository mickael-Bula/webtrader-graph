<?php

declare(strict_types=1);

namespace App\MarketData;

/**
 * Les cotations n'ont pas pu être obtenues auprès du fournisseur.
 */
final class MarketDataException extends \RuntimeException
{
}

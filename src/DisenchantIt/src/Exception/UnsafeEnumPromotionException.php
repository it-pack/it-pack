<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Exception;

use ItPack\DisenchantIt\Contract\DisenchantItExceptionInterface;
use RuntimeException;

final class UnsafeEnumPromotionException extends RuntimeException implements DisenchantItExceptionInterface
{
}

<?php
declare(strict_types=1);

namespace Stain\Exceptions;

final class TooManyRequestsException extends \RuntimeException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct('Слишком много запросов. Подождите ' . $retryAfter . ' с и попробуйте снова.');
    }
}

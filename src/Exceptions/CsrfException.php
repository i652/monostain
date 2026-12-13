<?php
declare(strict_types=1);

namespace Stain\Exceptions;

final class CsrfException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Запрос отклонён: он пришёл с другого сайта. Обновите страницу и повторите.');
    }
}

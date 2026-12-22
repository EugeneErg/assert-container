<?php

declare(strict_types=1);

namespace EugeneErg\AssertContainer;

use LogicException;
use Psr\Container\NotFoundExceptionInterface;

/** There is no class or interface of the name asked for. */
final class NotFoundException extends LogicException implements NotFoundExceptionInterface
{
    public function __construct(string $id)
    {
        parent::__construct("There is no class {$id}.");
    }
}

<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Directory;

use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\Functions\LowerFunction;
use Doctrine\ORM\Query\SqlOutputWalker;

/** @internal Query-local SQL generation for the bundle's own directory search. */
final class SqliteUnicodeSearchWalker extends SqlOutputWalker
{
    public function walkFunction(FunctionNode $function): string
    {
        if ($function instanceof LowerFunction) {
            return SqliteUnicodeSearch::FUNCTION_NAME.'('.$this->walkSimpleArithmeticExpression($function->stringPrimary).')';
        }

        return parent::walkFunction($function);
    }
}

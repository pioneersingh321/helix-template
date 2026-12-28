<?php

namespace Helix\Template\Compiler\Passes;

use Helix\Template\Compiler\AST\ASTNode;

/**
 * OptimizationPassInterface
 *
 * Interface for AST optimization passes.
 */
interface OptimizationPassInterface
{
    public function optimize(ASTNode $node): ASTNode;
}

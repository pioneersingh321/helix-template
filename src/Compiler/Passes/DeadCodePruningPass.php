<?php

namespace Helix\Template\Compiler\Passes;

use Helix\Template\Compiler\AST\ASTNode;
use Helix\Template\Compiler\AST\DirectiveNode;

/**
 * DeadCodePruningPass
 *
 * Removes unreachable nodes following exit/control directives (break, continue).
 */
class DeadCodePruningPass implements OptimizationPassInterface
{
    public function optimize(ASTNode $node): ASTNode
    {
        if (empty($node->children)) {
            return $node;
        }

        $optimized = [];
        $pruneRemaining = false;

        foreach ($node->children as $child) {
            if ($pruneRemaining) {
                continue;
            }

            $child = $this->optimize($child);
            $optimized[] = $child;

            if ($child instanceof DirectiveNode) {
                if (in_array($child->name, ['break', 'continue'], true) && $child->expression === null) {
                    $pruneRemaining = true;
                }
            }
        }

        $node->children = $optimized;
        return $node;
    }
}

<?php

namespace Helix\Template\Compiler\Passes;

use Helix\Template\Compiler\AST\ASTNode;
use Helix\Template\Compiler\AST\DirectiveNode;

/**
 * ConstantFoldingPass
 *
 * Inlines children for statically true @if directives and prunes statically false ones.
 */
class ConstantFoldingPass implements OptimizationPassInterface
{
    public function optimize(ASTNode $node): ASTNode
    {
        if (empty($node->children)) {
            return $node;
        }

        $optimized = [];
        foreach ($node->children as $child) {
            $child = $this->optimize($child);

            if ($child instanceof DirectiveNode && $child->name === 'if' && $child->expression !== null) {
                $expr = trim($child->expression);
                if ($expr === 'true' || $expr === '1') {
                    foreach ($child->children as $grandchild) {
                        $optimized[] = $grandchild;
                    }
                    continue;
                } elseif ($expr === 'false' || $expr === '0' || $expr === 'null') {
                    continue;
                }
            }

            $optimized[] = $child;
        }

        $node->children = $optimized;
        return $node;
    }
}

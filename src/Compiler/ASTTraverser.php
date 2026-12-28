<?php

namespace Helix\Template\Compiler;

use Helix\Template\Compiler\AST\ASTNode;
use Helix\Template\Compiler\AST\NodeVisitor;

/**
 * ASTTraverser
 *
 * Traverses the AST tree and triggers enter/leave and visit callbacks on visitors.
 */
class ASTTraverser
{
    /** @var array<NodeVisitor> */
    private array $visitors = [];

    public function addVisitor(NodeVisitor $visitor): void
    {
        $this->visitors[] = $visitor;
    }

    public function traverse(ASTNode $node): void
    {
        foreach ($this->visitors as $visitor) {
            if (method_exists($visitor, 'beforeTraverse')) {
                $visitor->beforeTraverse($node);
            }
        }

        $this->traverseNode($node);

        foreach ($this->visitors as $visitor) {
            if (method_exists($visitor, 'afterTraverse')) {
                $visitor->afterTraverse($node);
            }
        }
    }

    private function traverseNode(ASTNode $node): void
    {
        foreach ($this->visitors as $visitor) {
            if (method_exists($visitor, 'enterNode')) {
                $visitor->enterNode($node);
            }
            $node->accept($visitor);
        }

        foreach ($node->children as $child) {
            $this->traverseNode($child);
        }

        foreach ($this->visitors as $visitor) {
            if (method_exists($visitor, 'leaveNode')) {
                $visitor->leaveNode($node);
            }
        }
    }
}

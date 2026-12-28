<?php

namespace Helix\Template\Compiler\Rules;

use Helix\Template\Compiler\AST\StackNode;

/**
 * StackRule
 *
 * Semantic check that gathers pushes and rendering stack declarations.
 */
class StackRule extends AbstractSemanticRule
{
    private array $pushedStacks = [];
    private array $declaredStacks = [];

    public function visitStack(StackNode $node)
    {
        if (in_array($node->type, ['push', 'prepend', 'pushonce'], true) && $node->expression !== null) {
            if (preg_match('/^\s*[\'"]([^\'"]+)[\'"]/', $node->expression, $m)) {
                $this->pushedStacks[] = [
                    'name' => $m[1],
                    'line' => $node->line,
                    'column' => $node->column
                ];
            }
        } elseif ($node->type === 'stack' && $node->expression !== null) {
            if (preg_match('/^\s*[\'"]([^\'"]+)[\'"]/', $node->expression, $m)) {
                $this->declaredStacks[] = $m[1];
            }
        }
    }

    public function getPushedStacks(): array
    {
        return $this->pushedStacks;
    }

    public function getDeclaredStacks(): array
    {
        return $this->declaredStacks;
    }
}

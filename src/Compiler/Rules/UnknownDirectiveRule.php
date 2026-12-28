<?php

namespace Helix\Template\Compiler\Rules;

use Helix\Template\Compiler\AST\DirectiveNode;

use Helix\Template\Compiler\DirectiveRegistry;

/**
 * UnknownDirectiveRule
 *
 * Warning rule flagging directives that are not standard built-ins nor custom-registered.
 */
class UnknownDirectiveRule extends AbstractSemanticRule
{
    private DirectiveRegistry $registry;

    public function __construct(string $currentPath, DirectiveRegistry $registry)
    {
        parent::__construct($currentPath);
        $this->registry = $registry;
    }

    public function visitDirective(DirectiveNode $node)
    {
        $name = $node->name;
        if (!$this->registry->has($name)) {
            if (!str_starts_with($name, 'x-') && !str_starts_with($name, 'slot:')) {
                $this->warnings[] = [
                    'message' => "Unknown directive '@{$name}'",
                    'line' => $node->line,
                    'column' => $node->column,
                ];
            }
        }
    }
}

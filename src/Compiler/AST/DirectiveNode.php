<?php

namespace Helix\Template\Compiler\AST;

class DirectiveNode extends ASTNode
{
    public function __construct(
        public string $name,
        public ?string $expression,
        int $line,
        int $column,
        int $offset = 0,
        int $length = 0
    ) {
        parent::__construct($line, $column, $offset, $length);
    }

    public function accept(NodeVisitor $visitor)
    {
        return $visitor->visitDirective($this);
    }
}

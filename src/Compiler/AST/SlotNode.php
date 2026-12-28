<?php

namespace Helix\Template\Compiler\AST;

class SlotNode extends ASTNode
{
    public function __construct(
        public string $name,
        public ?string $expression,
        int $line,
        int $column,
        int $offset = 0,
        int $length = 0,
        public bool $selfClosing = false
    ) {
        parent::__construct($line, $column, $offset, $length);
    }

    public function accept(NodeVisitor $visitor)
    {
        return $visitor->visitSlot($this);
    }
}

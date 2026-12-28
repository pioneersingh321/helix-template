<?php

namespace Helix\Template\Compiler\AST;

class RootNode extends ASTNode
{
    public function __construct()
    {
        parent::__construct(1, 1);
    }

    public function accept(NodeVisitor $visitor)
    {
        return $visitor->visitRoot($this);
    }
}

<?php

namespace Helix\Template\Compiler\AST;

/**
 * ASTNode
 *
 * Base Abstract Syntax Tree Node class.
 */
abstract class ASTNode
{
    /** @var array<ASTNode> */
    public array $children = [];
    public ?ASTNode $parent = null;
    public array $attributes = [];

    public function __construct(
        public int $line,
        public int $column,
        public int $offset = 0,
        public int $length = 0
    ) {}

    abstract public function accept(NodeVisitor $visitor);

    public function addChild(ASTNode $node): void
    {
        $node->parent = $this;
        $this->children[] = $node;
    }

    public function getChildren(): array
    {
        return $this->children;
    }

    public function getLine(): int
    {
        return $this->line;
    }
}

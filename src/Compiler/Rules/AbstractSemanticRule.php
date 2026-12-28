<?php

namespace Helix\Template\Compiler\Rules;

use Helix\Template\Compiler\AST\AbstractNodeVisitor;

/**
 * AbstractSemanticRule
 *
 * Base class for semantic rules implementing default traversal hooks and collection arrays.
 */
abstract class AbstractSemanticRule extends AbstractNodeVisitor implements SemanticRuleInterface
{
    protected string $currentPath;
    protected array $errors = [];
    protected array $warnings = [];

    public function __construct(string $currentPath)
    {
        $this->currentPath = $currentPath;
    }

    public function getErrors(): array
    {
        return $this->errors;
    }

    public function getWarnings(): array
    {
        return $this->warnings;
    }
}

<?php

namespace Helix\Template\Compiler\Rules;

use Helix\Template\Compiler\AST\NodeVisitor;

/**
 * SemanticRuleInterface
 *
 * Interface for standalone static analysis validation rules.
 */
interface SemanticRuleInterface extends NodeVisitor
{
    public function getErrors(): array;
    public function getWarnings(): array;
}

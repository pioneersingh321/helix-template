<?php

namespace Helix\Template\Compiler\Rules;

use Helix\Template\Compiler\AST\SectionNode;

/**
 * DuplicateSectionRule
 *
 * Warning rule checking for duplicate section declarations inside the same template.
 */
class DuplicateSectionRule extends AbstractSemanticRule
{
    private array $sectionsDeclared = [];

    public function visitSection(SectionNode $node)
    {
        if ($node->type === 'section' && $node->expression !== null) {
            $sectionName = trim($node->expression, "'\"");
            if (in_array($sectionName, $this->sectionsDeclared, true)) {
                $this->warnings[] = [
                    'message' => "Duplicate section '{$sectionName}' declared",
                    'line' => $node->line,
                    'column' => $node->column,
                ];
            } else {
                $this->sectionsDeclared[] = $sectionName;
            }
        }
    }
}

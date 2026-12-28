<?php

namespace Helix\Template\Compiler\Passes;

use Helix\Template\Compiler\AST\ASTNode;
use Helix\Template\Compiler\AST\HtmlNode;

/**
 * HtmlMergePass
 *
 * Consolidation pass that merges contiguous HtmlNode elements.
 */
class HtmlMergePass implements OptimizationPassInterface
{
    public function optimize(ASTNode $node): ASTNode
    {
        if (empty($node->children)) {
            return $node;
        }

        foreach ($node->children as $child) {
            $this->optimize($child);
        }

        $consolidated = [];
        $currentHtmlNode = null;

        foreach ($node->children as $childNode) {
            if ($childNode instanceof HtmlNode) {
                if ($currentHtmlNode === null) {
                    $currentHtmlNode = $childNode;
                } else {
                    $currentHtmlNode->content .= $childNode->content;
                }
            } else {
                if ($currentHtmlNode !== null) {
                    $consolidated[] = $currentHtmlNode;
                    $currentHtmlNode = null;
                }
                $consolidated[] = $childNode;
            }
        }

        if ($currentHtmlNode !== null) {
            $consolidated[] = $currentHtmlNode;
        }

        $node->children = $consolidated;
        return $node;
    }
}

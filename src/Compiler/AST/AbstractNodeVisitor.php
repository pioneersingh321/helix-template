<?php

namespace Helix\Template\Compiler\AST;

/**
 * AbstractNodeVisitor
 *
 * Base class for AST visitors with default no-op implementations.
 */
abstract class AbstractNodeVisitor implements NodeVisitor
{
    public function beforeTraverse(ASTNode $node) {}
    public function enterNode(ASTNode $node) {}
    public function leaveNode(ASTNode $node) {}
    public function afterTraverse(ASTNode $node) {}

    public function visitRoot(RootNode $node) {}
    public function visitHtml(HtmlNode $node) {}
    public function visitEcho(EchoNode $node) {}
    public function visitDirective(DirectiveNode $node) {}
    public function visitComponent(ComponentNode $node) {}
    public function visitSlot(SlotNode $node) {}
    public function visitInclude(IncludeNode $node) {}
    public function visitLayout(LayoutNode $node) {}
    public function visitSection(SectionNode $node) {}
    public function visitStack(StackNode $node) {}
    public function visitPhp(PhpNode $node) {}
    public function visitComment(CommentNode $node) {}
    public function visitVerbatim(VerbatimNode $node) {}
}

<?php

namespace Helix\Template\Compiler;

use Helix\Template\Compiler\AST\ASTNode;
use Helix\Template\Compiler\AST\RootNode;
use Helix\Template\Compiler\AST\HtmlNode;
use Helix\Template\Compiler\AST\EchoNode;
use Helix\Template\Compiler\AST\DirectiveNode;
use Helix\Template\Compiler\AST\ComponentNode;
use Helix\Template\Compiler\AST\SlotNode;
use Helix\Template\Compiler\AST\IncludeNode;
use Helix\Template\Compiler\AST\LayoutNode;
use Helix\Template\Compiler\AST\SectionNode;
use Helix\Template\Compiler\AST\StackNode;
use Helix\Template\Compiler\AST\PhpNode;
use Helix\Template\Compiler\AST\VerbatimNode;
use Helix\Template\Compiler\AST\CommentNode;
use Helix\Template\Exceptions\ParserException;

/**
 * Parser
 *
 * Parses Token stream into an AST with error recovery and typed node categories.
 */
class Parser
{
    private DirectiveRegistry $registry;
    private string $currentPath = '';

    private array $openTags = [
        'if' => ['endif'],
        'unless' => ['endunless'],
        'isset' => ['endisset'],
        'auth' => ['endauth'],
        'guest' => ['endguest'],
        'can' => ['endcan'],
        'cannot' => ['endcannot'],
        'production' => ['endproduction'],
        'env' => ['endenv'],
        'error' => ['enderror'],
        'once' => ['endonce'],
        'section' => ['endsection', 'stop', 'overwrite', 'show'],
        'push' => ['endpush'],
        'prepend' => ['endprepend'],
        'pushonce' => ['endpushonce'],
        'foreach' => ['endforeach'],
        'forelse' => ['endforelse'],
        'for' => ['endfor'],
        'while' => ['endwhile'],
        'switch' => ['endswitch'],
        'component' => ['endcomponent'],
        'slot' => ['endslot'],
        'fragment' => ['endfragment'],
        'session' => ['endsession'],
        'flash' => ['endflash'],
    ];

    /**
     * Block directives added after the original set. A user-registered custom
     * directive with the same name keeps its old (non-block) behaviour.
     */
    private const OVERRIDABLE_BLOCKS = ['fragment', 'session', 'flash'];

    private array $closeTags = [];

    public array $warnings = [];
    public array $errors = [];

    public function __construct(?DirectiveRegistry $registry = null, string $currentPath = '')
    {
        $this->registry = $registry ?? new DirectiveRegistry();
        $this->currentPath = $currentPath;

        foreach ($this->openTags as $open => $closes) {
            foreach ($closes as $close) {
                $this->closeTags[$close] = $open;
            }
        }
    }

    /**
     * Parse tokens into an AST.
     */
    public function parse(array $tokens): RootNode
    {
        $root = new RootNode();
        $containerStack = [$root];
        $openDirectiveStack = [];
        $openComponentStack = [];
        $sectionsDeclared = [];
        $this->errors = [];

        foreach ($tokens as $token) {
            $currentContainer = end($containerStack);

            switch ($token->type) {
                case TokenType::HTML:
                    $currentContainer->addChild(new HtmlNode($token->value, $token->line, $token->column, $token->offset, strlen($token->value)));
                    break;

                case TokenType::COMMENT:
                    $currentContainer->addChild(new CommentNode($token->value, $token->line, $token->column, $token->offset, strlen($token->value)));
                    break;

                case TokenType::VERBATIM:
                    $currentContainer->addChild(new VerbatimNode($token->value, $token->line, $token->column, $token->offset, strlen($token->value)));
                    break;

                case TokenType::PHP_BLOCK:
                    $currentContainer->addChild(new PhpNode($token->value, $token->line, $token->column, $token->offset, strlen($token->value)));
                    break;

                case TokenType::ECHO_RAW:
                    $currentContainer->addChild(new EchoNode($token->value, false, $token->line, $token->column, $token->offset, strlen($token->value)));
                    break;

                case TokenType::ECHO_ESCAPED:
                    $currentContainer->addChild(new EchoNode($token->value, true, $token->line, $token->column, $token->offset, strlen($token->value)));
                    break;

                case TokenType::COMPONENT_OPEN:
                    $compName = $token->componentName;
                    $compAttrs = $token->componentAttributes;

                    if ($compName === 'slot' || str_starts_with($compName, 'slot:')) {
                        $node = new SlotNode($compName, $compAttrs, $token->line, $token->column, $token->offset, strlen($token->value), false);
                    } else {
                        $node = new ComponentNode($compName, $compAttrs, $token->line, $token->column, $token->offset, strlen($token->value), false);
                    }

                    $currentContainer->addChild($node);
                    $containerStack[] = $node;
                    $openComponentStack[] = ['tag' => $compName, 'line' => $token->line, 'column' => $token->column];
                    break;

                case TokenType::COMPONENT_SELF_CLOSING:
                    $compName = $token->componentName;
                    $compAttrs = $token->componentAttributes;

                    if ($compName === 'slot' || str_starts_with($compName, 'slot:')) {
                        $node = new SlotNode($compName, $compAttrs, $token->line, $token->column, $token->offset, strlen($token->value), true);
                    } else {
                        $node = new ComponentNode($compName, $compAttrs, $token->line, $token->column, $token->offset, strlen($token->value), true);
                    }

                    $currentContainer->addChild($node);
                    break;

                case TokenType::COMPONENT_CLOSE:
                    $compName = $token->componentName;

                    if (empty($openComponentStack)) {
                        $this->errors[] = new ParserException(
                            "Unmatched closing component tag '</x-{$compName}>'",
                            $this->currentPath,
                            $token->line,
                            $token->column
                        );
                        break;
                    }

                    $lastOpen = array_pop($openComponentStack);
                    if ($lastOpen['tag'] !== $compName) {
                        $this->errors[] = new ParserException(
                            "Mismatched closing component tag '</x-{$compName}>', expected '</x-{$lastOpen['tag']}>' (opened on line {$lastOpen['line']})",
                            $this->currentPath,
                            $token->line,
                            $token->column
                        );
                        array_pop($containerStack);
                    } else {
                        array_pop($containerStack);
                    }
                    break;

                case TokenType::DIRECTIVE:
                    $name = $token->directiveName;
                    $expr = $token->expression;

                    // A. Check for unknown directives
                    if (!$this->registry->has($name)) {
                        if (!str_starts_with($name, 'x-') && !str_starts_with($name, 'slot:')) {
                            $this->warnings[] = [
                                'message' => "Unknown directive '@{$name}'",
                                'line' => $token->line,
                                'column' => $token->column,
                            ];
                        }
                    }

                    // B. Check for duplicate sections
                    if ($name === 'section' && $expr !== null) {
                        $firstArg = str_contains($expr, ',') ? trim(explode(',', $expr, 2)[0]) : $expr;
                        $sectionName = trim($firstArg, "'\"");
                        if (in_array($sectionName, $sectionsDeclared, true)) {
                            $this->warnings[] = [
                                'message' => "Duplicate section '{$sectionName}' declared",
                                'line' => $token->line,
                                'column' => $token->column,
                            ];
                        } else {
                            $sectionsDeclared[] = $sectionName;
                        }
                    }

                    // C. Handle Block balancing with error recovery
                    $isInlineSection = ($name === 'section' && $expr !== null && str_contains($expr, ','));

                    $isCustomOverride = in_array($name, self::OVERRIDABLE_BLOCKS, true)
                        && $this->registry->getHandler($name) !== null;

                    if (isset($this->openTags[$name]) && ! $isInlineSection && ! $isCustomOverride) {
                        $node = $this->createNodeForDirective($name, $expr, $token->line, $token->column, $token->offset, strlen($token->value));
                        $currentContainer->addChild($node);
                        $containerStack[] = $node;
                        $openDirectiveStack[] = ['tag' => $name, 'line' => $token->line, 'column' => $token->column];
                    } elseif (isset($this->closeTags[$name])) {
                        if (empty($openDirectiveStack)) {
                            $this->errors[] = new ParserException(
                                "Unmatched closing directive '@{$name}'",
                                $this->currentPath,
                                $token->line,
                                $token->column
                            );
                            break;
                        }

                        $expectedOpen = $this->closeTags[$name];
                        $lastOpen = array_pop($openDirectiveStack);

                        if ($lastOpen['tag'] !== $expectedOpen) {
                            $this->errors[] = new ParserException(
                                "Mismatched closing directive '@{$name}', expected closing for '@{$lastOpen['tag']}' (opened on line {$lastOpen['line']})",
                                $this->currentPath,
                                $token->line,
                                $token->column
                            );
                            array_pop($containerStack);
                        } else {
                            array_pop($containerStack);
                        }
                    } else {
                        // Standalone directive
                        $currentContainer->addChild($this->createNodeForDirective($name, $expr, $token->line, $token->column, $token->offset, strlen($token->value)));
                    }
                    break;
            }
        }

        // Collect remaining unclosed block directive errors at the end
        while (!empty($openDirectiveStack)) {
            $unclosed = array_pop($openDirectiveStack);
            $this->errors[] = new ParserException(
                "Unclosed directive '@{$unclosed['tag']}'",
                $this->currentPath,
                $unclosed['line'],
                $unclosed['column']
            );
        }

        // Collect remaining unclosed component errors at the end
        while (!empty($openComponentStack)) {
            $unclosed = array_pop($openComponentStack);
            $this->errors[] = new ParserException(
                "Unclosed component tag '<x-{$unclosed['tag']}>'",
                $this->currentPath,
                $unclosed['line'],
                $unclosed['column']
            );
        }

        return $root;
    }

    private function createNodeForDirective(string $name, ?string $expr, int $line, int $column, int $offset, int $length): ASTNode
    {
        if (in_array($name, ['include', 'includeIf', 'includeWhen', 'includeUnless', 'includeFirst'], true)) {
            return new IncludeNode($name, $expr, $line, $column, $offset, $length);
        }
        if (in_array($name, ['extends', 'yield'], true)) {
            return new LayoutNode($name, $expr, $line, $column, $offset, $length);
        }
        if (in_array($name, ['section', 'endsection', 'stop', 'overwrite', 'show'], true)) {
            return new SectionNode($name, $expr, $line, $column, $offset, $length);
        }
        if (in_array($name, ['push', 'prepend', 'pushonce', 'endpush', 'endprepend', 'endpushonce', 'stack'], true)) {
            return new StackNode($name, $expr, $line, $column, $offset, $length);
        }
        if (in_array($name, ['component', 'endcomponent'], true)) {
            return new ComponentNode($name, $expr, $line, $column, $offset, $length);
        }
        if (in_array($name, ['slot', 'endslot'], true)) {
            return new SlotNode($name, $expr, $line, $column, $offset, $length);
        }
        if (in_array($name, ['php', 'endphp'], true)) {
            return new PhpNode($expr ?? '', $line, $column, $offset, $length);
        }

        return new DirectiveNode($name, $expr, $line, $column, $offset, $length);
    }
}

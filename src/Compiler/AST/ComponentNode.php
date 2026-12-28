<?php

namespace Helix\Template\Compiler\AST;

/**
 * ComponentNode
 *
 * Represents an <x-component-name ...> tag in the AST.
 *
 * Props are stored in two forms:
 *  - $expression: the raw attribute string (legacy, used by CodeGeneratorVisitor as fallback)
 *  - $props:      structured array parsed at parse-time (preferred)
 *
 * Each entry in $props has the shape:
 *   [
 *     'key'     => 'title',
 *     'value'   => 'Hello',
 *     'dynamic' => false,   // true for :key="$expr" bindings
 *   ]
 */
class ComponentNode extends ASTNode
{
    /**
     * Structured prop list parsed at parse time.
     * @var list<array{key: string, value: string, dynamic: bool}>
     */
    public array $props = [];

    public function __construct(
        public string  $name,
        public ?string $expression,
        int            $line,
        int            $column,
        int            $offset = 0,
        int            $length = 0,
        public bool    $selfClosing = false
    ) {
        parent::__construct($line, $column, $offset, $length);

        if ($this->expression !== null) {
            $this->props = self::parseProps($this->expression);
        }
    }

    public function accept(NodeVisitor $visitor)
    {
        return $visitor->visitComponent($this);
    }

    /**
     * Parse raw attribute string into structured props array.
     *
     * @return list<array{key: string, value: string, dynamic: bool}>
     */
    public static function parseProps(string $rawAttrs): array
    {
        preg_match_all(
            '/(?:\s+|^)(:\??[a-zA-Z0-9_-]+|[a-zA-Z0-9_-]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>\/]+)))?/s',
            $rawAttrs,
            $matches,
            PREG_SET_ORDER
        );

        $props = [];

        foreach ($matches as $match) {
            $key = $match[1];

            $value = null;
            if (isset($match[2]) && $match[2] !== '') {
                $value = $match[2];
            } elseif (isset($match[3]) && $match[3] !== '') {
                $value = $match[3];
            } elseif (isset($match[4]) && $match[4] !== '') {
                $value = $match[4];
            }

            $isDynamic = str_starts_with($key, ':');
            $cleanKey  = $isDynamic ? ltrim($key, ':') : $key;

            if ($value === null) {
                $props[] = [
                    'key'     => $cleanKey,
                    'value'   => 'true',
                    'dynamic' => $isDynamic,
                ];
            } else {
                if ($isDynamic) {
                    $value = rtrim(trim($value), ';');
                }
                $props[] = [
                    'key'     => $cleanKey,
                    'value'   => $value,
                    'dynamic' => $isDynamic,
                ];
            }
        }

        return $props;
    }
}

<?php

namespace Helix\Template\Engines\Blade\Components;

/**
 * ComponentMetadata
 *
 * Runtime-extracted metadata for a component.
 * Contains introspected information about props, slots, and attributes
 * to enable IDE tooling, linting, and autocomplete support.
 */
class ComponentMetadata
{
    /**
     * @param string           $name            Component short name (e.g. "alert")
     * @param string           $namespace        PHP namespace of the class, or 'anonymous' for view components
     * @param string           $view             Resolved view template path
     * @param string[]         $props            Simple list of prop names (for fast lookup)
     * @param PropDefinition[] $propDefinitions  Fully typed prop definitions keyed by prop name
     * @param string[]         $slots            Known slot names
     * @param string[]         $attributes       Passthrough HTML attributes accepted by the component
     * @param bool             $acceptsAttributes Whether the component passes through extra attributes
     */
    public function __construct(
        public readonly string $name,
        public readonly string $namespace,
        public readonly string $view,
        public readonly array  $props,
        public readonly array  $propDefinitions,
        public readonly array  $slots,
        public readonly array  $attributes,
        public readonly bool   $acceptsAttributes = false,
    ) {}

    /**
     * Build metadata for a class-based component using reflection.
     */
    public static function fromClass(string $name, string $className): self
    {
        if (! class_exists($className)) {
            return new self(
                name:            $name,
                namespace:       '',
                view:            '',
                props:           [],
                propDefinitions: [],
                slots:           [],
                attributes:      [],
            );
        }

        $ref             = new \ReflectionClass($className);
        $propNames       = [];
        $propDefinitions = [];
        $slots           = [];

        // ── Constructor parameters → prop definitions ─────────────────────
        $constructor = $ref->getConstructor();
        if ($constructor !== null) {
            foreach ($constructor->getParameters() as $param) {
                $def = PropDefinition::fromReflectionParameter($param);
                $propNames[]                = $def->name;
                $propDefinitions[$def->name] = $def;
            }
        }

        // ── Public non-static properties → prop definitions ───────────────
        foreach ($ref->getProperties(\ReflectionProperty::IS_PUBLIC) as $prop) {
            if ($prop->isStatic()) {
                continue;
            }
            if (! isset($propDefinitions[$prop->getName()])) {
                $def = PropDefinition::fromReflectionProperty($prop);
                $propNames[]                = $def->name;
                $propDefinitions[$def->name] = $def;
            }
        }

        // ── render() parameters → additional prop definitions ─────────────
        if ($ref->hasMethod('render')) {
            foreach ($ref->getMethod('render')->getParameters() as $param) {
                if (! isset($propDefinitions[$param->getName()])) {
                    $def = PropDefinition::fromReflectionParameter($param);
                    $propNames[]                = $def->name;
                    $propDefinitions[$def->name] = $def;
                }
            }
        }

        // ── Slots introspection ──────────────────────────────────────────
        // 1. PHP 8 Attributes: #[Slot('header')], #[Slots(['header', 'footer'])], #[AllowedSlots(['header', 'footer'])]
        foreach ($ref->getAttributes() as $attr) {
            $attrName = $attr->getName();
            $shortName = substr($attrName, strrpos($attrName, '\\') === false ? 0 : strrpos($attrName, '\\') + 1);
            if (in_array($shortName, ['Slot', 'Slots', 'AllowedSlots'], true)) {
                $args = $attr->getArguments();
                foreach ($args as $arg) {
                    if (is_array($arg)) {
                        foreach ($arg as $s) {
                            if (is_string($s) && $s !== '') $slots[] = $s;
                        }
                    } elseif (is_string($arg) && $arg !== '') {
                        $slots[] = $arg;
                    }
                }
            }
        }

        // 2. Class static or instance property $slots / $allowedSlots
        if ($ref->hasProperty('slots')) {
            $slotsProp = $ref->getProperty('slots');
            $slotsProp->setAccessible(true);
            if ($slotsProp->isStatic()) {
                $val = $slotsProp->getValue();
            } elseif ($slotsProp->hasDefaultValue()) {
                $val = $slotsProp->getDefaultValue();
            } else {
                $val = null;
            }
            if (is_array($val)) {
                foreach ($val as $s) {
                    if (is_string($s) && $s !== '') $slots[] = $s;
                }
            }
        } elseif ($ref->hasProperty('allowedSlots')) {
            $slotsProp = $ref->getProperty('allowedSlots');
            $slotsProp->setAccessible(true);
            if ($slotsProp->isStatic()) {
                $val = $slotsProp->getValue();
            } elseif ($slotsProp->hasDefaultValue()) {
                $val = $slotsProp->getDefaultValue();
            } else {
                $val = null;
            }
            if (is_array($val)) {
                foreach ($val as $s) {
                    if (is_string($s) && $s !== '') $slots[] = $s;
                }
            }
        }

        // 3. Class method slots() or allowedSlots()
        if ($ref->hasMethod('slots') && $ref->getMethod('slots')->getNumberOfRequiredParameters() === 0) {
            try {
                $method = $ref->getMethod('slots');
                $val = $method->isStatic()
                    ? $method->invoke(null)
                    : ($ref->isInstantiable() ? $method->invoke($ref->newInstanceWithoutConstructor()) : null);
                if (is_array($val)) {
                    foreach ($val as $s) {
                        if (is_string($s) && $s !== '') $slots[] = $s;
                    }
                }
            } catch (\Throwable) {}
        } elseif ($ref->hasMethod('allowedSlots') && $ref->getMethod('allowedSlots')->getNumberOfRequiredParameters() === 0) {
            try {
                $method = $ref->getMethod('allowedSlots');
                $val = $method->isStatic()
                    ? $method->invoke(null)
                    : ($ref->isInstantiable() ? $method->invoke($ref->newInstanceWithoutConstructor()) : null);
                if (is_array($val)) {
                    foreach ($val as $s) {
                        if (is_string($s) && $s !== '') $slots[] = $s;
                    }
                }
            } catch (\Throwable) {}
        }

        // 4. Class docblock @slot annotations
        $docComment = $ref->getDocComment();
        if ($docComment) {
            if (preg_match_all('/@slot\s+([a-zA-Z0-9_-]+)/', $docComment, $matches)) {
                foreach ($matches[1] as $s) {
                    if ($s !== '') $slots[] = $s;
                }
            }
        }

        $slots = array_values(array_unique($slots));

        // ── $view property default ─────────────────────────────────────────
        $view = '';
        if ($ref->hasProperty('view')) {
            $viewProp = $ref->getProperty('view');
            $viewProp->setAccessible(true);
            if ($viewProp->hasDefaultValue()) {
                $view = (string) $viewProp->getDefaultValue();
            }
        }

        // ── Does the component accept passthrough attributes? ─────────────
        // True if it has a public $attributes property or uses it in view
        $acceptsAttributes = $ref->hasProperty('attributes') &&
            $ref->getProperty('attributes')->isPublic();

        return new self(
            name:            $name,
            namespace:       $ref->getNamespaceName(),
            view:            $view,
            props:           $propNames,
            propDefinitions: $propDefinitions,
            slots:           $slots,
            attributes:      [],
            acceptsAttributes: $acceptsAttributes,
        );
    }

    /**
     * Build metadata for an anonymous view component.
     */
    public static function fromView(string $name, string $viewPath, ?string $content = null): self
    {
        $propNames       = [];
        $propDefinitions = [];
        $slots           = [];

        if ($content !== null && $content !== '') {
            // 1. Explicit @slots directive via bracket-depth scanner
            $slotsPayload = self::extractDirectivePayload($content, 'slots');
            if ($slotsPayload !== null) {
                $parsedSlots = self::parseBracketedItems($slotsPayload);
                foreach ($parsedSlots as $item) {
                    $sName = $item['key'];
                    if ($sName !== '') {
                        $slots[] = $sName;
                    }
                }
            }

            // 2. Props declared via @props directive via bracket-depth scanner
            $propsPayload = self::extractDirectivePayload($content, 'props');
            if ($propsPayload !== null) {
                $parsedProps = self::parseBracketedItems($propsPayload);
                foreach ($parsedProps as $item) {
                    $pName = $item['key'];
                    if ($pName === 'slots' && $item['hasDefault']) {
                        // Support @props(['slots' => ['header', 'footer']])
                        $subSlots = self::parseBracketedItems($item['value'] ?? '');
                        foreach ($subSlots as $sub) {
                            if ($sub['key'] !== '') {
                                $slots[] = $sub['key'];
                            }
                        }
                        continue;
                    }
                    $propNames[] = $pName;
                    $propDefinitions[$pName] = new PropDefinition(
                        name:     $pName,
                        type:     'mixed',
                        required: ! $item['hasDefault'],
                        default:  $item['hasDefault'] ? $item['value'] : null,
                        nullable: true
                    );
                }
            }

            // 3. Introspect explicit slot bag usage if no explicit @slots declared
            if (empty($slots)) {
                // $slots->has('header') or $slots->get('header')
                if (preg_match_all('/\$slots\s*->\s*(?:has|get)\s*\(\s*[\'"]([a-zA-Z0-9_-]+)[\'"]\s*\)/', $content, $sm)) {
                    foreach ($sm[1] as $s) {
                        if ($s !== '') $slots[] = $s;
                    }
                }
                // $slots->header
                if (preg_match_all('/\$slots\s*->\s*([a-zA-Z0-9_]+)/', $content, $sm)) {
                    $reserved = ['has', 'get', 'all', 'isEmpty', 'isNotEmpty', 'slot'];
                    foreach ($sm[1] as $prop) {
                        if (! in_array($prop, $reserved, true)) {
                            $slots[] = $prop;
                        }
                    }
                }
                // $slotBag->get('header') or $slotBag->has('header')
                if (preg_match_all('/\$slotBag\s*->\s*(?:has|get)\s*\(\s*[\'"]([a-zA-Z0-9_-]+)[\'"]\s*\)/', $content, $sm)) {
                    foreach ($sm[1] as $s) {
                        if ($s !== '') $slots[] = $s;
                    }
                }
            }
        }

        $slots = array_values(array_unique($slots));

        return new self(
            name:            $name,
            namespace:       'anonymous',
            view:            $viewPath,
            props:           $propNames,
            propDefinitions: $propDefinitions,
            slots:           $slots,
            attributes:      [],
            acceptsAttributes: true,
        );
    }

    /**
     * Extract balanced directive parenthesis payload, e.g. @props(...) or @slots(...).
     */
    public static function extractDirectivePayload(string $content, string $directive): ?string
    {
        if (! preg_match('/@' . preg_quote($directive, '/') . '\s*\(/s', $content, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        $startIndex = $match[0][1] + strlen($match[0][0]);
        $length     = strlen($content);
        $parenDepth = 1;
        $inSingle   = false;
        $inDouble   = false;
        $escape     = false;

        for ($i = $startIndex; $i < $length; $i++) {
            $char = $content[$i];

            if ($escape) {
                $escape = false;
                continue;
            }

            if ($char === '\\') {
                $escape = true;
                continue;
            }

            if ($char === "'" && ! $inDouble) {
                $inSingle = ! $inSingle;
                continue;
            }

            if ($char === '"' && ! $inSingle) {
                $inDouble = ! $inDouble;
                continue;
            }

            if (! $inSingle && ! $inDouble) {
                if ($char === '(') {
                    $parenDepth++;
                } elseif ($char === ')') {
                    $parenDepth--;
                    if ($parenDepth === 0) {
                        return substr($content, $startIndex, $i - $startIndex);
                    }
                }
            }
        }

        return null;
    }

    /**
     * Parse items from a bracketed/parenthesized list payload with nested bracket tracking.
     *
     * @return list<array{key: string, value: ?string, hasDefault: bool}>
     */
    public static function parseBracketedItems(string $payload): array
    {
        $trimmed = trim($payload);
        if (str_starts_with($trimmed, '[') && str_ends_with($trimmed, ']')) {
            $trimmed = substr($trimmed, 1, -1);
        }

        $items       = [];
        $length      = strlen($trimmed);
        $current     = '';
        $bracketDepth = 0;
        $parenDepth  = 0;
        $braceDepth  = 0;
        $inSingle    = false;
        $inDouble    = false;
        $escape      = false;

        for ($i = 0; $i < $length; $i++) {
            $char = $trimmed[$i];

            if ($escape) {
                $current .= $char;
                $escape = false;
                continue;
            }

            if ($char === '\\') {
                $current .= $char;
                $escape = true;
                continue;
            }

            if ($char === "'" && ! $inDouble) {
                $inSingle = ! $inSingle;
                $current .= $char;
                continue;
            }

            if ($char === '"' && ! $inSingle) {
                $inDouble = ! $inDouble;
                $current .= $char;
                continue;
            }

            if (! $inSingle && ! $inDouble) {
                if ($char === '[') $bracketDepth++;
                elseif ($char === ']') $bracketDepth--;
                elseif ($char === '(') $parenDepth++;
                elseif ($char === ')') $parenDepth--;
                elseif ($char === '{') $braceDepth++;
                elseif ($char === '}') $braceDepth--;
                elseif ($char === ',' && $bracketDepth === 0 && $parenDepth === 0 && $braceDepth === 0) {
                    $item = trim($current);
                    if ($item !== '') {
                        $items[] = $item;
                    }
                    $current = '';
                    continue;
                }
            }

            $current .= $char;
        }

        $lastItem = trim($current);
        if ($lastItem !== '') {
            $items[] = $lastItem;
        }

        $results = [];
        foreach ($items as $entry) {
            // Find top-level => separator
            $keyPart   = $entry;
            $valPart   = null;
            $hasDefault = false;

            $eLen        = strlen($entry);
            $eBracket    = 0;
            $eParen      = 0;
            $eBrace      = 0;
            $eSingle     = false;
            $eDouble     = false;
            $eEscape     = false;

            for ($j = 0; $j < $eLen - 1; $j++) {
                $ec = $entry[$j];

                if ($eEscape) {
                    $eEscape = false;
                    continue;
                }
                if ($ec === '\\') {
                    $eEscape = true;
                    continue;
                }
                if ($ec === "'" && ! $eDouble) {
                    $eSingle = ! $eSingle;
                    continue;
                }
                if ($ec === '"' && ! $eSingle) {
                    $eDouble = ! $eDouble;
                    continue;
                }

                if (! $eSingle && ! $eDouble) {
                    if ($ec === '[') $eBracket++;
                    elseif ($ec === ']') $eBracket--;
                    elseif ($ec === '(') $eParen++;
                    elseif ($ec === ')') $eParen--;
                    elseif ($ec === '{') $eBrace++;
                    elseif ($ec === '}') $eBrace--;
                    elseif ($ec === '=' && $entry[$j + 1] === '>' && $eBracket === 0 && $eParen === 0 && $eBrace === 0) {
                        $keyPart    = trim(substr($entry, 0, $j));
                        $valPart    = trim(substr($entry, $j + 2));
                        $hasDefault = true;
                        break;
                    }
                }
            }

            $cleanKey = trim($keyPart, " \t\n\r\0\x0B'\"");
            if ($cleanKey !== '') {
                $results[] = [
                    'key'        => $cleanKey,
                    'value'      => $valPart,
                    'hasDefault' => $hasDefault,
                ];
            }
        }

        return $results;
    }

    /**
     * Serialize to a plain array for var_export() persistence.
     */
    public function toArray(): array
    {
        $propDefs = [];
        foreach ($this->propDefinitions as $propName => $def) {
            $propDefs[$propName] = $def->toArray();
        }

        return [
            'name'            => $this->name,
            'namespace'       => $this->namespace,
            'view'            => $this->view,
            'props'           => $this->props,
            'propDefinitions' => $propDefs,
            'slots'           => $this->slots,
            'attributes'      => $this->attributes,
            'acceptsAttributes' => $this->acceptsAttributes,
        ];
    }

    /**
     * Rebuild from a persisted plain array.
     */
    public static function fromArray(string $name, array $data): self
    {
        $propDefinitions = [];
        foreach ($data['propDefinitions'] ?? [] as $propName => $defData) {
            $propDefinitions[$propName] = PropDefinition::fromArray($defData);
        }

        return new self(
            name:            $data['name']       ?? $name,
            namespace:       $data['namespace']   ?? '',
            view:            $data['view']        ?? '',
            props:           $data['props']       ?? [],
            propDefinitions: $propDefinitions,
            slots:           $data['slots']       ?? [],
            attributes:      $data['attributes']  ?? [],
            acceptsAttributes: $data['acceptsAttributes'] ?? false,
        );
    }
}

<?php

namespace Helix\Template\Runtime;

use Helix\Template\Runtime\BladeLoop;

use Helix\Template\Engines\Blade\BladeEngine;

/**
 * BladeContext
 *
 * The `$__blade` runtime object injected into every evaluated template.
 * One instance is shared across the entire render tree (child + layout +
 * all @includes), so sections, stacks, and loop state are always consistent.
 *
 * New in this version:
 *   – hasSection() / sectionMissing()      for @hasSection / @sectionMissing
 *   – can() / cannot()                     for @can / @cannot (via engine callback)
 *   – hasError() / getError()              for @error / @enderror (via engine callback)
 *   – buildClassList() / buildStyleList()  for @class / @style
 *   – inject()                             for @inject (via engine callback)
 */
class BladeContext
{
    // ── Layout ───────────────────────────────────────────────────────────
    private ?string $layout = null;

    // ── Sections ─────────────────────────────────────────────────────────
    /** @var array<string, string> */
    private array $sections = [];
    private string $currentSection = '';
    /** @var list<string> */
    private array $sectionStack = [];

    // ── Stacks ───────────────────────────────────────────────────────────
    /** @var array<string, list<string>> */
    private array $stacks = [];

    // ── Loops ────────────────────────────────────────────────────────────
    /** @var list<array{index: int, count: int, depth: int}> */
    private array $loopStack = [];

    // ── Fragments ────────────────────────────────────────────────────────
    /** @var array<string, string> */
    private array $fragments = [];
    /** @var list<string> */
    private array $fragmentStack = [];

    // ── Component data (for @aware) ──────────────────────────────────────
    /** @var list<array{id: int, data: array<string, mixed>}> */
    private array $componentFrames = [];
    private int $frameSeq = 0;

    // ── @once (static, per-request) ───────────────────────────────────────
    /** @var array<string, true> */
    private static array $onceSeen = [];

    // ─────────────────────────────────────────────────────────────────────

    private readonly string $placeholderSalt;

    public function __construct(private readonly BladeEngine $engine)
    {
        $this->placeholderSalt = bin2hex(random_bytes(8));
    }

    public function getEngine(): BladeEngine
    {
        return $this->engine;
    }

    // ══ Layout ═══════════════════════════════════════════════════════════

    public function extend(string $layout): void
    {
        $this->layout = $layout;
    }

    public function hasLayout(): bool
    {
        return $this->layout !== null;
    }

    /** Returns layout name and resets it to prevent infinite recursion */
    public function consumeLayout(): string
    {
        $layout       = $this->layout ?? '';
        $this->layout = null;
        return $layout;
    }

    // ══ Sections ══════════════════════════════════════════════════════════

    public function startSection(string $name): void
    {
        $this->sectionStack[] = $name;
        $this->currentSection = $name;
    }

    /**
     * @param bool $overwrite  True for @overwrite — force-replaces existing value.
     */
    public function stopSection(string $content, bool $overwrite = false): void
    {
        $section = array_pop($this->sectionStack) ?? $this->currentSection;
        $this->currentSection = end($this->sectionStack) ?: '';

        if ($section !== '') {
            if ($overwrite || ! array_key_exists($section, $this->sections)) {
                $this->sections[$section] = $content;
            } else {
                // A child already defined this section: splice this (parent) content
                // in wherever the child used @parent; otherwise the child's content wins.
                $this->sections[$section] = str_replace(
                    $this->placeholderFor($section),
                    $content,
                    $this->sections[$section]
                );
            }
        }
    }

    /** Output of @parent: a marker replaced when the parent layout defines the same section. */
    public function parentPlaceholder(): string
    {
        $section = end($this->sectionStack);

        return $this->placeholderFor($section === false ? $this->currentSection : $section);
    }

    private function placeholderFor(string $section): string
    {
        return '##parent-placeholder-' . sha1($this->placeholderSalt . $section) . '##';
    }

    /** Called by @show — ends the current section and immediately yields it */
    public function showSection(): string
    {
        $name = end($this->sectionStack) ?: $this->currentSection;
        $this->stopSection((string) ob_get_clean());
        return $this->yieldSection($name);
    }

    public function yieldSection(string $name, string $default = ''): string
    {
        $content = $this->sections[$name] ?? $default;

        // @parent with no parent section to splice in renders nothing
        return str_replace($this->placeholderFor($name), '', $content);
    }

    /** True if the section has been populated (for @hasSection / @sectionMissing) */
    public function hasSection(string $name): bool
    {
        return array_key_exists($name, $this->sections) && $this->sections[$name] !== '';
    }

    // ══ Stacks ════════════════════════════════════════════════════════════

    public function push(string $stack, string $content, bool $prepend = false): void
    {
        if (! isset($this->stacks[$stack])) {
            $this->stacks[$stack] = [];
        }
        $prepend
            ? array_unshift($this->stacks[$stack], $content)
            : ($this->stacks[$stack][] = $content);
    }

    public function renderStack(string $stack): string
    {
        return implode('', $this->stacks[$stack] ?? []);
    }

    // ══ Loops ═════════════════════════════════════════════════════════════

    public function pushLoop(iterable $data): void
    {
        if (is_array($data)) {
            $count = count($data);
        } elseif ($data instanceof \Countable) {
            $count = count($data);
        } else {
            $count = 0;
            foreach ($data as $_) { $count++; }
        }

        $this->loopStack[] = [
            'index' => -1,
            'count' => $count,
            'depth' => count($this->loopStack) + 1,
        ];
    }

    public function tickLoop(): BladeLoop
    {
        $i = count($this->loopStack) - 1;
        $this->loopStack[$i]['index']++;
        return new BladeLoop(
            $this->loopStack[$i]['index'],
            $this->loopStack[$i]['count'],
            $this->loopStack[$i]['depth']
        );
    }

    public function popLoop(): ?BladeLoop
    {
        array_pop($this->loopStack);
        if (empty($this->loopStack)) return null;
        $top = end($this->loopStack);
        return new BladeLoop($top['index'], $top['count'], $top['depth']);
    }

    // ══ Includes ══════════════════════════════════════════════════════════

    /** @param array<string, mixed> $parentData */
    public function includeView(array $parentData, string $view, array $extra = []): string
    {
        $mergedData = array_merge($parentData, $extra);

        foreach ($this->engine->getHooks('beforeInclude') as $hook) {
            $result = $hook($view, $mergedData);
            if (is_array($result)) {
                $mergedData = $result;
            }
        }

        $output = $this->engine->renderWith($view, $mergedData, $this);

        foreach ($this->engine->getHooks('afterInclude') as $hook) {
            $result = $hook($view, $output, $mergedData);
            if (is_string($result)) {
                $output = $result;
            }
        }

        return $output;
    }

    /** @param array<string, mixed> $parentData */
    public function includeViewIf(array $parentData, string $view, array $extra = []): string
    {
        try {
            $this->engine->resolve($view);
        } catch (\Throwable) {
            return '';
        }
        return $this->includeView($parentData, $view, $extra);
    }

    /**
     * @each('view', $items, 'item', 'empty-view')
     *
     * Renders $view once per item with the item exposed as $<iterator> (and the
     * array key as $key). When there are no items, renders $empty as a view, or
     * as literal text when it is prefixed with "raw|".
     *
     * @param array<string, mixed> $parentData
     */
    public function renderEach(array $parentData, string $view, mixed $items, string $iterator, ?string $empty = null): string
    {
        $output = '';
        $count  = 0;

        if (is_iterable($items)) {
            foreach ($items as $key => $value) {
                $count++;
                $output .= $this->includeView($parentData, $view, [$iterator => $value, 'key' => $key]);
            }
        }

        if ($count > 0 || $empty === null || $empty === '') {
            return $output;
        }

        if (str_starts_with($empty, 'raw|')) {
            return substr($empty, 4);
        }

        return $this->includeView($parentData, $empty);
    }

    /**
     * @param array<string, mixed> $parentData
     * @param list<string>         $views
     * @param array<string, mixed> $extra
     */
    public function includeFirst(array $parentData, array $views, array $extra = []): string
    {
        foreach ($views as $view) {
            try {
                $this->engine->resolve($view);
                return $this->includeView($parentData, $view, $extra);
            } catch (\RuntimeException) {
                // try next
            }
        }
        return '';
    }

    // ══ @once ═════════════════════════════════════════════════════════════

    /** Returns true on first call for this key in the current request */
    public function once(string $key): bool
    {
        if (array_key_exists($key, self::$onceSeen)) return false;
        self::$onceSeen[$key] = true;
        return true;
    }

    /** Reset @once state — call between requests in persistent-process runtimes */
    public static function resetOnce(): void
    {
        self::$onceSeen = [];
    }

    // ══ Authorization — @can / @cannot ════════════════════════════════════

    /** Delegates to the canHandler registered on BladeEngine */
    public function can(string $permission): bool
    {
        return $this->engine->resolveCanPermission($permission);
    }

    // ══ Validation errors — @error ═════════════════════════════════════════

    public function hasError(string $field): bool
    {
        return $this->engine->resolveError($field) !== null;
    }

    public function getError(string $field): string
    {
        return $this->engine->resolveError($field) ?? '';
    }

    // ══ HTML helpers — @class / @style ════════════════════════════════════

    /**
     * Build a space-separated class string from a conditional array.
     *
     *   @class(['active' => $isActive, 'text-red' => $hasError, 'p-4'])
     *   →  class="active text-red p-4"  (only truthy keys included)
     *
     * @param array<int|string, mixed> $classes
     */
    public function buildClassList(array $classes): string
    {
        $out = [];
        foreach ($classes as $class => $condition) {
            if (is_int($class)) {
                // Numeric key → always include the value as a class name
                $out[] = (string) $condition;
            } elseif ($condition) {
                $out[] = $class;
            }
        }
        $list = implode(' ', $out);
        return $list !== '' ? 'class="' . $this->escape($list, 'attr') . '"' : '';
    }

    /**
     * Build a semicolon-separated inline-style string from a conditional array.
     *
     *   @style(['color: red' => $hasError, 'font-weight: bold' => true])
     *   →  style="color: red; font-weight: bold"
     *
     * @param array<string, mixed> $styles
     */
    public function buildStyleList(array $styles): string
    {
        $out = [];
        foreach ($styles as $style => $condition) {
            if ($condition) {
                $out[] = rtrim($style, ';');
            }
        }
        $list = implode('; ', $out);
        return $list !== '' ? 'style="' . $this->escape($list, 'attr') . '"' : '';
    }

    // ══ @inject ═══════════════════════════════════════════════════════════

    /**
     * Resolve a class for @inject — delegates to the injectResolver on BladeEngine,
     * falling back to a plain `new $class()`.
     */
    public function inject(string $class, string $varName): object
    {
        return $this->engine->resolveInject($class, $varName);
    }

    // ══ Fragments — @fragment / @endfragment ═══════════════════════════════

    public function startFragment(string $name): void
    {
        $this->fragmentStack[] = $name;
    }

    /** Records the captured content and returns it so normal rendering continues. */
    public function endFragment(string|false $content): string
    {
        $name    = array_pop($this->fragmentStack);
        $content = (string) $content;

        if ($name !== null && $name !== '') {
            $this->fragments[$name] = $content;
        }

        return $content;
    }

    public function hasFragment(string $name): bool
    {
        return array_key_exists($name, $this->fragments);
    }

    public function getFragment(string $name): ?string
    {
        return $this->fragments[$name] ?? null;
    }

    // ══ Session / flash — @session / @flash ════════════════════════════════

    public function hasSession(string $key): bool
    {
        return $this->readSession($key, false) !== null;
    }

    public function session(string $key, mixed $default = null): mixed
    {
        return $this->readSession($key, false) ?? $default;
    }

    public function hasFlash(string $key): bool
    {
        return $this->readSession($key, true) !== null;
    }

    public function flash(string $key, mixed $default = null): mixed
    {
        return $this->readSession($key, true) ?? $default;
    }

    protected function readSession(string $key, bool $flash): mixed
    {
        if (! function_exists('session')) {
            return null;
        }

        try {
            $session = session();

            return $flash ? $session->getFlashdata($key) : $session->get($key);
        } catch (\Throwable) {
            return null;
        }
    }

    // ══ Translation — @lang / @choice ══════════════════════════════════════

    /**
     * @param array<string, mixed> $params
     */
    public function translate(string $key, array $params = [], ?string $locale = null): string
    {
        if (! function_exists('lang')) {
            return $key;
        }

        $text = lang($key, $params, $locale);

        if (is_array($text)) {
            return implode(', ', array_filter($text, 'is_scalar'));
        }

        return (string) $text;
    }

    /**
     * Pluralised translation. $count is passed to CI4 as {count} for ICU
     * plural messages. A plain "one|many" message is also understood, so the
     * directive still works without the intl extension.
     *
     * @param array<string, mixed> $params
     */
    public function choice(string $key, int|float $count, array $params = [], ?string $locale = null): string
    {
        $text = $this->translate($key, $params + ['count' => $count], $locale);

        $isIcu = (bool) preg_match('/\{\s*\w+\s*,\s*(?:plural|select)/', $text);
        if ($isIcu || ! str_contains($text, '|')) {
            return $text;
        }

        $forms = explode('|', $text);
        $form  = trim($forms[($count == 1 || count($forms) === 1) ? 0 : 1]);

        return str_replace([':count', '{count}'], (string) $count, $form);
    }

    // ══ Components — @props / @aware ═══════════════════════════════════════

    /**
     * Publish a component's tag data while its slot content (and any nested
     * components in it) render. Returns an id used to skip the frame later.
     *
     * @param array<string, mixed> $data
     */
    public function pushComponentData(array $data): int
    {
        $id = ++$this->frameSeq;
        $this->componentFrames[] = ['id' => $id, 'data' => $data];

        return $id;
    }

    public function popComponentData(): void
    {
        array_pop($this->componentFrames);
    }

    /**
     * @aware(['color' => 'gray', 'size']) — read props from the nearest parent
     * component. Precedence: value passed to this component > parent > default.
     * Returns the variables to extract into the view.
     *
     * @param array<int|string, mixed> $declared
     * @param array<string, mixed>     $own      The view's own data ($__data)
     * @return array<string, mixed>
     */
    public function aware(array $declared, array $own = []): array
    {
        $skipFrame = $own['__component_frame'] ?? null;
        $vars      = [];

        foreach ($declared as $key => $default) {
            $hasDefault = ! is_int($key);
            $name       = $hasDefault ? (string) $key : (string) $default;

            if (! self::isSafeVarName($name) || array_key_exists($name, $own)) {
                continue;
            }

            $found = false;
            for ($i = count($this->componentFrames) - 1; $i >= 0 && ! $found; $i--) {
                if ($this->componentFrames[$i]['id'] === $skipFrame) {
                    continue; // this component's own frame is not a parent
                }
                foreach ([$name, self::kebab($name)] as $candidate) {
                    if (array_key_exists($candidate, $this->componentFrames[$i]['data'])) {
                        $vars[$name] = $this->componentFrames[$i]['data'][$candidate];
                        $found = true;
                        break;
                    }
                }
            }

            if (! $found) {
                $vars[$name] = $hasDefault ? $default : null;
            }
        }

        return $vars;
    }

    /**
     * @props(['type' => 'info', 'title']) — apply defaults for declared props and
     * remove them from $attributes so they are not rendered as HTML attributes.
     * Returns the variables to extract into the view.
     *
     * @param array<int|string, mixed> $declared
     * @param array<string, mixed>     $data      The view's data ($__data)
     * @return array<string, mixed>
     */
    public function resolveProps(array $declared, array $data = []): array
    {
        $vars  = [];
        $names = [];

        foreach ($declared as $key => $default) {
            $hasDefault = ! is_int($key);
            $name       = $hasDefault ? (string) $key : (string) $default;

            if (! self::isSafeVarName($name)) {
                continue;
            }

            $kebab   = self::kebab($name);
            $names[] = $name;
            $names[] = $kebab;

            if (array_key_exists($name, $data)) {
                $vars[$name] = $data[$name];
            } elseif (array_key_exists($kebab, $data)) {
                $vars[$name] = $data[$kebab];
            } else {
                $vars[$name] = $hasDefault ? $default : null;
            }
        }

        if (($data['attributes'] ?? null) instanceof AttributeBag) {
            $vars['attributes'] = $data['attributes']->except(array_unique($names));
        }

        return $vars;
    }

    /** Variable names that may be created by extract() on behalf of a template. */
    private static function isSafeVarName(string $name): bool
    {
        return preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $name) === 1
            && $name !== 'this'
            && $name !== 'GLOBALS';
    }

    private static function kebab(string $name): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $name));
    }

    // ══ Escaping ══════════════════════════════════════════════════════════

    /**
     * Escape output using the registered escaper on BladeEngine.
     */
    public function escape(mixed $value, ?string $context = null): string
    {
        if ($value === null) {
            return '';
        }

        if (is_object($value)) {
            if (method_exists($value, 'toHtml')) {
                return (string) ($value->toHtml() ?? '');
            }
            if (method_exists($value, '__toString')) {
                $value = (string) $value;
            }
        }

        $escaper = $this->engine->getEscaper();
        if (is_string($escaper)) {
            if ($escaper === 'esc') {
                if (function_exists('esc')) {
                    $result = esc($value, $context ?? 'html');
                    return $result !== null ? (string) $result : '';
                }
                return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
            if (function_exists($escaper)) {
                $result = $escaper($value);
                return $result !== null ? (string) $result : '';
            }
            return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        $result = ($escaper)($value, $context);
        return $result !== null ? (string) $result : '';
    }
}

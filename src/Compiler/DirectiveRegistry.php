<?php

namespace Helix\Template\Compiler;

/**
 * DirectiveRegistry
 *
 * Registry containing built-in directives list and custom registered compiler handlers.
 */
class DirectiveRegistry
{
    private array $builtIn = [
        'if', 'unless', 'isset', 'auth', 'guest', 'can', 'cannot', 'production', 'env', 'error', 'once',
        'section', 'push', 'prepend', 'pushonce', 'foreach', 'forelse', 'for', 'while', 'switch',
        'endif', 'endunless', 'endisset', 'endauth', 'endguest', 'endcan', 'endcannot', 'endproduction', 'endenv', 'enderror', 'endonce',
        'endsection', 'stop', 'overwrite', 'show', 'parent', 'endpush', 'endprepend', 'endpushonce', 'endforeach', 'endforelse', 'endfor', 'endwhile', 'endswitch',
        'empty', 'default', 'case', 'yield', 'include', 'includeIf', 'includeWhen', 'includeUnless', 'includeFirst',
        'csrf', 'method', 'json', 'checked', 'selected', 'disabled', 'required', 'readonly', 'class', 'style',
        'set', 'unset', 'dump', 'dd', 'inject', 'component', 'endcomponent', 'slot', 'endslot', 'slots', 'props',
        'each', 'aware', 'lang', 'choice',
        'fragment', 'endfragment', 'session', 'endsession', 'flash', 'endflash',
    ];

    private array $custom = [];

    public function register(string $name, callable $handler): void
    {
        $this->custom[$name] = $handler;
    }

    public function has(string $name): bool
    {
        return in_array($name, $this->builtIn, true) || isset($this->custom[$name]);
    }

    public function isBuiltIn(string $name): bool
    {
        return in_array($name, $this->builtIn, true);
    }

    public function getHandler(string $name): ?callable
    {
        return $this->custom[$name] ?? null;
    }

    public function getCustomDirectives(): array
    {
        return $this->custom;
    }
}

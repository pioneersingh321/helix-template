<?php

namespace Helix\Template\Runtime;

use ArrayAccess;
use IteratorAggregate;
use ArrayIterator;
use Stringable;

class AttributeBag implements ArrayAccess, IteratorAggregate, Stringable, \Countable
{
    protected array $attributes = [];

    public function __construct(array $attributes = [])
    {
        $this->attributes = $attributes;
    }

    public function first(callable $callback = null, $default = null)
    {
        if (null === $callback) {
            if (empty($this->attributes)) {
                return $default;
            }
            return reset($this->attributes);
        }

        foreach ($this->attributes as $key => $value) {
            if ($callback($value, $key)) {
                return $value;
            }
        }

        return $default;
    }

    public function get(string $key, $default = null)
    {
        return $this->attributes[$key] ?? $default;
    }

    public function has(array|string $key): bool
    {
        if (is_array($key)) {
            foreach ($key as $k) {
                if (array_key_exists($k, $this->attributes)) {
                    return true;
                }
            }
            return false;
        }
        return array_key_exists($key, $this->attributes);
    }

    public function only(array|string $keys): self
    {
        $keys = (array) $keys;
        $return = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $this->attributes)) {
                $return[$key] = $this->attributes[$key];
            }
        }
        return new static($return);
    }

    public function except(array|string $keys): self
    {
        $keys = (array) $keys;
        $return = $this->attributes;
        foreach ($keys as $key) {
            unset($return[$key]);
        }
        return new static($return);
    }

    public function merge(array $defaults = []): self
    {
        $merged = $this->attributes;

        foreach ($defaults as $key => $value) {
            if ($key === 'class' && isset($merged['class'])) {
                $merged['class'] = implode(' ', array_filter(array_unique(array_merge(
                    explode(' ', (string) $value),
                    explode(' ', (string) $merged['class'])
                ))));
            } elseif ($key === 'style' && isset($merged['style'])) {
                $merged['style'] = implode('; ', array_filter(array_unique(array_merge(
                    array_map('trim', explode(';', rtrim((string) $value, ';'))),
                    array_map('trim', explode(';', rtrim((string) $merged['style'], ';')))
                )))) . ';';
            } elseif (! array_key_exists($key, $merged)) {
                // Defaults only fill gaps: an attribute passed to the component wins.
                $merged[$key] = $value;
            }
        }

        return new static($merged);
    }

    public function filter(callable $callback): self
    {
        return new static(array_filter($this->attributes, $callback, ARRAY_FILTER_USE_BOTH));
    }

    public function all(): array
    {
        return $this->attributes;
    }

    public function toHtml(): string
    {
        $html = [];

        foreach ($this->attributes as $key => $value) {
            if ($value === true) {
                $html[] = esc($key, 'attr');
            } elseif ($value !== false && $value !== null) {
                $sanitized = \Helix\Template\Security\RuntimeValidation::sanitizeAttribute((string) $key, (string) $value);
                $html[] = esc($key, 'attr') . '="' . esc($sanitized, 'attr') . '"';
            }
        }

        return implode(' ', $html);
    }

    public function class(array|string $classes): self
    {
        $classList = [];

        if (is_string($classes)) {
            $classList = explode(' ', $classes);
        } else {
            foreach ($classes as $class => $constraint) {
                if (is_numeric($class)) {
                    $classList[] = $constraint;
                } elseif ($constraint) {
                    $classList[] = $class;
                }
            }
        }

        $currentClass = $this->get('class', '');
        $currentClasses = array_filter(explode(' ', (string) $currentClass));
        $mergedClasses = array_filter(array_unique(array_merge($currentClasses, $classList)));

        $attributes = $this->attributes;
        $attributes['class'] = implode(' ', $mergedClasses);

        return new static($attributes);
    }

    public function style(array|string $styles): self
    {
        $styleList = [];

        if (is_string($styles)) {
            $styleList = array_filter(explode(';', $styles));
        } else {
            foreach ($styles as $style => $constraint) {
                if (is_numeric($style)) {
                    $styleList[] = $constraint;
                } elseif ($constraint) {
                    $styleList[] = $style;
                }
            }
        }

        $styleList = array_map(fn($s) => rtrim(trim($s), ';'), $styleList);

        $currentStyle = $this->get('style', '');
        $currentStyles = array_filter(array_map('trim', explode(';', (string) $currentStyle)));
        $mergedStyles = array_filter(array_unique(array_merge($currentStyles, $styleList)));

        $attributes = $this->attributes;
        $attributes['style'] = implode('; ', $mergedStyles) . (empty($mergedStyles) ? '' : ';');

        return new static($attributes);
    }

    public function whereStartsWith(string $prefix): self
    {
        return $this->filter(fn($val, $key) => str_starts_with($key, $prefix));
    }

    public function whereDoesntStartWith(string $prefix): self
    {
        return $this->filter(fn($val, $key) => !str_starts_with($key, $prefix));
    }

    // ArrayAccess
    public function offsetExists($offset): bool
    {
        return isset($this->attributes[$offset]);
    }

    public function offsetGet($offset): mixed
    {
        return $this->attributes[$offset] ?? null;
    }

    public function offsetSet($offset, $value): void
    {
        $this->attributes[$offset] = $value;
    }

    public function offsetUnset($offset): void
    {
        unset($this->attributes[$offset]);
    }

    // IteratorAggregate
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->attributes);
    }

    /**
     * Set an attribute value (returns a new instance).
     */
    public function set(string $key, mixed $value): self
    {
        $attributes       = $this->attributes;
        $attributes[$key] = $value;
        return new static($attributes);
    }

    /**
     * Check whether the bag has no attributes.
     */
    public function isEmpty(): bool
    {
        return empty($this->attributes);
    }

    public function isNotEmpty(): bool
    {
        return ! empty($this->attributes);
    }

    /**
     * Return the number of attributes in the bag.
     */
    public function count(): int
    {
        return count($this->attributes);
    }

    public function __toString(): string
    {
        return $this->toHtml();
    }
}

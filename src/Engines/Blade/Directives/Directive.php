<?php

namespace Helix\Template\Engines\Blade\Directives;

/**
 * Directive
 *
 * Represents a compiled custom directive value object with descriptive metadata.
 */
class Directive
{
    private string $name;
    /** @var callable */
    private $handler;
    private string $description;
    private int $priority;
    private string $author;

    public function __construct(
        string $name,
        callable $handler,
        string $description = '',
        int $priority = 100,
        string $author = ''
    ) {
        $this->name = $name;
        $this->handler = $handler;
        $this->description = $description;
        $this->priority = $priority;
        $this->author = $author;
    }

    public static function make(string $name, callable $handler): self
    {
        return new self($name, $handler);
    }

    public function name(?string $name = null): string|self
    {
        if ($name === null) {
            return $this->name;
        }
        $this->name = $name;
        return $this;
    }

    public function handler(?callable $handler = null): callable|self
    {
        if ($handler === null) {
            return $this->handler;
        }
        $this->handler = $handler;
        return $this;
    }

    public function description(?string $description = null): string|self
    {
        if ($description === null) {
            return $this->description;
        }
        $this->description = $description;
        return $this;
    }

    public function priority(?int $priority = null): int|self
    {
        if ($priority === null) {
            return $this->priority;
        }
        $this->priority = $priority;
        return $this;
    }

    public function author(?string $author = null): string|self
    {
        if ($author === null) {
            return $this->author;
        }
        $this->author = $author;
        return $this;
    }

    public function getMetadata(): array
    {
        return [
            'name'        => $this->name,
            'description' => $this->description,
            'priority'    => $this->priority,
            'author'      => $this->author,
        ];
    }
}

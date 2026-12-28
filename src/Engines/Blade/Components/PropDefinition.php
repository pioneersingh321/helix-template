<?php

namespace Helix\Template\Engines\Blade\Components;

/**
 * PropDefinition
 *
 * Describes a single component prop with its type, default value, and required flag.
 * Serializable as a plain array for persistent caching.
 */
class PropDefinition
{
    public function __construct(
        public readonly string  $name,
        public readonly string  $type,        // 'string', 'int', 'bool', 'array', 'object', 'mixed'
        public readonly bool    $required,     // true if no default value
        public readonly mixed   $default,      // null if required or default is null
        public readonly bool    $nullable,     // true if type allows null
    ) {}

    /**
     * Convert to a plain array for var_export() persistence.
     */
    public function toArray(): array
    {
        return [
            'name'     => $this->name,
            'type'     => $this->type,
            'required' => $this->required,
            'default'  => $this->default,
            'nullable' => $this->nullable,
        ];
    }

    /**
     * Rebuild from a persisted plain array.
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name:     $data['name']     ?? '',
            type:     $data['type']     ?? 'mixed',
            required: $data['required'] ?? false,
            default:  $data['default']  ?? null,
            nullable: $data['nullable'] ?? true,
        );
    }

    /**
     * Build from a reflection parameter (constructor or render() method).
     */
    public static function fromReflectionParameter(\ReflectionParameter $param): self
    {
        $type     = $param->getType();
        $typeName = 'mixed';
        $nullable = true;

        if ($type instanceof \ReflectionNamedType) {
            $typeName = $type->getName();
            $nullable = $type->allowsNull();
        } elseif ($type instanceof \ReflectionUnionType) {
            $names    = array_map(fn($t) => $t->getName(), $type->getTypes());
            $typeName = implode('|', $names);
            $nullable = in_array('null', $names, true);
        }

        $required = ! $param->isOptional() && ! $param->isDefaultValueAvailable();
        $default  = $param->isDefaultValueAvailable() ? $param->getDefaultValue() : null;

        return new self(
            name:     $param->getName(),
            type:     $typeName,
            required: $required,
            default:  $default,
            nullable: $nullable,
        );
    }

    /**
     * Build from a reflection property (public class prop).
     */
    public static function fromReflectionProperty(\ReflectionProperty $prop): self
    {
        $type     = $prop->getType();
        $typeName = 'mixed';
        $nullable = true;

        if ($type instanceof \ReflectionNamedType) {
            $typeName = $type->getName();
            $nullable = $type->allowsNull();
        }

        $required = ! $prop->hasDefaultValue();
        $default  = $prop->hasDefaultValue() ? $prop->getDefaultValue() : null;

        return new self(
            name:     $prop->getName(),
            type:     $typeName,
            required: $required,
            default:  $default,
            nullable: $nullable,
        );
    }
}

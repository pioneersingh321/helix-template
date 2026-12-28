<?php

namespace Helix\Template\Security;

use Helix\Template\Exceptions\SecurityException;

/**
 * PathSecurity
 *
 * Provides view name sanitization, directory traversal protection,
 * and boundary verification against allowed root directories.
 */
class PathSecurity
{
    /**
     * Sanitize a view name string and disallow directory traversal sequences.
     *
     * @throws SecurityException
     */
    /**
     * Sanitize a view name string and disallow directory traversal sequences.
     *
     * @throws SecurityException
     */
    public static function sanitizeViewName(string $name): string
    {
        $trimmed = trim($name);

        if (
            str_contains($trimmed, '../') ||
            str_contains($trimmed, '..\\') ||
            preg_match('#(^|[/\\\\])\.\.([/\\\\]|$)#', $trimmed)
        ) {
            throw new SecurityException("Security violation: Path traversal detected in view name [{$name}].");
        }

        if (str_starts_with($trimmed, '/') || str_starts_with($trimmed, '\\') || preg_match('/^[a-zA-Z]:[\\\\\/]/', $trimmed)) {
            throw new SecurityException("Security violation: Absolute path resolution in view name [{$name}] is not allowed.");
        }

        return $trimmed;
    }

    /**
     * Ensure a resolved file path is contained strictly within the specified allowed root directories.
     *
     * @param string $path Target path (existent or nonexistent)
     * @param array<string> $allowedRoots Allowed root directory paths
     * @throws SecurityException
     */
    public static function ensureWithinRoots(string $path, array $allowedRoots): void
    {
        if (empty($allowedRoots)) {
            throw new SecurityException("Security violation: No allowed root directories configured.");
        }

        $normalizedTarget = self::normalizePath($path);

        foreach ($allowedRoots as $root) {
            $realRoot = realpath($root);
            if ($realRoot === false) {
                $realRoot = self::normalizePath($root);
            } else {
                $realRoot = str_replace('\\', '/', $realRoot);
            }

            $realRoot = rtrim($realRoot, '/') . '/';

            // Check if normalized target path falls within root
            if (str_starts_with($normalizedTarget . '/', $realRoot)) {
                return;
            }
        }

        throw new SecurityException("Security violation: Resolved path [{$path}] is outside allowed view directories.");
    }

    /**
     * Normalize a path string without requiring it to exist on disk.
     */
    public static function normalizePath(string $path): string
    {
        $real = realpath($path);
        if ($real !== false) {
            return str_replace('\\', '/', $real);
        }

        // Canonicalize separators
        $normalized = str_replace('\\', '/', $path);

        // Find the deepest existing ancestor directory
        $segments = explode('/', $normalized);
        $prefix = '';

        // Handle Windows drive letters or root slashes
        if (isset($segments[0]) && preg_match('/^[a-zA-Z]:$/', $segments[0])) {
            $prefix = array_shift($segments) . '/';
            if (isset($segments[0]) && $segments[0] === '') {
                array_shift($segments);
            }
        } elseif (str_starts_with($normalized, '/')) {
            $prefix = '/';
            if (isset($segments[0]) && $segments[0] === '') {
                array_shift($segments);
            }
        }

        $resolved = [];
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if (! empty($resolved)) {
                    array_pop($resolved);
                }
            } else {
                $resolved[] = $segment;
            }
        }

        $normalizedCandidate = $prefix . implode('/', $resolved);

        // Check if deepest parent exists to resolve symlinks
        $parent = dirname($normalizedCandidate);
        while ($parent !== '.' && $parent !== '/' && ! preg_match('/^[a-zA-Z]:[\/]?$/', $parent)) {
            $realParent = realpath($parent);
            if ($realParent !== false) {
                $relative = substr($normalizedCandidate, strlen($parent));
                return rtrim(str_replace('\\', '/', $realParent), '/') . '/' . ltrim($relative, '/');
            }
            $prev = $parent;
            $parent = dirname($parent);
            if ($parent === $prev) {
                break;
            }
        }

        return $normalizedCandidate;
    }
}

<?php

namespace Helix\Template\Security;

use Helix\Template\Exceptions\SecurityException;
use Helix\Template\Engines\Blade\Components\ComponentMetadata;

/**
 * RuntimeValidation
 *
 * Performs strict component property validation, slot validation,
 * and HTML attribute value sanitization.
 */
class RuntimeValidation
{
    /**
     * Validate component properties against required parameters when strict_props is true.
     *
     * @throws SecurityException
     */
    public static function validateProps(ComponentMetadata $metadata, array $props, bool $strictProps = true): void
    {
        if (! $strictProps) {
            return;
        }

        foreach ($metadata->propDefinitions as $name => $propDef) {
            if ($propDef->required && ! array_key_exists($name, $props)) {
                throw new SecurityException("Security violation: Component [{$metadata->name}] missing required prop [{$name}].");
            }
        }
    }

    /**
     * Validate named slots when strict_slots is true.
     *
     * @throws SecurityException
     */
    public static function validateSlots(array $providedSlots, array $allowedSlots, bool $strictSlots = true): void
    {
        if (! $strictSlots || empty($allowedSlots)) {
            return;
        }

        foreach ($providedSlots as $slotName => $content) {
            if ($slotName !== 'slot' && ! in_array($slotName, $allowedSlots, true)) {
                throw new SecurityException("Security violation: Unallowed slot [{$slotName}] provided to component.");
            }
        }
    }

    /**
     * Sanitize an HTML attribute value to prevent javascript:, vbscript:, or unsafe data: URI injection.
     */
    public static function sanitizeAttribute(string $name, string $value): string
    {
        $attrName = strtolower(trim($name));
        $sensitiveAttrs = [
            'href', 'src', 'action', 'formaction', 'data', 'poster',
            'codebase', 'xlink:href', 'background', 'dynsrc', 'lowsrc'
        ];

        if (in_array($attrName, $sensitiveAttrs, true)) {
            // Strip control characters, null bytes, and non-printable characters
            $cleanValue = preg_replace('/[\x00-\x20\x7F-\x9F\s]+/u', '', $value);
            $cleanLower = strtolower((string) $cleanValue);

            // Block javascript: and vbscript: URIs
            if (str_starts_with($cleanLower, 'javascript:') || str_starts_with($cleanLower, 'vbscript:')) {
                return '#unsafe-uri-blocked';
            }

            // Inspect data: URIs — only permit safe static image data URIs (PNG, JPEG, GIF, WEBP, BMP)
            if (str_starts_with($cleanLower, 'data:')) {
                if (
                    preg_match('/^data:image\/(?:png|jpeg|pjpeg|gif|webp|bmp);base64,[a-z0-9+\/]+={0,2}$/i', trim($value))
                ) {
                    return $value;
                }
                return '#unsafe-uri-blocked';
            }
        }

        return $value;
    }
}

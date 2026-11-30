<?php

declare(strict_types=1);

namespace Clesson\MCPFluent\Constant;

/**
 * Identifies explicit locale and domain exposure policy configuration.
 *
 * @package Clesson\MCPFluent
 * @subpackage Constants
 */
final class Configuration
{
    /** Administrator-approved locale codes. */
    public const ALLOWED_LOCALES = 'allowed_locales';
    /** Fixed Fluent domain for the deployment. */
    public const DOMAIN = 'domain';

    /** Returns translated locale policy labels. */
    public static function options(): array
    {
        return [
            self::ALLOWED_LOCALES => _t(__CLASS__ . '.ALLOWED_LOCALES', 'Allowed languages'),
            self::DOMAIN => _t(__CLASS__ . '.DOMAIN', 'Fluent domain'),
        ];
    }

    /** Preserves unknown configuration identifiers. */
    public static function label(mixed $value): string
    {
        return self::options()[$value] ?? (string) $value;
    }
}

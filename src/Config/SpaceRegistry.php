<?php

declare(strict_types=1);

namespace CoquiBot\Toolkits\SpaceManager\Config;

/**
 * Central registry of constants and exclusion rules for the Space Manager.
 *
 * Holds the default API base URL, the list of core packages that must
 * be excluded from management (to prevent circular dependencies), and
 * the filenames used for local state tracking.
 */
final readonly class SpaceRegistry
{
    /** Default Coqui Space API base URL. */
    public const string DEFAULT_BASE_URL = 'https://coqui.space/wp-json/coqui/v1';

    /** Origin metadata filename written into installed skill directories. */
    public const string ORIGIN_FILE = '.space-origin.json';

    /** State file for tracking disabled toolkits (lives in .workspace/). */
    public const string STATE_FILE = '.space-state.json';

    /**
     * Packages that ship with Coqui core and must NOT be managed through
     * the Space Manager. Installing, removing, or disabling these would
     * break the bot or create circular dependency loops.
     */
    private const array EXCLUDED_PACKAGES = [
        'coquibot/coqui-toolkit-space-manager',
        'coquibot/coqui-toolkit-composer',
        'coquibot/coqui-toolkit-packagist',
    ];

    /**
     * Check whether a Composer package name is excluded from management.
     */
    public static function isExcluded(string $package): bool
    {
        return in_array(strtolower(trim($package)), self::EXCLUDED_PACKAGES, true);
    }

    /**
     * Filter excluded packages from an array of items.
     *
     * Accepts items with a `name` key (Packagist format) or `package` key.
     * Returns re-indexed array with excluded entries removed.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    public static function filterExcluded(array $items): array
    {
        return array_values(array_filter(
            $items,
            static function (array $item): bool {
                $name = (string) ($item['name'] ?? $item['package'] ?? '');

                return !self::isExcluded($name);
            },
        ));
    }

    /**
     * Get the full list of excluded package names.
     *
     * @return list<string>
     */
    public static function excludedPackages(): array
    {
        return self::EXCLUDED_PACKAGES;
    }
}

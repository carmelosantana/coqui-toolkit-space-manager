<?php

declare(strict_types=1);

use CoquiBot\Toolkits\SpaceManager\Config\SpaceRegistry;

test('constants have expected values', function () {
    expect(SpaceRegistry::DEFAULT_BASE_URL)->toBe('https://coqui.space/wp-json/coqui/v1');
    expect(SpaceRegistry::ORIGIN_FILE)->toBe('.space-origin.json');
    expect(SpaceRegistry::STATE_FILE)->toBe('.space-state.json');
});

test('isExcluded returns true for core packages', function (string $package) {
    expect(SpaceRegistry::isExcluded($package))->toBeTrue();
})->with([
    'coquibot/coqui-toolkit-space-manager',
    'coquibot/coqui-toolkit-composer',
    'coquibot/coqui-toolkit-packagist',
]);

test('isExcluded is case-insensitive', function () {
    expect(SpaceRegistry::isExcluded('COQUIBOT/COQUI-TOOLKIT-COMPOSER'))->toBeTrue();
    expect(SpaceRegistry::isExcluded('Coquibot/Coqui-Toolkit-Packagist'))->toBeTrue();
});

test('isExcluded trims whitespace', function () {
    expect(SpaceRegistry::isExcluded('  coquibot/coqui-toolkit-composer  '))->toBeTrue();
});

test('isExcluded returns false for non-core packages', function (string $package) {
    expect(SpaceRegistry::isExcluded($package))->toBeFalse();
})->with([
    'coquibot/coqui-toolkit-brave-search',
    'coquibot/coqui-toolkit-browser',
    'vendor/some-other-package',
    '',
]);

test('filterExcluded removes core packages from items with name key', function () {
    $items = [
        ['name' => 'coquibot/coqui-toolkit-brave-search', 'description' => 'Brave'],
        ['name' => 'coquibot/coqui-toolkit-composer', 'description' => 'Composer'],
        ['name' => 'vendor/cool-toolkit', 'description' => 'Cool'],
    ];

    $result = SpaceRegistry::filterExcluded($items);

    expect($result)->toHaveCount(2);
    expect($result[0]['name'])->toBe('coquibot/coqui-toolkit-brave-search');
    expect($result[1]['name'])->toBe('vendor/cool-toolkit');
});

test('filterExcluded removes core packages from items with package key', function () {
    $items = [
        ['package' => 'coquibot/coqui-toolkit-space-manager'],
        ['package' => 'coquibot/coqui-toolkit-browser'],
    ];

    $result = SpaceRegistry::filterExcluded($items);

    expect($result)->toHaveCount(1);
    expect($result[0]['package'])->toBe('coquibot/coqui-toolkit-browser');
});

test('filterExcluded returns re-indexed array', function () {
    $items = [
        ['name' => 'coquibot/coqui-toolkit-packagist'],
        ['name' => 'coquibot/coqui-toolkit-brave-search'],
    ];

    $result = SpaceRegistry::filterExcluded($items);

    expect(array_keys($result))->toBe([0]);
});

test('filterExcluded handles empty array', function () {
    expect(SpaceRegistry::filterExcluded([]))->toBe([]);
});

test('excludedPackages returns expected list', function () {
    $packages = SpaceRegistry::excludedPackages();

    expect($packages)->toBeArray();
    expect($packages)->toContain('coquibot/coqui-toolkit-space-manager');
    expect($packages)->toContain('coquibot/coqui-toolkit-composer');
    expect($packages)->toContain('coquibot/coqui-toolkit-packagist');
    expect($packages)->toHaveCount(3);
});

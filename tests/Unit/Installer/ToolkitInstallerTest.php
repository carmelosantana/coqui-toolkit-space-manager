<?php

declare(strict_types=1);

use CoquiBot\Toolkits\SpaceManager\Config\SpaceRegistry;
use CoquiBot\Toolkits\SpaceManager\Installer\ToolkitInstaller;

// ---------------------------------------------------------------
//  Helpers
// ---------------------------------------------------------------

function createToolkitWorkspacePath(): string
{
    $dir = sys_get_temp_dir() . '/space-toolkit-test-' . uniqid();
    mkdir($dir, 0755, true);

    return $dir;
}

function cleanupToolkitPath(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($files as $file) {
        if ($file->isDir()) {
            rmdir($file->getRealPath());
        } else {
            unlink($file->getRealPath());
        }
    }

    rmdir($dir);
}

function writeWorkspaceComposerJson(string $dir, array $require = []): void
{
    file_put_contents(
        $dir . '/composer.json',
        json_encode(['require' => $require], JSON_PRETTY_PRINT),
    );
}

function writeStateFile(string $dir, array $disabledToolkits = []): void
{
    file_put_contents(
        $dir . '/' . SpaceRegistry::STATE_FILE,
        json_encode(['disabledToolkits' => $disabledToolkits], JSON_PRETTY_PRINT),
    );
}

function readStateFile(string $dir): array
{
    $path = $dir . '/' . SpaceRegistry::STATE_FILE;
    if (!is_file($path)) {
        return [];
    }

    return json_decode(file_get_contents($path), true) ?? [];
}

// ---------------------------------------------------------------
//  listInstalled Tests
// ---------------------------------------------------------------

test('listInstalled returns empty when no composer.json exists', function () {
    $dir = createToolkitWorkspacePath();

    $installer = new ToolkitInstaller($dir);

    expect($installer->listInstalled())->toBe([]);

    cleanupToolkitPath($dir);
});

test('listInstalled returns only Coqui-like packages', function () {
    $dir = createToolkitWorkspacePath();
    writeWorkspaceComposerJson($dir, [
        'coquibot/coqui-toolkit-brave-search' => '^1.0',
        'coquibot/coqui-toolkit-browser' => '^2.0',
        'monolog/monolog' => '^3.0', // Not a Coqui toolkit
    ]);

    $installer = new ToolkitInstaller($dir);
    $installed = $installer->listInstalled();

    expect($installed)->toHaveCount(2);
    expect($installed[0]['package'])->toBe('coquibot/coqui-toolkit-brave-search');
    expect($installed[0]['constraint'])->toBe('^1.0');
    expect($installed[0]['status'])->toBe('enabled');

    cleanupToolkitPath($dir);
});

test('listInstalled excludes core packages', function () {
    $dir = createToolkitWorkspacePath();
    writeWorkspaceComposerJson($dir, [
        'coquibot/coqui-toolkit-composer' => '^1.0',
        'coquibot/coqui-toolkit-brave-search' => '^1.0',
    ]);

    $installer = new ToolkitInstaller($dir);
    $installed = $installer->listInstalled();

    expect($installed)->toHaveCount(1);
    expect($installed[0]['package'])->toBe('coquibot/coqui-toolkit-brave-search');

    cleanupToolkitPath($dir);
});

test('listInstalled includes disabled toolkits from state file', function () {
    $dir = createToolkitWorkspacePath();
    writeWorkspaceComposerJson($dir, [
        'coquibot/coqui-toolkit-brave-search' => '^1.0',
    ]);
    writeStateFile($dir, [
        'coquibot/coqui-toolkit-browser' => [
            'constraint' => '^2.0',
            'disabledAt' => '2025-01-01T00:00:00+00:00',
        ],
    ]);

    $installer = new ToolkitInstaller($dir);
    $installed = $installer->listInstalled();

    expect($installed)->toHaveCount(2);

    $enabled = array_values(array_filter($installed, fn($t) => $t['status'] === 'enabled'));
    $disabled = array_values(array_filter($installed, fn($t) => $t['status'] === 'disabled'));

    expect($enabled)->toHaveCount(1);
    expect($enabled[0]['package'])->toBe('coquibot/coqui-toolkit-brave-search');

    expect($disabled)->toHaveCount(1);
    expect($disabled[0]['package'])->toBe('coquibot/coqui-toolkit-browser');
    expect($disabled[0]['constraint'])->toBe('^2.0');

    cleanupToolkitPath($dir);
});

test('listInstalled sorts by package name', function () {
    $dir = createToolkitWorkspacePath();
    writeWorkspaceComposerJson($dir, [
        'coquibot/coqui-toolkit-browser' => '^2.0',
        'coquibot/coqui-toolkit-brave-search' => '^1.0',
    ]);

    $installer = new ToolkitInstaller($dir);
    $installed = $installer->listInstalled();

    expect($installed[0]['package'])->toBe('coquibot/coqui-toolkit-brave-search');
    expect($installed[1]['package'])->toBe('coquibot/coqui-toolkit-browser');

    cleanupToolkitPath($dir);
});

// ---------------------------------------------------------------
//  isInstalled Tests
// ---------------------------------------------------------------

test('isInstalled returns true for installed package', function () {
    $dir = createToolkitWorkspacePath();
    writeWorkspaceComposerJson($dir, [
        'coquibot/coqui-toolkit-brave-search' => '^1.0',
    ]);

    $installer = new ToolkitInstaller($dir);

    expect($installer->isInstalled('coquibot/coqui-toolkit-brave-search'))->toBeTrue();

    cleanupToolkitPath($dir);
});

test('isInstalled returns false for not installed package', function () {
    $dir = createToolkitWorkspacePath();
    writeWorkspaceComposerJson($dir);

    $installer = new ToolkitInstaller($dir);

    expect($installer->isInstalled('coquibot/coqui-toolkit-nonexistent'))->toBeFalse();

    cleanupToolkitPath($dir);
});

// ---------------------------------------------------------------
//  isDisabled Tests
// ---------------------------------------------------------------

test('isDisabled returns true for disabled package', function () {
    $dir = createToolkitWorkspacePath();
    writeStateFile($dir, [
        'coquibot/coqui-toolkit-browser' => ['constraint' => '^2.0'],
    ]);

    $installer = new ToolkitInstaller($dir);

    expect($installer->isDisabled('coquibot/coqui-toolkit-browser'))->toBeTrue();

    cleanupToolkitPath($dir);
});

test('isDisabled returns false for non-disabled package', function () {
    $dir = createToolkitWorkspacePath();

    $installer = new ToolkitInstaller($dir);

    expect($installer->isDisabled('coquibot/coqui-toolkit-brave-search'))->toBeFalse();

    cleanupToolkitPath($dir);
});

// ---------------------------------------------------------------
//  Exclusion Gate Tests
// ---------------------------------------------------------------

test('install throws for excluded packages', function () {
    $dir = createToolkitWorkspacePath();

    $installer = new ToolkitInstaller($dir);
    $installer->install('coquibot/coqui-toolkit-composer');

    cleanupToolkitPath($dir);
})->throws(\RuntimeException::class, 'core Coqui toolkit');

test('remove throws for excluded packages', function () {
    $dir = createToolkitWorkspacePath();

    $installer = new ToolkitInstaller($dir);
    $installer->remove('coquibot/coqui-toolkit-packagist');

    cleanupToolkitPath($dir);
})->throws(\RuntimeException::class, 'core Coqui toolkit');

test('update throws for excluded packages', function () {
    $dir = createToolkitWorkspacePath();

    $installer = new ToolkitInstaller($dir);
    $installer->update('coquibot/coqui-toolkit-space-manager');

    cleanupToolkitPath($dir);
})->throws(\RuntimeException::class, 'core Coqui toolkit');

test('disable throws for excluded packages', function () {
    $dir = createToolkitWorkspacePath();

    $installer = new ToolkitInstaller($dir);
    $installer->disable('coquibot/coqui-toolkit-composer');

    cleanupToolkitPath($dir);
})->throws(\RuntimeException::class, 'core Coqui toolkit');

test('enable throws for excluded packages', function () {
    $dir = createToolkitWorkspacePath();

    $installer = new ToolkitInstaller($dir);
    $installer->enable('coquibot/coqui-toolkit-packagist');

    cleanupToolkitPath($dir);
})->throws(\RuntimeException::class, 'core Coqui toolkit');

// ---------------------------------------------------------------
//  State file integrity
// ---------------------------------------------------------------

test('state file handles missing file gracefully', function () {
    $dir = createToolkitWorkspacePath();

    $installer = new ToolkitInstaller($dir);

    expect($installer->isDisabled('anything'))->toBeFalse();
    expect($installer->listInstalled())->toBe([]);

    cleanupToolkitPath($dir);
});

test('state file handles corrupted JSON', function () {
    $dir = createToolkitWorkspacePath();
    file_put_contents($dir . '/' . SpaceRegistry::STATE_FILE, 'not json at all');

    $installer = new ToolkitInstaller($dir);

    expect($installer->isDisabled('anything'))->toBeFalse();

    cleanupToolkitPath($dir);
});

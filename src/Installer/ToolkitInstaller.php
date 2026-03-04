<?php

declare(strict_types=1);

namespace CoquiBot\Toolkits\SpaceManager\Installer;

use CoquiBot\Toolkits\SpaceManager\Config\SpaceRegistry;

/**
 * Manages Composer-based toolkit installation via the workspace.
 *
 * Toolkits are standard Composer packages installed into `.workspace/`.
 * Install and removal delegate to `composer require` / `composer remove`
 * targeting the workspace's `composer.json`.
 *
 * Disable/enable works by removing the package but tracking the version
 * constraint in `.space-state.json` so it can be re-installed without
 * having to query the API again.
 *
 * Toolkits require a Coqui restart after install/remove/update/enable/disable
 * because ToolkitDiscovery runs at boot time.
 */
final class ToolkitInstaller
{
    private readonly string $stateFilePath;

    public function __construct(
        private readonly string $workspacePath,
    ) {
        $this->stateFilePath = rtrim($this->workspacePath, '/') . '/' . SpaceRegistry::STATE_FILE;
    }

    /**
     * Install a toolkit into the workspace via Composer.
     *
     * @return array{package: string, version: ?string, status: string, message: string}
     */
    public function install(string $package, ?string $version = null): array
    {
        if (SpaceRegistry::isExcluded($package)) {
            throw new \RuntimeException(
                "'{$package}' is a core Coqui toolkit and cannot be managed through the Space Manager.",
            );
        }

        $constraint = $version !== null && $version !== ''
            ? $package . ':' . $version
            : $package;

        $result = $this->runComposer('require', $constraint);

        if ($result['exitCode'] !== 0) {
            throw new \RuntimeException(
                "Composer require failed for '{$package}':\n" . $result['output'],
            );
        }

        // Remove from disabled state if it was previously disabled
        $this->removeDisabledEntry($package);

        return [
            'package' => $package,
            'version' => $version,
            'status' => 'installed',
            'message' => "Toolkit installed. Restart Coqui to activate: restart_coqui(reason: \"Activate {$package}\")",
        ];
    }

    /**
     * Remove a toolkit from the workspace via Composer.
     *
     * @return array{package: string, status: string, message: string}
     */
    public function remove(string $package): array
    {
        if (SpaceRegistry::isExcluded($package)) {
            throw new \RuntimeException(
                "'{$package}' is a core Coqui toolkit and cannot be removed.",
            );
        }

        if (!$this->isInstalled($package)) {
            throw new \RuntimeException("Toolkit '{$package}' is not installed.");
        }

        $result = $this->runComposer('remove', $package);

        if ($result['exitCode'] !== 0) {
            throw new \RuntimeException(
                "Composer remove failed for '{$package}':\n" . $result['output'],
            );
        }

        // Also remove from disabled tracking
        $this->removeDisabledEntry($package);

        return [
            'package' => $package,
            'status' => 'removed',
            'message' => "Toolkit removed. Restart Coqui to apply: restart_coqui(reason: \"Removed {$package}\")",
        ];
    }

    /**
     * Update a toolkit to the latest version via Composer.
     *
     * @return array{package: string, status: string, message: string}
     */
    public function update(string $package): array
    {
        if (SpaceRegistry::isExcluded($package)) {
            throw new \RuntimeException(
                "'{$package}' is a core Coqui toolkit and cannot be updated through the Space Manager.",
            );
        }

        if (!$this->isInstalled($package)) {
            throw new \RuntimeException("Toolkit '{$package}' is not installed.");
        }

        $result = $this->runComposer('update', $package);

        if ($result['exitCode'] !== 0) {
            throw new \RuntimeException(
                "Composer update failed for '{$package}':\n" . $result['output'],
            );
        }

        return [
            'package' => $package,
            'status' => 'updated',
            'message' => "Toolkit updated. Restart Coqui to apply: restart_coqui(reason: \"Updated {$package}\")",
        ];
    }

    /**
     * Disable a toolkit by removing it via Composer but saving its constraint
     * to the state file for later re-enablement.
     *
     * @return array{package: string, status: string, message: string}
     */
    public function disable(string $package): array
    {
        if (SpaceRegistry::isExcluded($package)) {
            throw new \RuntimeException(
                "'{$package}' is a core Coqui toolkit and cannot be disabled.",
            );
        }

        if ($this->isDisabled($package)) {
            throw new \RuntimeException("Toolkit '{$package}' is already disabled.");
        }

        // Read the current version constraint from composer.json before removing
        $constraint = $this->readInstalledConstraint($package);

        if ($constraint === null) {
            throw new \RuntimeException("Toolkit '{$package}' is not installed.");
        }

        $result = $this->runComposer('remove', $package);

        if ($result['exitCode'] !== 0) {
            throw new \RuntimeException(
                "Composer remove failed for '{$package}':\n" . $result['output'],
            );
        }

        // Track in state file for re-enablement
        $this->addDisabledEntry($package, $constraint);

        return [
            'package' => $package,
            'status' => 'disabled',
            'message' => "Toolkit disabled. Restart Coqui to apply: restart_coqui(reason: \"Disabled {$package}\")",
        ];
    }

    /**
     * Re-enable a previously disabled toolkit using its saved constraint.
     *
     * @return array{package: string, status: string, message: string}
     */
    public function enable(string $package): array
    {
        if (SpaceRegistry::isExcluded($package)) {
            throw new \RuntimeException(
                "'{$package}' is a core Coqui toolkit and cannot be managed through the Space Manager.",
            );
        }

        if (!$this->isDisabled($package)) {
            throw new \RuntimeException(
                "Toolkit '{$package}' is not in the disabled list. Use space_install to install it.",
            );
        }

        $state = $this->readState();
        $entry = $state['disabledToolkits'][$package] ?? [];
        $constraint = $entry['constraint'] ?? '*';

        $result = $this->runComposer('require', $package . ':' . $constraint);

        if ($result['exitCode'] !== 0) {
            throw new \RuntimeException(
                "Composer require failed for '{$package}':\n" . $result['output'],
            );
        }

        $this->removeDisabledEntry($package);

        return [
            'package' => $package,
            'status' => 'enabled',
            'message' => "Toolkit re-enabled. Restart Coqui to activate: restart_coqui(reason: \"Re-enabled {$package}\")",
        ];
    }

    /**
     * Check whether a toolkit is currently in the disabled state.
     */
    public function isDisabled(string $package): bool
    {
        $state = $this->readState();

        return isset($state['disabledToolkits'][$package]);
    }

    /**
     * Check whether a toolkit is currently installed in the workspace.
     */
    public function isInstalled(string $package): bool
    {
        return $this->readInstalledConstraint($package) !== null;
    }

    /**
     * List toolkits installed in the workspace, excluding core packages.
     *
     * @return list<array{package: string, constraint: string, status: string}>
     */
    public function listInstalled(): array
    {
        $composerJson = $this->readComposerJson();
        $require = $composerJson['require'] ?? [];

        $disabledState = $this->readState();
        $disabledToolkits = $disabledState['disabledToolkits'] ?? [];

        $installed = [];

        foreach ($require as $package => $constraint) {
            if (!is_string($package) || !is_string($constraint)) {
                continue;
            }

            if (SpaceRegistry::isExcluded($package)) {
                continue;
            }

            // Only include packages that look like Coqui toolkits
            if (!$this->looksLikeCoquiToolkit($package)) {
                continue;
            }

            $installed[] = [
                'package' => $package,
                'constraint' => $constraint,
                'status' => 'enabled',
            ];
        }

        // Add disabled toolkits (not in require but tracked in state file)
        foreach ($disabledToolkits as $package => $entry) {
            if (!is_string($package) || SpaceRegistry::isExcluded($package)) {
                continue;
            }

            $installed[] = [
                'package' => $package,
                'constraint' => $entry['constraint'] ?? '*',
                'status' => 'disabled',
            ];
        }

        usort($installed, static fn(array $a, array $b): int => strcmp($a['package'], $b['package']));

        return $installed;
    }

    // ---------------------------------------------------------------
    //  Composer helpers
    // ---------------------------------------------------------------

    /**
     * Run a Composer command targeting the workspace directory.
     *
     * @return array{exitCode: int, output: string}
     */
    private function runComposer(string $command, string $argument): array
    {
        $composerBin = $this->findComposerBinary();

        $cmd = sprintf(
            '%s %s %s --working-dir=%s --no-interaction --no-progress 2>&1',
            escapeshellarg($composerBin),
            escapeshellarg($command),
            escapeshellarg($argument),
            escapeshellarg($this->workspacePath),
        );

        $output = '';
        $exitCode = 0;

        exec($cmd, $outputLines, $exitCode);
        $output = implode("\n", $outputLines);

        return ['exitCode' => $exitCode, 'output' => $output];
    }

    private function findComposerBinary(): string
    {
        // Check commonly known locations
        $candidates = [
            'composer',
            '/usr/local/bin/composer',
            '/usr/bin/composer',
        ];

        // Check if COMPOSER_BIN is set
        $envBin = getenv('COMPOSER_BIN');
        if ($envBin !== false && $envBin !== '') {
            array_unshift($candidates, $envBin);
        }

        foreach ($candidates as $bin) {
            $which = shell_exec('which ' . escapeshellarg($bin) . ' 2>/dev/null');
            if (is_string($which) && trim($which) !== '') {
                return trim($which);
            }
        }

        // Fall back to just 'composer' and hope PATH resolves it
        return 'composer';
    }

    // ---------------------------------------------------------------
    //  State file management
    // ---------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function readState(): array
    {
        if (!is_file($this->stateFilePath)) {
            return ['disabledToolkits' => []];
        }

        $content = file_get_contents($this->stateFilePath);
        if ($content === false || $content === '') {
            return ['disabledToolkits' => []];
        }

        try {
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);

            return is_array($decoded) ? $decoded : ['disabledToolkits' => []];
        } catch (\JsonException) {
            return ['disabledToolkits' => []];
        }
    }

    /**
     * @param array<string, mixed> $state
     */
    private function writeState(array $state): void
    {
        file_put_contents(
            $this->stateFilePath,
            json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );
    }

    private function addDisabledEntry(string $package, string $constraint): void
    {
        $state = $this->readState();
        $state['disabledToolkits'][$package] = [
            'constraint' => $constraint,
            'disabledAt' => gmdate(DATE_ATOM),
        ];
        $this->writeState($state);
    }

    private function removeDisabledEntry(string $package): void
    {
        $state = $this->readState();
        if (!isset($state['disabledToolkits'][$package])) {
            return;
        }

        unset($state['disabledToolkits'][$package]);
        $this->writeState($state);
    }

    // ---------------------------------------------------------------
    //  Composer.json reading
    // ---------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function readComposerJson(): array
    {
        $path = rtrim($this->workspacePath, '/') . '/composer.json';
        if (!is_file($path)) {
            return [];
        }

        $content = file_get_contents($path);
        if ($content === false || $content === '') {
            return [];
        }

        try {
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);

            return is_array($decoded) ? $decoded : [];
        } catch (\JsonException) {
            return [];
        }
    }

    private function readInstalledConstraint(string $package): ?string
    {
        $composerJson = $this->readComposerJson();
        $require = $composerJson['require'] ?? [];

        if (isset($require[$package]) && is_string($require[$package])) {
            return $require[$package];
        }

        return null;
    }

    /**
     * Heuristic check whether a Composer package name looks like a Coqui toolkit.
     *
     * Matches patterns: coquibot/*, coqui-bot/*, vendor/coqui-toolkit-*,
     * vendor/coqui-*, and *php-agents*.
     */
    private function looksLikeCoquiToolkit(string $package): bool
    {
        $package = strtolower($package);

        return str_starts_with($package, 'coquibot/')
            || str_starts_with($package, 'coqui-bot/')
            || str_contains($package, '/coqui-toolkit-')
            || str_contains($package, '/coqui-')
            || str_contains($package, 'php-agents');
    }
}

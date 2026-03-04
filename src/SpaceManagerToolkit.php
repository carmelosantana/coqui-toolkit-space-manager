<?php

declare(strict_types=1);

namespace CoquiBot\Toolkits\SpaceManager;

use CarmeloSantana\PHPAgents\Contract\ToolInterface;
use CarmeloSantana\PHPAgents\Contract\ToolkitInterface;
use CarmeloSantana\PHPAgents\Tool\Parameter\BoolParameter;
use CarmeloSantana\PHPAgents\Tool\Parameter\EnumParameter;
use CarmeloSantana\PHPAgents\Tool\Parameter\NumberParameter;
use CarmeloSantana\PHPAgents\Tool\Parameter\StringParameter;
use CarmeloSantana\PHPAgents\Tool\Tool;
use CarmeloSantana\PHPAgents\Tool\ToolResult;
use CoquiBot\Toolkits\SpaceManager\Api\SpaceClient;
use CoquiBot\Toolkits\SpaceManager\Config\SpaceRegistry;
use CoquiBot\Toolkits\SpaceManager\Installer\SkillInstaller;
use CoquiBot\Toolkits\SpaceManager\Installer\ToolkitInstaller;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Coqui Space toolkit — discover, install, and manage skills and toolkits
 * from the official Coqui Space registry (coqui.space).
 *
 * Provides a unified interface for:
 * - Browsing and searching skills (AgentSkills) and toolkits (Composer packages)
 * - Installing/updating/removing content from Coqui Space
 * - Disabling/enabling installed content without losing configuration
 * - Starring skills to provide community feedback
 *
 * Auto-discovered by Coqui's ToolkitDiscovery when installed via Composer.
 */
final class SpaceManagerToolkit implements ToolkitInterface
{
    private readonly SpaceClient $client;
    private readonly SkillInstaller $skillInstaller;
    private readonly ToolkitInstaller $toolkitInstaller;

    public function __construct(
        private readonly string $username = '',
        private readonly string $appPassword = '',
        private readonly string $baseUrl = '',
        ?HttpClientInterface $httpClient = null,
    ) {
        $this->client = new SpaceClient(
            urlResolver: $this->resolveBaseUrl(...),
            usernameResolver: $this->resolveUsername(...),
            appPasswordResolver: $this->resolveAppPassword(...),
            httpClient: $httpClient,
        );

        $this->skillInstaller = new SkillInstaller(
            client: $this->client,
            skillsDirectory: $this->resolveSkillsDirectory(),
        );

        $this->toolkitInstaller = new ToolkitInstaller(
            workspacePath: $this->resolveWorkspacePath(),
        );
    }

    /**
     * Factory method for ToolkitDiscovery — reads credentials from environment.
     */
    public static function fromEnv(): self
    {
        return new self(
            username: self::env('COQUI_SPACE_USERNAME'),
            appPassword: self::env('COQUI_SPACE_APP_PASSWORD'),
            baseUrl: self::env('COQUI_SPACE_URL'),
        );
    }

    public function tools(): array
    {
        return [
            $this->searchTool(),
            $this->skillDetailsTool(),
            $this->toolkitDetailsTool(),
            $this->installTool(),
            $this->updateTool(),
            $this->installedTool(),
            $this->disableTool(),
            $this->enableTool(),
            $this->removeTool(),
            $this->starTool(),
        ];
    }

    public function guidelines(): string
    {
        return <<<'GUIDELINES'
            <SPACE-MANAGER-GUIDELINES>
            ## Coqui Space Manager

            Use the `space_*` tools to discover and manage official skills and toolkits
            from Coqui Space (coqui.space).

            ### Content Types
            - **Skills** are prompt-only instructions (SKILL.md). Available immediately after install.
            - **Toolkits** are Composer packages with executable tools. Require a **restart** after install/update/remove.

            ### Recommended Workflow
            1. `space_search` — find skills or toolkits by keyword
            2. `space_skill_details` or `space_toolkit_details` — inspect before installing
            3. `space_install` — install from Coqui Space
            4. For toolkits: `restart_coqui` to activate

            ### Key Rules
            - Skills are identified by **slug** (e.g. `code-reviewer`)
            - Toolkits are identified by **vendor/package** (e.g. `coquibot/coqui-toolkit-brave-search`)
            - The `space_install` tool auto-detects the type: names with `/` are toolkits, without are skills
            - Core toolkits (composer, packagist, space-manager) cannot be managed — they ship with Coqui

            ### Safety
            - **Always check for verified publisher status** before installing
            - Content from unverified publishers shows a warning — inform the user before proceeding
            - All install/update operations require user confirmation (gated)
            - `space_remove` with `purge=false` (default) only disables — safe to undo

            ### Starring
            - Use `space_star` to star or unstar skills — helps the community
            - Requires COQUI_SPACE_USERNAME and COQUI_SPACE_APP_PASSWORD credentials
            </SPACE-MANAGER-GUIDELINES>
            GUIDELINES;
    }

    // ---------------------------------------------------------------
    //  Tool Definitions
    // ---------------------------------------------------------------

    private function searchTool(): ToolInterface
    {
        return new Tool(
            name: 'space_search',
            description: 'Search Coqui Space for skills and toolkits by keyword. Returns name, description, downloads, and verified status.',
            parameters: [
                new StringParameter('query', 'Search query keyword(s).', required: true),
                new EnumParameter('type', 'Content type to search.', ['all', 'skills', 'toolkits'], required: false),
                new NumberParameter('limit', 'Max results per type (1-50, default 10).', required: false, integer: true, minimum: 1, maximum: 50),
            ],
            callback: function (array $input): ToolResult {
                $query = trim((string) ($input['query'] ?? ''));
                if ($query === '') {
                    return ToolResult::error('Query is required.');
                }

                $type = (string) ($input['type'] ?? 'all');
                $limit = (int) ($input['limit'] ?? 10);

                $output = "## Coqui Space Search: \"{$query}\"\n\n";

                try {
                    if ($type === 'all' || $type === 'skills') {
                        $output .= $this->formatSkillSearchResults($query, $limit);
                    }

                    if ($type === 'all' || $type === 'toolkits') {
                        $output .= $this->formatToolkitSearchResults($query, $limit);
                    }
                } catch (\Throwable $e) {
                    return ToolResult::error("Search failed: {$e->getMessage()}");
                }

                return ToolResult::success($output);
            },
        );
    }

    private function skillDetailsTool(): ToolInterface
    {
        return new Tool(
            name: 'space_skill_details',
            description: 'Get full metadata, versions, and publisher info for a Coqui Space skill.',
            parameters: [
                new StringParameter('slug', 'Skill slug on Coqui Space.', required: true),
            ],
            callback: function (array $input): ToolResult {
                $slug = trim((string) ($input['slug'] ?? ''));
                if ($slug === '') {
                    return ToolResult::error('Slug is required.');
                }

                try {
                    $data = $this->client->skillDetails($slug);
                } catch (\Throwable $e) {
                    return ToolResult::error("Failed to fetch skill details: {$e->getMessage()}");
                }

                $skill = $data['skill'] ?? [];
                $latestVersion = $data['latestVersion'] ?? [];
                $owner = $data['owner'] ?? [];

                $displayName = (string) ($skill['displayName'] ?? $slug);
                $summary = (string) ($skill['summary'] ?? 'No description');
                $description = (string) ($skill['description'] ?? '');
                $verified = (bool) ($skill['verified_publisher'] ?? false);
                $status = (string) ($skill['status'] ?? 'unknown');
                $stats = $skill['stats'] ?? [];
                $tags = $skill['skillTags'] ?? [];

                $output = "## {$displayName}\n\n";

                if (!$verified) {
                    $output .= "**⚠ UNVERIFIED PUBLISHER** — This skill has not been verified by the Coqui team.\n\n";
                }

                $output .= "**Slug:** {$slug}\n";
                $output .= "**Status:** {$status}\n";
                $output .= "**Author:** " . ($owner['displayName'] ?? $owner['handle'] ?? 'unknown') . "\n";
                $output .= "**Verified:** " . ($verified ? '✓ Yes' : '✗ No') . "\n";

                if (isset($stats['downloads'])) {
                    $output .= "**Downloads:** " . number_format((int) $stats['downloads']) . "\n";
                }
                if (isset($stats['stars'])) {
                    $output .= "**Stars:** " . number_format((int) $stats['stars']) . "\n";
                }

                if ($tags !== []) {
                    $output .= "**Tags:** " . implode(', ', $tags) . "\n";
                }

                $output .= "\n{$summary}\n";

                if ($description !== '' && $description !== $summary) {
                    $output .= "\n" . strip_tags($description) . "\n";
                }

                $output .= "\n### Latest Version\n\n";
                if ($latestVersion !== []) {
                    $output .= "- **Version:** " . ($latestVersion['version'] ?? 'unknown') . "\n";
                    if (isset($latestVersion['changelog']) && $latestVersion['changelog'] !== '') {
                        $output .= "- **Changelog:** " . $latestVersion['changelog'] . "\n";
                    }
                } else {
                    $output .= "No version information available.\n";
                }

                $output .= "\n**Install:** `space_install(name: \"{$slug}\")`\n";

                return ToolResult::success($output);
            },
        );
    }

    private function toolkitDetailsTool(): ToolInterface
    {
        return new Tool(
            name: 'space_toolkit_details',
            description: 'Get full metadata for a Coqui Space toolkit (Composer package). Provide the package name in vendor/package format.',
            parameters: [
                new StringParameter('package', 'Full package name in vendor/package format (e.g. coquibot/coqui-toolkit-brave-search).', required: true),
            ],
            callback: function (array $input): ToolResult {
                $package = trim((string) ($input['package'] ?? ''));
                if ($package === '' || !str_contains($package, '/')) {
                    return ToolResult::error('Package must be in vendor/package format.');
                }

                if (SpaceRegistry::isExcluded($package)) {
                    return ToolResult::error(
                        "'{$package}' is a core Coqui toolkit bundled with Coqui and cannot be managed through the Space Manager.",
                    );
                }

                try {
                    $data = $this->client->toolkitDetails($package);
                } catch (\Throwable $e) {
                    return ToolResult::error("Failed to fetch toolkit details: {$e->getMessage()}");
                }

                $pkg = $data['package'] ?? [];
                $name = (string) ($pkg['name'] ?? $package);
                $description = (string) ($pkg['description'] ?? 'No description');
                $repository = (string) ($pkg['repository'] ?? 'Unknown');
                $verified = (bool) ($pkg['verified_publisher'] ?? false);
                $downloads = $pkg['downloads'] ?? [];
                $maintainers = $pkg['maintainers'] ?? [];

                $output = "## {$name}\n\n";

                if (!$verified) {
                    $output .= "**⚠ UNVERIFIED PUBLISHER** — This toolkit has not been verified by the Coqui team.\n\n";
                }

                $output .= "**Package:** {$name}\n";
                $output .= "**Repository:** {$repository}\n";
                $output .= "**Verified:** " . ($verified ? '✓ Yes' : '✗ No') . "\n";

                if (is_array($downloads)) {
                    $total = isset($downloads['total']) ? number_format((int) $downloads['total']) : '0';
                    $output .= "**Downloads:** {$total}\n";
                }

                if ($maintainers !== []) {
                    $names = array_map(
                        static fn(array $m): string => (string) ($m['name'] ?? 'unknown'),
                        $maintainers,
                    );
                    $output .= "**Maintainers:** " . implode(', ', $names) . "\n";
                }

                $output .= "\n{$description}\n";

                // Show recent versions
                $versions = $pkg['versions'] ?? [];
                if ($versions !== []) {
                    $output .= "\n### Versions\n\n";
                    $shown = 0;
                    foreach ($versions as $versionTag => $versionData) {
                        if ($shown >= 5) {
                            $remaining = count($versions) - 5;
                            if ($remaining > 0) {
                                $output .= "…and {$remaining} more versions\n";
                            }
                            break;
                        }
                        $output .= "- **{$versionTag}** (" . ($versionData['time'] ?? 'unknown') . ")\n";
                        $shown++;
                    }
                }

                $output .= "\n**Install:** `space_install(name: \"{$name}\")`\n";

                return ToolResult::success($output);
            },
        );
    }

    private function installTool(): ToolInterface
    {
        return new Tool(
            name: 'space_install',
            description: <<<'DESC'
                Install a skill or toolkit from Coqui Space.

                - For skills: provide the skill slug (e.g. "code-reviewer"). Available immediately.
                - For toolkits: provide the vendor/package name (e.g. "coquibot/coqui-toolkit-brave-search"). Requires restart.

                The type is auto-detected: names containing "/" are toolkits, names without are skills.
                DESC,
            parameters: [
                new StringParameter('name', 'Skill slug or toolkit vendor/package to install.', required: true),
                new StringParameter('version', 'Optional version constraint. Defaults to latest.', required: false),
                new BoolParameter('force', 'Overwrite existing installation if true.', required: false),
            ],
            callback: function (array $input): ToolResult {
                $name = trim((string) ($input['name'] ?? ''));
                if ($name === '') {
                    return ToolResult::error('Name is required.');
                }

                $version = isset($input['version']) && is_string($input['version']) && $input['version'] !== ''
                    ? $input['version']
                    : null;
                $force = (bool) ($input['force'] ?? false);

                $isToolkit = str_contains($name, '/');

                // Check exclusion
                if ($isToolkit && SpaceRegistry::isExcluded($name)) {
                    return ToolResult::error(
                        "'{$name}' is a core Coqui toolkit bundled with Coqui. It cannot be installed through the Space Manager.",
                    );
                }

                // Check verified status and show warning
                $verifiedWarning = $this->checkVerifiedStatus($name, $isToolkit);

                try {
                    if ($isToolkit) {
                        $result = $this->toolkitInstaller->install($name, $version);

                        $output = "## Toolkit Installed\n\n";
                        $output .= $verifiedWarning;
                        $output .= "**Package:** {$result['package']}\n";
                        $output .= "**Status:** {$result['status']}\n\n";
                        $output .= $result['message'] . "\n";

                        return ToolResult::success($output);
                    }

                    $result = $this->skillInstaller->install($name, $version, $force);

                    $output = "## Skill Installed\n\n";
                    $output .= $verifiedWarning;
                    $output .= "**Name:** {$result['name']}\n";
                    $output .= "**Slug:** {$result['slug']}\n";
                    $output .= "**Version:** " . ($result['version'] ?? 'unknown') . "\n";
                    $output .= "**Path:** {$result['path']}\n\n";
                    $output .= "This skill is now available to Coqui — no restart needed.\n";

                    return ToolResult::success($output);
                } catch (\Throwable $e) {
                    return ToolResult::error("Install failed: {$e->getMessage()}");
                }
            },
        );
    }

    private function updateTool(): ToolInterface
    {
        return new Tool(
            name: 'space_update',
            description: <<<'DESC'
                Update an installed skill or toolkit to the latest version.

                - For skills: provide the local skill name.
                - For toolkits: provide the vendor/package name.
                DESC,
            parameters: [
                new StringParameter('name', 'Local skill name or toolkit vendor/package to update.', required: true),
                new BoolParameter('force', 'Force update even if version appears current.', required: false),
            ],
            callback: function (array $input): ToolResult {
                $name = trim((string) ($input['name'] ?? ''));
                if ($name === '') {
                    return ToolResult::error('Name is required.');
                }

                $force = (bool) ($input['force'] ?? false);
                $isToolkit = str_contains($name, '/');

                if ($isToolkit && SpaceRegistry::isExcluded($name)) {
                    return ToolResult::error(
                        "'{$name}' is a core Coqui toolkit and cannot be updated through the Space Manager.",
                    );
                }

                try {
                    if ($isToolkit) {
                        $result = $this->toolkitInstaller->update($name);

                        $output = "## Toolkit Updated\n\n";
                        $output .= "**Package:** {$result['package']}\n";
                        $output .= "**Status:** {$result['status']}\n\n";
                        $output .= $result['message'] . "\n";

                        return ToolResult::success($output);
                    }

                    $result = $this->skillInstaller->update($name, force: $force);

                    $output = "## Skill Update\n\n";
                    $output .= "**Name:** {$result['name']}\n";
                    $output .= "**Slug:** {$result['slug']}\n";
                    $output .= "**From:** " . ($result['fromVersion'] ?? 'unknown') . "\n";
                    $output .= "**To:** " . ($result['toVersion'] ?? 'unknown') . "\n";
                    $output .= "**Status:** {$result['status']}\n";

                    return ToolResult::success($output);
                } catch (\Throwable $e) {
                    return ToolResult::error("Update failed: {$e->getMessage()}");
                }
            },
        );
    }

    private function installedTool(): ToolInterface
    {
        return new Tool(
            name: 'space_installed',
            description: 'List all installed skills and toolkits with their status (enabled/disabled) and source.',
            parameters: [],
            callback: function (array $input): ToolResult {
                try {
                    $skills = $this->skillInstaller->listInstalled();
                    $toolkits = $this->toolkitInstaller->listInstalled();
                } catch (\Throwable $e) {
                    return ToolResult::error("Failed to list installed content: {$e->getMessage()}");
                }

                if ($skills === [] && $toolkits === []) {
                    return ToolResult::success(
                        "No skills or toolkits are currently installed from Coqui Space.\n\n"
                        . "Use `space_search` to discover content from coqui.space.",
                    );
                }

                $output = "## Installed Content\n\n";

                if ($skills !== []) {
                    $output .= "### Skills\n\n";
                    $output .= "| Name | Slug | Version | Status | Source |\n";
                    $output .= "|------|------|---------|--------|--------|\n";

                    foreach ($skills as $skill) {
                        $output .= sprintf(
                            "| %s | %s | %s | %s | %s |\n",
                            $skill['name'],
                            $skill['slug'] ?? '-',
                            $skill['version'] ?? '-',
                            $skill['status'],
                            $skill['source'],
                        );
                    }

                    $output .= "\n";
                }

                if ($toolkits !== []) {
                    $output .= "### Toolkits\n\n";
                    $output .= "| Package | Constraint | Status |\n";
                    $output .= "|---------|-----------|--------|\n";

                    foreach ($toolkits as $toolkit) {
                        $output .= sprintf(
                            "| %s | %s | %s |\n",
                            $toolkit['package'],
                            $toolkit['constraint'],
                            $toolkit['status'],
                        );
                    }
                }

                return ToolResult::success($output);
            },
        );
    }

    private function disableTool(): ToolInterface
    {
        return new Tool(
            name: 'space_disable',
            description: <<<'DESC'
                Disable a skill or toolkit without permanently removing it.

                - Skills: renamed to .disabled suffix. Immediate effect.
                - Toolkits: removed via Composer but constraint saved for re-enablement. Requires restart.
                DESC,
            parameters: [
                new StringParameter('name', 'Skill name or toolkit vendor/package to disable.', required: true),
            ],
            callback: function (array $input): ToolResult {
                $name = trim((string) ($input['name'] ?? ''));
                if ($name === '') {
                    return ToolResult::error('Name is required.');
                }

                $isToolkit = str_contains($name, '/');

                if ($isToolkit && SpaceRegistry::isExcluded($name)) {
                    return ToolResult::error(
                        "'{$name}' is a core Coqui toolkit and cannot be disabled.",
                    );
                }

                try {
                    if ($isToolkit) {
                        $result = $this->toolkitInstaller->disable($name);

                        return ToolResult::success(
                            "Toolkit '{$result['package']}' disabled.\n\n" . $result['message'],
                        );
                    }

                    $result = $this->skillInstaller->disable($name);

                    return ToolResult::success(
                        "Skill '{$result['name']}' disabled at {$result['path']}",
                    );
                } catch (\Throwable $e) {
                    return ToolResult::error("Disable failed: {$e->getMessage()}");
                }
            },
        );
    }

    private function enableTool(): ToolInterface
    {
        return new Tool(
            name: 'space_enable',
            description: <<<'DESC'
                Re-enable a previously disabled skill or toolkit.

                - Skills: removes .disabled suffix. Immediate effect.
                - Toolkits: re-installs from saved constraint. Requires restart.
                DESC,
            parameters: [
                new StringParameter('name', 'Skill name or toolkit vendor/package to enable.', required: true),
            ],
            callback: function (array $input): ToolResult {
                $name = trim((string) ($input['name'] ?? ''));
                if ($name === '') {
                    return ToolResult::error('Name is required.');
                }

                $isToolkit = str_contains($name, '/');

                if ($isToolkit && SpaceRegistry::isExcluded($name)) {
                    return ToolResult::error(
                        "'{$name}' is a core Coqui toolkit and cannot be managed through the Space Manager.",
                    );
                }

                try {
                    if ($isToolkit) {
                        $result = $this->toolkitInstaller->enable($name);

                        return ToolResult::success(
                            "Toolkit '{$result['package']}' re-enabled.\n\n" . $result['message'],
                        );
                    }

                    $result = $this->skillInstaller->enable($name);

                    return ToolResult::success(
                        "Skill '{$result['name']}' enabled at {$result['path']}",
                    );
                } catch (\Throwable $e) {
                    return ToolResult::error("Enable failed: {$e->getMessage()}");
                }
            },
        );
    }

    private function removeTool(): ToolInterface
    {
        return new Tool(
            name: 'space_remove',
            description: <<<'DESC'
                Remove an installed skill or toolkit.

                - Skills: purge=false (default) disables, purge=true permanently deletes.
                - Toolkits: always fully removed via Composer (purge flag ignored). Requires restart.
                DESC,
            parameters: [
                new StringParameter('name', 'Skill name or toolkit vendor/package to remove.', required: true),
                new BoolParameter('purge', 'For skills: permanently delete files if true. Default: false (disable only).', required: false),
            ],
            callback: function (array $input): ToolResult {
                $name = trim((string) ($input['name'] ?? ''));
                if ($name === '') {
                    return ToolResult::error('Name is required.');
                }

                $purge = (bool) ($input['purge'] ?? false);
                $isToolkit = str_contains($name, '/');

                if ($isToolkit && SpaceRegistry::isExcluded($name)) {
                    return ToolResult::error(
                        "'{$name}' is a core Coqui toolkit and cannot be removed.",
                    );
                }

                try {
                    if ($isToolkit) {
                        $result = $this->toolkitInstaller->remove($name);

                        return ToolResult::success(
                            "Toolkit '{$result['package']}' removed.\n\n" . $result['message'],
                        );
                    }

                    $result = $this->skillInstaller->remove($name, $purge);
                    $verb = $purge ? 'purged' : 'disabled';

                    return ToolResult::success(
                        "Skill '{$result['name']}' {$verb}. Path: {$result['path']}",
                    );
                } catch (\Throwable $e) {
                    return ToolResult::error("Remove failed: {$e->getMessage()}");
                }
            },
        );
    }

    private function starTool(): ToolInterface
    {
        return new Tool(
            name: 'space_star',
            description: 'Star or unstar a skill on Coqui Space. Requires authentication.',
            parameters: [
                new StringParameter('slug', 'Skill slug to star or unstar.', required: true),
                new EnumParameter('action', 'Whether to star or unstar.', ['star', 'unstar'], required: false),
            ],
            callback: function (array $input): ToolResult {
                $slug = trim((string) ($input['slug'] ?? ''));
                if ($slug === '') {
                    return ToolResult::error('Slug is required.');
                }

                $action = (string) ($input['action'] ?? 'star');

                try {
                    if ($action === 'unstar') {
                        $result = $this->client->unstarSkill($slug);

                        if ($result['alreadyUnstarred']) {
                            return ToolResult::success("Skill '{$slug}' was not starred.");
                        }

                        return ToolResult::success("Removed star from skill '{$slug}'.");
                    }

                    $result = $this->client->starSkill($slug);

                    if ($result['alreadyStarred']) {
                        return ToolResult::success("Skill '{$slug}' was already starred.");
                    }

                    return ToolResult::success("Starred skill '{$slug}' ⭐");
                } catch (\Throwable $e) {
                    return ToolResult::error("Star operation failed: {$e->getMessage()}");
                }
            },
        );
    }

    // ---------------------------------------------------------------
    //  Search Formatters
    // ---------------------------------------------------------------

    private function formatSkillSearchResults(string $query, int $limit): string
    {
        $result = $this->client->searchSkills($query, $limit);
        $items = $result['items'];

        if ($items === []) {
            return "### Skills\n\nNo skills found.\n\n";
        }

        $output = "### Skills";
        if ($result['total'] !== null) {
            $output .= " ({$result['total']} total)";
        }
        $output .= "\n\n";

        $output .= "| # | Slug | Name | Description | Verified |\n";
        $output .= "|---|------|------|-------------|----------|\n";

        foreach ($items as $index => $item) {
            $slug = (string) ($item['slug'] ?? 'unknown');
            $name = (string) ($item['displayName'] ?? $slug);
            $desc = $this->truncate((string) ($item['summary'] ?? $item['description'] ?? ''), 60);
            $verified = ($item['verified_publisher'] ?? false) ? '✓' : '⚠';

            $output .= sprintf(
                "| %d | %s | %s | %s | %s |\n",
                $index + 1,
                $slug,
                str_replace('|', '\\|', $name),
                str_replace('|', '\\|', $desc),
                $verified,
            );
        }

        if ($result['nextCursor'] !== null) {
            $output .= "\n*More results available — use cursor for pagination.*\n";
        }

        $output .= "\n";

        return $output;
    }

    private function formatToolkitSearchResults(string $query, int $limit): string
    {
        $result = $this->client->searchToolkits($query, $limit);
        $items = $result['items'];

        if ($items === []) {
            return "### Toolkits\n\nNo toolkits found.\n\n";
        }

        $output = "### Toolkits ({$result['total']} total)\n\n";

        $output .= "| # | Package | Downloads | Description | Verified |\n";
        $output .= "|---|---------|-----------|-------------|----------|\n";

        foreach ($items as $index => $item) {
            $name = (string) ($item['name'] ?? 'unknown');
            $desc = $this->truncate((string) ($item['description'] ?? ''), 60);
            $downloads = number_format((int) ($item['downloads'] ?? 0));
            $verified = ($item['verified_publisher'] ?? false) ? '✓' : '⚠';

            $output .= sprintf(
                "| %d | %s | %s | %s | %s |\n",
                $index + 1,
                $name,
                $downloads,
                str_replace('|', '\\|', $desc),
                $verified,
            );
        }

        if ($result['next'] !== null) {
            $output .= "\n*More results available — use page parameter for pagination.*\n";
        }

        $output .= "\n";

        return $output;
    }

    // ---------------------------------------------------------------
    //  Verification Check
    // ---------------------------------------------------------------

    /**
     * Check verified publisher status and return a warning string if unverified.
     */
    private function checkVerifiedStatus(string $name, bool $isToolkit): string
    {
        try {
            if ($isToolkit) {
                $data = $this->client->toolkitDetails($name);
                $verified = (bool) ($data['package']['verified_publisher'] ?? false);
            } else {
                $data = $this->client->skillDetails($name);
                $verified = (bool) ($data['skill']['verified_publisher'] ?? false);
            }

            if (!$verified) {
                return "**⚠ UNVERIFIED PUBLISHER**\n"
                    . "This content has not been verified by the Coqui team. "
                    . "Only install if you trust the source.\n\n";
            }
        } catch (\Throwable) {
            // Verification check is best-effort — don't block install
            return "**⚠ VERIFICATION UNKNOWN**\n"
                . "Could not verify publisher status. Proceed with caution.\n\n";
        }

        return '';
    }

    // ---------------------------------------------------------------
    //  Credential Resolvers (hot-reload compatible)
    // ---------------------------------------------------------------

    private function resolveBaseUrl(): string
    {
        if ($this->baseUrl !== '') {
            return $this->baseUrl;
        }

        $env = getenv('COQUI_SPACE_URL');

        return ($env !== false && $env !== '') ? rtrim($env, '/') : SpaceRegistry::DEFAULT_BASE_URL;
    }

    private function resolveUsername(): string
    {
        if ($this->username !== '') {
            return $this->username;
        }

        $env = getenv('COQUI_SPACE_USERNAME');

        return $env !== false ? $env : '';
    }

    private function resolveAppPassword(): string
    {
        if ($this->appPassword !== '') {
            return $this->appPassword;
        }

        $env = getenv('COQUI_SPACE_APP_PASSWORD');

        return $env !== false ? $env : '';
    }

    // ---------------------------------------------------------------
    //  Path Resolvers
    // ---------------------------------------------------------------

    private function resolveWorkspacePath(): string
    {
        $workspacePath = getenv('COQUI_WORKSPACE_PATH');
        if (is_string($workspacePath) && $workspacePath !== '') {
            return rtrim($workspacePath, '/');
        }

        $cwd = getcwd();
        if ($cwd !== false && is_dir($cwd . '/.workspace')) {
            return $cwd . '/.workspace';
        }

        $root = $cwd !== false ? $cwd : __DIR__;
        $candidate = $this->findNearestWorkspaceDir($root);

        return $candidate;
    }

    private function resolveSkillsDirectory(): string
    {
        return $this->resolveWorkspacePath() . '/skills';
    }

    private function findNearestWorkspaceDir(string $start): string
    {
        $current = realpath($start) ?: $start;

        while (true) {
            $workspace = $current . '/.workspace';
            if (is_dir($workspace)) {
                return $workspace;
            }

            $parent = dirname($current);
            if ($parent === $current) {
                return $start . '/.workspace';
            }

            $current = $parent;
        }
    }

    // ---------------------------------------------------------------
    //  Utilities
    // ---------------------------------------------------------------

    private function truncate(string $value, int $max): string
    {
        if (mb_strlen($value) <= $max) {
            return $value;
        }

        return mb_substr($value, 0, $max - 1) . '…';
    }

    private static function env(string $name): string
    {
        $value = getenv($name);

        return $value !== false ? $value : '';
    }
}

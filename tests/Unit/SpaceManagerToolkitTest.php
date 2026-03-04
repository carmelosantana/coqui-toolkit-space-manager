<?php

declare(strict_types=1);

use CoquiBot\Toolkits\SpaceManager\SpaceManagerToolkit;
use CarmeloSantana\PHPAgents\Contract\ToolkitInterface;
use CarmeloSantana\PHPAgents\Tool\ToolResult;
use CarmeloSantana\PHPAgents\Enum\ToolResultStatus;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

function createToolkit(array $responses = []): SpaceManagerToolkit
{
    $mockClient = new MockHttpClient($responses, 'https://test.api/wp-json/coqui/v1');

    return new SpaceManagerToolkit(
        username: 'testuser',
        appPassword: 'testpass',
        baseUrl: 'https://test.api/wp-json/coqui/v1',
        httpClient: $mockClient,
    );
}

function findTool(SpaceManagerToolkit $toolkit, string $name): ?\CarmeloSantana\PHPAgents\Contract\ToolInterface
{
    foreach ($toolkit->tools() as $tool) {
        if ($tool->name() === $name) {
            return $tool;
        }
    }

    return null;
}

// ---------------------------------------------------------------
//  Contract Tests
// ---------------------------------------------------------------

test('implements ToolkitInterface', function () {
    $toolkit = createToolkit();

    expect($toolkit)->toBeInstanceOf(ToolkitInterface::class);
});

test('tools returns all 10 tools', function () {
    $toolkit = createToolkit();
    $tools = $toolkit->tools();

    expect($tools)->toHaveCount(10);

    $names = array_map(fn($t) => $t->name(), $tools);

    expect($names)->toContain('space_search');
    expect($names)->toContain('space_skill_details');
    expect($names)->toContain('space_toolkit_details');
    expect($names)->toContain('space_install');
    expect($names)->toContain('space_update');
    expect($names)->toContain('space_installed');
    expect($names)->toContain('space_disable');
    expect($names)->toContain('space_enable');
    expect($names)->toContain('space_remove');
    expect($names)->toContain('space_star');
});

test('guidelines returns non-empty string', function () {
    $toolkit = createToolkit();

    $guidelines = $toolkit->guidelines();

    expect($guidelines)->toBeString();
    expect($guidelines)->toContain('Coqui Space');
    expect($guidelines)->toContain('space_search');
});

test('fromEnv creates toolkit instance', function () {
    // Set env vars for test
    putenv('COQUI_SPACE_USERNAME=envuser');
    putenv('COQUI_SPACE_APP_PASSWORD=envpass');
    putenv('COQUI_SPACE_URL=https://custom.api/wp-json/coqui/v1');

    $toolkit = SpaceManagerToolkit::fromEnv();

    expect($toolkit)->toBeInstanceOf(SpaceManagerToolkit::class);
    expect($toolkit->tools())->toHaveCount(10);

    putenv('COQUI_SPACE_USERNAME');
    putenv('COQUI_SPACE_APP_PASSWORD');
    putenv('COQUI_SPACE_URL');
});

// ---------------------------------------------------------------
//  Tool Name + Description Tests
// ---------------------------------------------------------------

test('all tools have descriptions', function () {
    $toolkit = createToolkit();

    foreach ($toolkit->tools() as $tool) {
        expect($tool->description())->toBeString()->not->toBeEmpty(
            "Tool '{$tool->name()}' is missing description",
        );
    }
});

// ---------------------------------------------------------------
//  Search Tool Tests
// ---------------------------------------------------------------

test('space_search returns error for empty query', function () {
    $toolkit = createToolkit();
    $tool = findTool($toolkit, 'space_search');

    $result = $tool->execute(['query' => '']);

    expect($result->status)->toBe(ToolResultStatus::Error);
    expect($result->content)->toContain('required');
});

test('space_search returns formatted results', function () {
    $toolkit = createToolkit([
        // searchSkills response
        new MockResponse(json_encode([
            'results' => [
                ['slug' => 'code-reviewer', 'displayName' => 'Code Reviewer', 'summary' => 'Reviews code', 'verified_publisher' => true],
            ],
            'total' => 1,
        ]), ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]),
        // searchToolkits response
        new MockResponse(json_encode([
            'results' => [
                ['name' => 'coquibot/coqui-toolkit-brave-search', 'description' => 'Search', 'downloads' => 50, 'verified_publisher' => false],
            ],
            'total' => 1,
        ]), ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]),
    ]);

    $tool = findTool($toolkit, 'space_search');
    $result = $tool->execute(['query' => 'code', 'type' => 'all']);

    expect($result->status)->toBe(ToolResultStatus::Success);
    expect($result->content)->toContain('Code Reviewer');
    expect($result->content)->toContain('coquibot/coqui-toolkit-brave-search');
});

// ---------------------------------------------------------------
//  Skill Details Tool Tests
// ---------------------------------------------------------------

test('space_skill_details returns error for empty slug', function () {
    $toolkit = createToolkit();
    $tool = findTool($toolkit, 'space_skill_details');

    $result = $tool->execute(['slug' => '']);

    expect($result->status)->toBe(ToolResultStatus::Error);
});

test('space_skill_details shows unverified warning', function () {
    $toolkit = createToolkit([
        new MockResponse(json_encode([
            'skill' => ['slug' => 'test-skill', 'displayName' => 'Test', 'summary' => 'A test', 'verified_publisher' => false, 'status' => 'published'],
            'latestVersion' => ['version' => '1.0.0'],
            'owner' => ['handle' => 'testuser'],
        ]), ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]),
    ]);

    $tool = findTool($toolkit, 'space_skill_details');
    $result = $tool->execute(['slug' => 'test-skill']);

    expect($result->status)->toBe(ToolResultStatus::Success);
    expect($result->content)->toContain('UNVERIFIED');
    expect($result->content)->toContain('1.0.0');
});

// ---------------------------------------------------------------
//  Toolkit Details Tool Tests
// ---------------------------------------------------------------

test('space_toolkit_details rejects invalid package format', function () {
    $toolkit = createToolkit();
    $tool = findTool($toolkit, 'space_toolkit_details');

    $result = $tool->execute(['package' => 'no-slash']);

    expect($result->status)->toBe(ToolResultStatus::Error);
    expect($result->content)->toContain('vendor/package');
});

test('space_toolkit_details rejects excluded packages', function () {
    $toolkit = createToolkit();
    $tool = findTool($toolkit, 'space_toolkit_details');

    $result = $tool->execute(['package' => 'coquibot/coqui-toolkit-composer']);

    expect($result->status)->toBe(ToolResultStatus::Error);
    expect($result->content)->toContain('core Coqui toolkit');
});

// ---------------------------------------------------------------
//  Install Tool Tests
// ---------------------------------------------------------------

test('space_install rejects empty name', function () {
    $toolkit = createToolkit();
    $tool = findTool($toolkit, 'space_install');

    $result = $tool->execute(['name' => '']);

    expect($result->status)->toBe(ToolResultStatus::Error);
});

test('space_install rejects excluded toolkit packages', function () {
    $toolkit = createToolkit();
    $tool = findTool($toolkit, 'space_install');

    $result = $tool->execute(['name' => 'coquibot/coqui-toolkit-space-manager']);

    expect($result->status)->toBe(ToolResultStatus::Error);
    expect($result->content)->toContain('core Coqui toolkit');
});

// ---------------------------------------------------------------
//  Star Tool Tests
// ---------------------------------------------------------------

test('space_star rejects empty slug', function () {
    $toolkit = createToolkit();
    $tool = findTool($toolkit, 'space_star');

    $result = $tool->execute(['slug' => '']);

    expect($result->status)->toBe(ToolResultStatus::Error);
});

test('space_star stars a skill', function () {
    $toolkit = createToolkit([
        new MockResponse(json_encode(['ok' => true, 'starred' => true, 'alreadyStarred' => false]), [
            'http_code' => 200,
            'response_headers' => ['content-type' => 'application/json'],
        ]),
    ]);

    $tool = findTool($toolkit, 'space_star');
    $result = $tool->execute(['slug' => 'code-reviewer']);

    expect($result->status)->toBe(ToolResultStatus::Success);
    expect($result->content)->toContain('Starred');
});

test('space_star unstars a skill', function () {
    $toolkit = createToolkit([
        new MockResponse(json_encode(['ok' => true, 'unstarred' => true, 'alreadyUnstarred' => false]), [
            'http_code' => 200,
            'response_headers' => ['content-type' => 'application/json'],
        ]),
    ]);

    $tool = findTool($toolkit, 'space_star');
    $result = $tool->execute(['slug' => 'code-reviewer', 'action' => 'unstar']);

    expect($result->status)->toBe(ToolResultStatus::Success);
    expect($result->content)->toContain('Removed star');
});

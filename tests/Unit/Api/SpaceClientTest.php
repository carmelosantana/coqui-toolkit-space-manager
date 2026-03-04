<?php

declare(strict_types=1);

use CoquiBot\Toolkits\SpaceManager\Api\SpaceClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

function createClient(array $responses, string $baseUrl = 'https://test.api/wp-json/coqui/v1'): SpaceClient
{
    $mockClient = new MockHttpClient($responses, $baseUrl);

    return new SpaceClient(
        urlResolver: static fn(): string => $baseUrl,
        usernameResolver: static fn(): string => 'testuser',
        appPasswordResolver: static fn(): string => 'testpass',
        httpClient: $mockClient,
    );
}

function jsonResponse(array $data, int $status = 200, array $headers = []): MockResponse
{
    return new MockResponse(
        json_encode($data, JSON_THROW_ON_ERROR),
        array_merge(['http_code' => $status, 'response_headers' => ['content-type' => 'application/json']], $headers),
    );
}

// ---------------------------------------------------------------
//  Skill Endpoints
// ---------------------------------------------------------------

test('searchSkills returns items with total and cursor', function () {
    $client = createClient([
        jsonResponse([
            'results' => [
                ['slug' => 'code-reviewer', 'displayName' => 'Code Reviewer'],
                ['slug' => 'security-auditor', 'displayName' => 'Security Auditor'],
            ],
            'total' => 2,
            'nextCursor' => null,
        ]),
    ]);

    $result = $client->searchSkills('code');

    expect($result['items'])->toHaveCount(2);
    expect($result['items'][0]['slug'])->toBe('code-reviewer');
    expect($result['total'])->toBe(2);
    expect($result['nextCursor'])->toBeNull();
});

test('searchSkills handles empty results', function () {
    $client = createClient([
        jsonResponse(['results' => [], 'total' => 0]),
    ]);

    $result = $client->searchSkills('nonexistent');

    expect($result['items'])->toBe([]);
    expect($result['total'])->toBe(0);
});

test('listSkills returns items with cursor', function () {
    $client = createClient([
        jsonResponse([
            'items' => [
                ['slug' => 'skill-a'],
                ['slug' => 'skill-b'],
            ],
            'nextCursor' => 'abc123',
        ]),
    ]);

    $result = $client->listSkills(limit: 2);

    expect($result['items'])->toHaveCount(2);
    expect($result['nextCursor'])->toBe('abc123');
});

test('skillDetails returns full metadata', function () {
    $client = createClient([
        jsonResponse([
            'skill' => ['slug' => 'code-reviewer', 'displayName' => 'Code Reviewer'],
            'latestVersion' => ['version' => '1.0.0'],
            'owner' => ['handle' => 'coquibot'],
        ]),
    ]);

    $result = $client->skillDetails('code-reviewer');

    expect($result['skill']['slug'])->toBe('code-reviewer');
    expect($result['latestVersion']['version'])->toBe('1.0.0');
});

test('skillFile returns decoded plain text', function () {
    $client = createClient([
        new MockResponse('# Test Skill\n\nDo the thing.', [
            'http_code' => 200,
            'response_headers' => ['content-type' => 'text/plain'],
        ]),
    ]);

    $result = $client->skillFile('test-skill');

    expect($result)->toContain('Test Skill');
});

test('skillFile decodes JSON-encoded string', function () {
    $content = '"---\nname: test\n---\n\nInstructions"';
    $client = createClient([
        new MockResponse($content, [
            'http_code' => 200,
            'response_headers' => ['content-type' => 'application/json'],
        ]),
    ]);

    $result = $client->skillFile('test-skill');

    expect($result)->toContain('Instructions');
});

test('downloadSkillArchive returns bytes and filename', function () {
    $zipBytes = str_repeat("\x00", 100); // Fake ZIP bytes
    $client = createClient([
        new MockResponse($zipBytes, [
            'http_code' => 200,
            'response_headers' => [
                'content-type' => 'application/zip',
                'content-disposition' => 'attachment; filename="test-skill.zip"',
            ],
        ]),
    ]);

    $result = $client->downloadSkillArchive('test-skill');

    expect($result['bytes'])->toHaveLength(100);
    expect($result['suggestedFilename'])->toBe('test-skill.zip');
});

test('downloadSkillArchive uses slug as fallback filename', function () {
    $zipBytes = str_repeat("\x00", 50);
    $client = createClient([
        new MockResponse($zipBytes, [
            'http_code' => 200,
            'response_headers' => ['content-type' => 'application/zip'],
        ]),
    ]);

    $result = $client->downloadSkillArchive('my-skill');

    expect($result['suggestedFilename'])->toBe('my-skill.zip');
});

// ---------------------------------------------------------------
//  Toolkit Endpoints
// ---------------------------------------------------------------

test('searchToolkits filters excluded packages', function () {
    $client = createClient([
        jsonResponse([
            'results' => [
                ['name' => 'coquibot/coqui-toolkit-brave-search', 'description' => 'Brave'],
                ['name' => 'coquibot/coqui-toolkit-composer', 'description' => 'Composer (excluded)'],
                ['name' => 'coquibot/coqui-toolkit-browser', 'description' => 'Browser'],
            ],
            'total' => 3,
        ]),
    ]);

    $result = $client->searchToolkits('coqui');

    expect($result['items'])->toHaveCount(2);
    expect($result['items'][0]['name'])->toBe('coquibot/coqui-toolkit-brave-search');
    expect($result['items'][1]['name'])->toBe('coquibot/coqui-toolkit-browser');
});

test('toolkitDetails returns package metadata', function () {
    $client = createClient([
        jsonResponse([
            'package' => [
                'name' => 'coquibot/coqui-toolkit-brave-search',
                'description' => 'Brave Search ',
                'repository' => 'https://github.com/test/repo',
            ],
        ]),
    ]);

    $result = $client->toolkitDetails('coquibot/coqui-toolkit-brave-search');

    expect($result['package']['name'])->toBe('coquibot/coqui-toolkit-brave-search');
});

test('toolkitDetails throws on invalid package format', function () {
    $client = createClient([]);

    $client->toolkitDetails('no-slash');
})->throws(\InvalidArgumentException::class, 'vendor/package format');

test('popularToolkits filters excluded packages', function () {
    $client = createClient([
        jsonResponse([
            'packages' => [
                ['name' => 'coquibot/coqui-toolkit-packagist', 'downloads' => 100],
                ['name' => 'coquibot/coqui-toolkit-browser', 'downloads' => 50],
            ],
            'total' => 2,
        ]),
    ]);

    $result = $client->popularToolkits();

    expect($result['items'])->toHaveCount(1);
    expect($result['items'][0]['name'])->toBe('coquibot/coqui-toolkit-browser');
});

// ---------------------------------------------------------------
//  Authenticated Endpoints
// ---------------------------------------------------------------

test('starSkill returns structured result', function () {
    $client = createClient([
        jsonResponse(['ok' => true, 'starred' => true, 'alreadyStarred' => false]),
    ]);

    $result = $client->starSkill('code-reviewer');

    expect($result['ok'])->toBeTrue();
    expect($result['starred'])->toBeTrue();
    expect($result['alreadyStarred'])->toBeFalse();
});

test('unstarSkill returns structured result', function () {
    $client = createClient([
        jsonResponse(['ok' => true, 'unstarred' => true, 'alreadyUnstarred' => false]),
    ]);

    $result = $client->unstarSkill('code-reviewer');

    expect($result['ok'])->toBeTrue();
    expect($result['unstarred'])->toBeTrue();
});

test('me returns user profile', function () {
    $client = createClient([
        jsonResponse([
            'username' => 'testuser',
            'email' => 'test@example.com',
            'role' => 'subscriber',
        ]),
    ]);

    $result = $client->me();

    expect($result['username'])->toBe('testuser');
    expect($result['role'])->toBe('subscriber');
});

test('authenticated request throws when no credentials', function () {
    $client = new SpaceClient(
        urlResolver: static fn(): string => 'https://test.api/wp-json/coqui/v1',
        usernameResolver: static fn(): string => '',
        appPasswordResolver: static fn(): string => '',
        httpClient: new MockHttpClient([]),
    );

    $client->starSkill('test');
})->throws(\RuntimeException::class, 'Authentication required');

// ---------------------------------------------------------------
//  Error Handling
// ---------------------------------------------------------------

test('get request throws RuntimeException on API error', function () {
    $client = createClient([
        new MockResponse(json_encode(['message' => 'Not Found']), ['http_code' => 404]),
    ]);

    $client->skillDetails('nonexistent');
})->throws(\RuntimeException::class, 'Not Found');

test('get request throws on invalid JSON', function () {
    $client = createClient([
        new MockResponse('not json', ['http_code' => 200]),
    ]);

    $client->skillDetails('test');
})->throws(\RuntimeException::class, 'invalid JSON');

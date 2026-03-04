<?php

declare(strict_types=1);

use CoquiBot\Toolkits\SpaceManager\Config\SpaceRegistry;
use CoquiBot\Toolkits\SpaceManager\Installer\SkillInstaller;
use CoquiBot\Toolkits\SpaceManager\Api\SpaceClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

// ---------------------------------------------------------------
//  Helpers
// ---------------------------------------------------------------

function createSkillWorkspace(): string
{
    $dir = sys_get_temp_dir() . '/space-manager-test-' . uniqid();
    mkdir($dir, 0755, true);

    return $dir;
}

function cleanupDir(string $dir): void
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

function createFakeSkillZip(string $skillName = 'test-skill', string $content = "---\nname: test-skill\n---\n\n# Instructions\n\nDo the thing.\n"): string
{
    $tmpFile = tempnam(sys_get_temp_dir(), 'skill-zip-');

    $zip = new ZipArchive();
    if ($zip->open($tmpFile, ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Failed to create test ZIP');
    }

    $zip->addFromString($skillName . '/SKILL.md', $content);
    $zip->close();

    return $tmpFile;
}

function createMockClient(array $responses = []): SpaceClient
{
    $mockHttp = new MockHttpClient($responses, 'https://test.api/wp-json/coqui/v1');

    return new SpaceClient(
        urlResolver: static fn(): string => 'https://test.api/wp-json/coqui/v1',
        usernameResolver: static fn(): string => 'testuser',
        appPasswordResolver: static fn(): string => 'testpass',
        httpClient: $mockHttp,
    );
}

// ---------------------------------------------------------------
//  List Tests
// ---------------------------------------------------------------

test('listInstalled returns empty array when no skills exist', function () {
    $dir = createSkillWorkspace();

    $installer = new SkillInstaller(
        client: createMockClient(),
        skillsDirectory: $dir,
    );

    expect($installer->listInstalled())->toBe([]);

    cleanupDir($dir);
});

test('listInstalled returns managed and unmanaged skills', function () {
    $dir = createSkillWorkspace();

    // Create a managed skill
    mkdir($dir . '/managed-skill', 0755, true);
    file_put_contents($dir . '/managed-skill/SKILL.md', "---\nname: managed-skill\n---\n\nContent");
    file_put_contents(
        $dir . '/managed-skill/' . SpaceRegistry::ORIGIN_FILE,
        json_encode(['source' => 'coqui-space', 'slug' => 'managed-skill', 'version' => '1.0.0']),
    );

    // Create an unmanaged skill
    mkdir($dir . '/local-skill', 0755, true);
    file_put_contents($dir . '/local-skill/SKILL.md', "---\nname: local-skill\n---\n\nContent");

    $installer = new SkillInstaller(
        client: createMockClient(),
        skillsDirectory: $dir,
    );

    $skills = $installer->listInstalled();

    expect($skills)->toHaveCount(2);

    $managed = array_values(array_filter($skills, fn($s) => $s['source'] === 'coqui-space'));
    $local = array_values(array_filter($skills, fn($s) => $s['source'] === 'local'));

    expect($managed)->toHaveCount(1);
    expect($managed[0]['name'])->toBe('managed-skill');
    expect($managed[0]['version'])->toBe('1.0.0');

    expect($local)->toHaveCount(1);
    expect($local[0]['name'])->toBe('local-skill');
    expect($local[0]['version'])->toBeNull();

    cleanupDir($dir);
});

test('listInstalled detects disabled skills', function () {
    $dir = createSkillWorkspace();

    mkdir($dir . '/my-skill.disabled', 0755, true);
    file_put_contents($dir . '/my-skill.disabled/SKILL.md', "---\nname: my-skill\n---\n\nContent");
    file_put_contents(
        $dir . '/my-skill.disabled/' . SpaceRegistry::ORIGIN_FILE,
        json_encode(['source' => 'coqui-space', 'slug' => 'my-skill']),
    );

    $installer = new SkillInstaller(
        client: createMockClient(),
        skillsDirectory: $dir,
    );

    $skills = $installer->listInstalled();

    expect($skills)->toHaveCount(1);
    expect($skills[0]['name'])->toBe('my-skill');
    expect($skills[0]['status'])->toBe('disabled');

    cleanupDir($dir);
});

// ---------------------------------------------------------------
//  Disable / Enable Tests
// ---------------------------------------------------------------

test('disable renames skill directory to .disabled', function () {
    $dir = createSkillWorkspace();
    mkdir($dir . '/my-skill', 0755, true);
    file_put_contents($dir . '/my-skill/SKILL.md', 'content');

    $installer = new SkillInstaller(
        client: createMockClient(),
        skillsDirectory: $dir,
    );

    $result = $installer->disable('my-skill');

    expect($result['status'])->toBe('disabled');
    expect(is_dir($dir . '/my-skill'))->toBeFalse();
    expect(is_dir($dir . '/my-skill.disabled'))->toBeTrue();

    cleanupDir($dir);
});

test('disable throws when skill not found', function () {
    $dir = createSkillWorkspace();

    $installer = new SkillInstaller(
        client: createMockClient(),
        skillsDirectory: $dir,
    );

    $installer->disable('nonexistent');

    cleanupDir($dir);
})->throws(\RuntimeException::class, 'not installed');

test('enable renames .disabled directory back', function () {
    $dir = createSkillWorkspace();
    mkdir($dir . '/my-skill.disabled', 0755, true);
    file_put_contents($dir . '/my-skill.disabled/SKILL.md', 'content');

    $installer = new SkillInstaller(
        client: createMockClient(),
        skillsDirectory: $dir,
    );

    $result = $installer->enable('my-skill');

    expect($result['status'])->toBe('enabled');
    expect(is_dir($dir . '/my-skill'))->toBeTrue();
    expect(is_dir($dir . '/my-skill.disabled'))->toBeFalse();

    cleanupDir($dir);
});

test('enable throws when disabled skill not found', function () {
    $dir = createSkillWorkspace();

    $installer = new SkillInstaller(
        client: createMockClient(),
        skillsDirectory: $dir,
    );

    $installer->enable('nonexistent');

    cleanupDir($dir);
})->throws(\RuntimeException::class, 'not found');

// ---------------------------------------------------------------
//  Remove Tests
// ---------------------------------------------------------------

test('remove without purge disables skill', function () {
    $dir = createSkillWorkspace();
    mkdir($dir . '/my-skill', 0755, true);
    file_put_contents($dir . '/my-skill/SKILL.md', 'content');

    $installer = new SkillInstaller(
        client: createMockClient(),
        skillsDirectory: $dir,
    );

    $result = $installer->remove('my-skill', purge: false);

    expect($result['status'])->toBe('disabled');
    expect(is_dir($dir . '/my-skill.disabled'))->toBeTrue();

    cleanupDir($dir);
});

test('remove with purge deletes directory', function () {
    $dir = createSkillWorkspace();
    mkdir($dir . '/my-skill', 0755, true);
    file_put_contents($dir . '/my-skill/SKILL.md', 'content');

    $installer = new SkillInstaller(
        client: createMockClient(),
        skillsDirectory: $dir,
    );

    $result = $installer->remove('my-skill', purge: true);

    expect($result['status'])->toBe('purged');
    expect(is_dir($dir . '/my-skill'))->toBeFalse();
    expect(is_dir($dir . '/my-skill.disabled'))->toBeFalse();

    cleanupDir($dir);
});

test('remove throws for nonexistent skill', function () {
    $dir = createSkillWorkspace();

    $installer = new SkillInstaller(
        client: createMockClient(),
        skillsDirectory: $dir,
    );

    $installer->remove('nonexistent');

    cleanupDir($dir);
})->throws(\RuntimeException::class, 'not found');

// ---------------------------------------------------------------
//  Install Tests
// ---------------------------------------------------------------

test('install extracts skill ZIP to skills directory', function () {
    $dir = createSkillWorkspace();
    $zipPath = createFakeSkillZip('test-skill');
    $zipBytes = file_get_contents($zipPath);
    unlink($zipPath);

    // Mock the download response
    $client = createMockClient([
        // downloadSkillArchive response
        new MockResponse($zipBytes, [
            'http_code' => 200,
            'response_headers' => [
                'Content-Type' => 'application/zip',
                'Content-Disposition' => 'attachment; filename="test-skill.zip"',
            ],
        ]),
        // skillDetails for version resolution
        new MockResponse(json_encode([
            'skill' => ['slug' => 'test-skill'],
            'latestVersion' => ['version' => '1.0.0'],
        ]), [
            'http_code' => 200,
            'response_headers' => ['Content-Type' => 'application/json'],
        ]),
    ]);

    $installer = new SkillInstaller(
        client: $client,
        skillsDirectory: $dir,
    );

    $result = $installer->install('test-skill');

    expect($result['name'])->toBe('test-skill');
    expect($result['status'])->toBe('installed');
    expect(is_dir($result['path']))->toBeTrue();
    expect(is_file($result['path'] . '/SKILL.md'))->toBeTrue();
    expect(is_file($result['path'] . '/' . SpaceRegistry::ORIGIN_FILE))->toBeTrue();

    // Check origin metadata
    $metadata = json_decode(file_get_contents($result['path'] . '/' . SpaceRegistry::ORIGIN_FILE), true);
    expect($metadata['source'])->toBe('coqui-space');
    expect($metadata['slug'])->toBe('test-skill');

    cleanupDir($dir);
});

test('install throws when skill already exists without force', function () {
    $dir = createSkillWorkspace();
    mkdir($dir . '/test-skill', 0755, true);
    file_put_contents($dir . '/test-skill/SKILL.md', 'existing');

    $zipPath = createFakeSkillZip('test-skill');
    $zipBytes = file_get_contents($zipPath);
    unlink($zipPath);

    $client = createMockClient([
        new MockResponse($zipBytes, [
            'http_code' => 200,
            'response_headers' => ['Content-Type' => 'application/zip'],
        ]),
    ]);

    $installer = new SkillInstaller(
        client: $client,
        skillsDirectory: $dir,
    );

    $installer->install('test-skill');

    cleanupDir($dir);
})->throws(\RuntimeException::class, 'already exists');

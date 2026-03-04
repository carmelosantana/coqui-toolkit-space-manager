<?php

declare(strict_types=1);

namespace CoquiBot\Toolkits\SpaceManager\Api;

use CoquiBot\Toolkits\SpaceManager\Config\SpaceRegistry;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * HTTP client for the Coqui Space REST API (coqui.space).
 *
 * Supports both ClawHub-compatible skill endpoints and Packagist-compatible
 * toolkit endpoints. Uses closure-based credential resolution for hot-reload
 * support — after CredentialTool saves a value via putenv(), the next request
 * picks it up without restarting.
 *
 * Unauthenticated (read-only) methods work without credentials.
 * Authenticated methods (star, profile) require COQUI_SPACE_USERNAME and
 * COQUI_SPACE_APP_PASSWORD.
 */
final class SpaceClient
{
    private readonly HttpClientInterface $httpClient;

    /**
     * @param \Closure(): string $urlResolver       Resolves API base URL
     * @param \Closure(): string $usernameResolver   Resolves WordPress username
     * @param \Closure(): string $appPasswordResolver Resolves Application Password
     */
    public function __construct(
        private readonly \Closure $urlResolver,
        private readonly \Closure $usernameResolver,
        private readonly \Closure $appPasswordResolver,
        ?HttpClientInterface $httpClient = null,
    ) {
        $this->httpClient = $httpClient ?? HttpClient::create([
            'timeout' => 30,
            'headers' => [
                'User-Agent' => 'Coqui/1.0 (https://github.com/AgentCoqui/coqui)',
            ],
        ]);
    }

    // ---------------------------------------------------------------
    //  Skill Endpoints (ClawHub-compatible)
    // ---------------------------------------------------------------

    /**
     * Search skills by keyword.
     *
     * @return array{items: list<array<string, mixed>>, total: ?int, nextCursor: ?string}
     */
    public function searchSkills(string $query, int $limit = 10, ?string $cursor = null): array
    {
        $params = [
            'q' => $query,
            'limit' => max(1, min(50, $limit)),
        ];

        if ($cursor !== null && $cursor !== '') {
            $params['cursor'] = $cursor;
        }

        $data = $this->get('/search', $params);

        return [
            'items' => $data['results'] ?? [],
            'total' => $data['total'] ?? null,
            'nextCursor' => $data['nextCursor'] ?? $data['next_cursor'] ?? null,
        ];
    }

    /**
     * List skills with optional sort and tag filters.
     *
     * @return array{items: list<array<string, mixed>>, nextCursor: ?string}
     */
    public function listSkills(
        int $limit = 20,
        ?string $cursor = null,
        string $sort = 'updated',
        ?string $tags = null,
    ): array {
        $params = [
            'limit' => max(1, min(100, $limit)),
            'sort' => $sort,
        ];

        if ($cursor !== null && $cursor !== '') {
            $params['cursor'] = $cursor;
        }

        if ($tags !== null && $tags !== '') {
            $params['tags'] = $tags;
        }

        $data = $this->get('/skills', $params);

        return [
            'items' => $data['items'] ?? [],
            'nextCursor' => $data['nextCursor'] ?? null,
        ];
    }

    /**
     * Get full metadata for a single skill.
     *
     * @return array<string, mixed>
     */
    public function skillDetails(string $slug): array
    {
        return $this->get('/skills/' . rawurlencode($slug));
    }

    /**
     * Get version history for a skill.
     *
     * @return array{items: list<array<string, mixed>>, nextCursor: ?string}
     */
    public function skillVersions(string $slug, int $limit = 20, ?string $cursor = null): array
    {
        $params = ['limit' => max(1, min(100, $limit))];

        if ($cursor !== null && $cursor !== '') {
            $params['cursor'] = $cursor;
        }

        $data = $this->get('/skills/' . rawurlencode($slug) . '/versions', $params);

        return [
            'items' => $data['items'] ?? [],
            'nextCursor' => $data['nextCursor'] ?? null,
        ];
    }

    /**
     * Get the raw SKILL.md content for a skill.
     */
    public function skillFile(string $slug): string
    {
        $url = $this->buildUrl('/skills/' . rawurlencode($slug) . '/file');

        $response = $this->httpClient->request('GET', $url, [
            'headers' => ['Accept' => 'text/plain'],
        ]);

        try {
            $content = $response->getContent();

            // The API may return JSON-encoded string or plain text
            if (str_starts_with($content, '"') && str_ends_with($content, '"')) {
                $decoded = json_decode($content, true);
                if (is_string($decoded)) {
                    return $decoded;
                }
            }

            return $content;
        } catch (HttpExceptionInterface $e) {
            throw new \RuntimeException(
                "Failed to fetch skill file for '{$slug}': " . $this->extractErrorBody($e),
            );
        }
    }

    /**
     * Download a skill as a ZIP archive.
     *
     * @return array{bytes: string, suggestedFilename: string}
     */
    public function downloadSkillArchive(string $slug, ?string $version = null): array
    {
        $params = ['slug' => $slug];

        if ($version !== null && $version !== '') {
            $params['version'] = $version;
        }

        $url = $this->buildUrl('/download');

        $response = $this->httpClient->request('GET', $url, [
            'query' => $params,
            'headers' => ['Accept' => 'application/zip'],
        ]);

        try {
            $statusCode = $response->getStatusCode();
            if ($statusCode < 200 || $statusCode >= 300) {
                throw new \RuntimeException(
                    "Download failed for skill '{$slug}': HTTP {$statusCode}",
                );
            }

            $bytes = $response->getContent();

            // Try to extract filename from Content-Disposition header
            $headers = $response->getHeaders(false);
            $disposition = $headers['content-disposition'][0] ?? '';
            $filename = $this->extractFilenameFromDisposition($disposition)
                ?? $slug . '.zip';

            return [
                'bytes' => $bytes,
                'suggestedFilename' => $filename,
            ];
        } catch (HttpExceptionInterface $e) {
            throw new \RuntimeException(
                "Download failed for skill '{$slug}': " . $this->extractErrorBody($e),
            );
        }
    }

    // ---------------------------------------------------------------
    //  Toolkit Endpoints (Packagist-compatible)
    // ---------------------------------------------------------------

    /**
     * Search toolkits (Packagist-compatible format).
     *
     * @return array{items: list<array<string, mixed>>, total: int, next: ?string}
     */
    public function searchToolkits(string $query = '', int $perPage = 15, int $page = 1): array
    {
        $params = [
            'q' => $query,
            'per_page' => max(1, min(100, $perPage)),
        ];

        if ($page > 1) {
            $params['page'] = $page;
        }

        $data = $this->get('/search.json', $params);

        return [
            'items' => SpaceRegistry::filterExcluded($data['results'] ?? []),
            'total' => $data['total'] ?? 0,
            'next' => $data['next'] ?? null,
        ];
    }

    /**
     * Get popular toolkits sorted by downloads.
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function popularToolkits(int $perPage = 15, int $page = 1): array
    {
        $params = ['per_page' => max(1, min(100, $perPage))];

        if ($page > 1) {
            $params['page'] = $page;
        }

        $data = $this->get('/explore/popular.json', $params);

        return [
            'items' => SpaceRegistry::filterExcluded($data['packages'] ?? []),
            'total' => $data['total'] ?? 0,
        ];
    }

    /**
     * Get full Packagist-format metadata for a toolkit.
     *
     * @return array<string, mixed>
     */
    public function toolkitDetails(string $package): array
    {
        if (!str_contains($package, '/')) {
            throw new \InvalidArgumentException(
                "Package must be in vendor/package format, got: {$package}",
            );
        }

        return $this->get('/packages/' . $package . '.json');
    }

    /**
     * Get toolkit detail by WP-Coqui slug.
     *
     * @return array<string, mixed>
     */
    public function toolkitDetailsBySlug(string $slug): array
    {
        return $this->get('/toolkits/' . rawurlencode($slug));
    }

    // ---------------------------------------------------------------
    //  Authenticated Endpoints
    // ---------------------------------------------------------------

    /**
     * Star a skill (requires authentication).
     *
     * @return array{ok: bool, starred: bool, alreadyStarred: bool}
     */
    public function starSkill(string $slug): array
    {
        $data = $this->authenticatedRequest('POST', '/stars/' . rawurlencode($slug));

        return [
            'ok' => (bool) ($data['ok'] ?? false),
            'starred' => (bool) ($data['starred'] ?? false),
            'alreadyStarred' => (bool) ($data['alreadyStarred'] ?? false),
        ];
    }

    /**
     * Remove a star from a skill (requires authentication).
     *
     * @return array{ok: bool, unstarred: bool, alreadyUnstarred: bool}
     */
    public function unstarSkill(string $slug): array
    {
        $data = $this->authenticatedRequest('DELETE', '/stars/' . rawurlencode($slug));

        return [
            'ok' => (bool) ($data['ok'] ?? false),
            'unstarred' => (bool) ($data['unstarred'] ?? false),
            'alreadyUnstarred' => (bool) ($data['alreadyUnstarred'] ?? false),
        ];
    }

    /**
     * Get the authenticated user's profile.
     *
     * @return array<string, mixed>
     */
    public function me(): array
    {
        return $this->authenticatedRequest('GET', '/me');
    }

    // ---------------------------------------------------------------
    //  Internals
    // ---------------------------------------------------------------

    /**
     * Make an unauthenticated GET request.
     *
     * @param array<string, scalar> $query
     * @return array<string, mixed>
     */
    private function get(string $path, array $query = []): array
    {
        $url = $this->buildUrl($path);

        $response = $this->httpClient->request('GET', $url, [
            'query' => $query,
            'headers' => [
                'Accept' => 'application/json',
            ],
        ]);

        try {
            $body = $response->getContent();

            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

            return $decoded;
        } catch (HttpExceptionInterface $e) {
            throw new \RuntimeException(
                "Coqui Space API error ({$path}): " . $this->extractErrorBody($e),
            );
        } catch (\JsonException $e) {
            throw new \RuntimeException(
                "Coqui Space API returned invalid JSON ({$path}): {$e->getMessage()}",
            );
        }
    }

    /**
     * Make an authenticated request (requires username + app password).
     *
     * @return array<string, mixed>
     */
    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function authenticatedRequest(string $method, string $path, array $body = []): array
    {
        $username = ($this->usernameResolver)();
        $appPassword = ($this->appPasswordResolver)();

        if ($username === '' || $appPassword === '') {
            throw new \RuntimeException(
                'Authentication required. Set COQUI_SPACE_USERNAME and COQUI_SPACE_APP_PASSWORD '
                . 'using the credentials tool.',
            );
        }

        $authHeader = 'Basic ' . base64_encode($username . ':' . $appPassword);

        $url = $this->buildUrl($path);
        $options = [
            'headers' => [
                'Authorization' => $authHeader,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
        ];

        if ($body !== []) {
            $options['json'] = $body;
        }

        $response = $this->httpClient->request($method, $url, $options);

        try {
            $content = $response->getContent();

            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);

            return $decoded;
        } catch (HttpExceptionInterface $e) {
            throw new \RuntimeException(
                "Coqui Space API error ({$method} {$path}): " . $this->extractErrorBody($e),
            );
        } catch (\JsonException $e) {
            throw new \RuntimeException(
                "Coqui Space API returned invalid JSON ({$path}): {$e->getMessage()}",
            );
        }
    }

    private function buildUrl(string $path): string
    {
        $baseUrl = ($this->urlResolver)();
        if ($baseUrl === '') {
            $baseUrl = SpaceRegistry::DEFAULT_BASE_URL;
        }

        return rtrim($baseUrl, '/') . '/' . ltrim($path, '/');
    }

    private function extractFilenameFromDisposition(string $disposition): ?string
    {
        if ($disposition === '') {
            return null;
        }

        if (preg_match('/filename\*?=(?:UTF-8\'\')?"?([^";]+)"?/i', $disposition, $matches) !== 1) {
            return null;
        }

        return trim(rawurldecode($matches[1]));
    }

    private function extractErrorBody(HttpExceptionInterface $e): string
    {
        try {
            $body = $e->getResponse()->getContent(false);

            $decoded = json_decode($body, true);
            if (is_array($decoded)) {
                $message = $decoded['message'] ?? $decoded['error'] ?? null;
                if (is_string($message) && $message !== '') {
                    return $message;
                }
            }

            return mb_substr($body, 0, 500);
        } catch (\Throwable) {
            return $e->getMessage();
        }
    }
}

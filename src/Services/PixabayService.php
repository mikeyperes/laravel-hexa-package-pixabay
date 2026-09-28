<?php

namespace hexa_package_pixabay\Services;

use hexa_core\Security\Http\OutboundHttpException;
use hexa_core\Security\Http\OutboundHttpResponse;
use hexa_core\Security\Http\SafeOutboundHttpClient;
use Illuminate\Support\Facades\Log;

class PixabayService
{
    private const API_ENDPOINT = 'https://pixabay.com/api/';

    private const PROBE_TIMEOUT_SECONDS = 10;

    private const SEARCH_TIMEOUT_SECONDS = 15;

    private const PROBE_MAX_RESPONSE_BYTES = 512 * 1024;

    private const SEARCH_MAX_RESPONSE_BYTES = 4 * 1024 * 1024;

    private const MAX_PER_PAGE = 200;

    public function __construct(private readonly SafeOutboundHttpClient $http) {}

    /** @return array{success: bool, message: string} */
    public function testApiKey(?string $apiKey = null): array
    {
        $key = $this->validApiKey($apiKey ?? $this->getApiKey());
        if ($key === null) {
            return ['success' => false, 'message' => 'No Pixabay API key configured.'];
        }

        try {
            $response = $this->execute($this->request(
                $key,
                ['q' => 'test', 'per_page' => 3],
                self::PROBE_TIMEOUT_SECONDS,
                self::PROBE_MAX_RESPONSE_BYTES,
            ));
        } catch (OutboundHttpException $exception) {
            $this->logTransportFailure('probe', $exception);

            return ['success' => false, 'message' => 'Pixabay API key validation failed safely.'];
        }

        if ($response->successful()) {
            $payload = $response->json();
            if (! is_array($payload)) {
                return ['success' => false, 'message' => 'Pixabay returned an invalid response.'];
            }

            return [
                'success' => true,
                'message' => 'Pixabay API key is valid. Total images available: '.number_format(max(0, (int) ($payload['totalHits'] ?? 0))).'.',
            ];
        }

        if ($response->status === 401) {
            return ['success' => false, 'message' => 'Invalid API key.'];
        }

        return ['success' => false, 'message' => "Pixabay returned HTTP {$response->status}."];
    }

    /**
     * Build the provider-owned request contract used by direct and pooled searches.
     *
     * @return array{method: string, url: string, options: array<string, mixed>}|null
     */
    public function searchRequest(
        string $query,
        int $perPage = 15,
        int $page = 1,
        ?string $apiKey = null,
    ): ?array {
        $key = $this->validApiKey($apiKey ?? $this->getApiKey());
        $query = $this->normalizeQuery($query);
        if ($key === null || $query === '') {
            return null;
        }

        return $this->request(
            $key,
            [
                'q' => $query,
                'per_page' => max(3, min($perPage, self::MAX_PER_PAGE)),
                'page' => max(1, min($page, 1000)),
                'image_type' => 'photo',
                'safesearch' => 'true',
            ],
            self::SEARCH_TIMEOUT_SECONDS,
            self::SEARCH_MAX_RESPONSE_BYTES,
        );
    }

    /** @return array{success: bool, message: string, data: array|null} */
    public function searchPhotos(string $query, int $perPage = 15, int $page = 1): array
    {
        $normalizedQuery = $this->normalizeQuery($query);
        if ($normalizedQuery === '') {
            return ['success' => false, 'message' => 'A Pixabay search query is required.', 'data' => null];
        }

        $request = $this->searchRequest($normalizedQuery, $perPage, $page);
        if ($request === null) {
            return ['success' => false, 'message' => 'No Pixabay API key configured.', 'data' => null];
        }

        try {
            return $this->parseSearchResponse($this->execute($request), $normalizedQuery);
        } catch (OutboundHttpException $exception) {
            $this->logTransportFailure('search', $exception);

            return $this->failedSearch('Pixabay request failed safely.');
        }
    }

    /**
     * Normalize a pooled provider response without exposing provider or transport detail.
     *
     * @return array{success: bool, message: string, data: array|null}
     */
    public function parseSearchResponse(
        OutboundHttpResponse|OutboundHttpException|null $response,
        string $query = '',
    ): array {
        if ($response instanceof OutboundHttpException || ! $response instanceof OutboundHttpResponse) {
            return $this->failedSearch('Pixabay request failed safely.');
        }

        if (! $response->successful()) {
            return $this->failedSearch("Pixabay returned HTTP {$response->status}.");
        }

        $payload = $response->json();
        if (! is_array($payload) || ! is_array($payload['hits'] ?? [])) {
            return $this->failedSearch('Pixabay returned an invalid response.');
        }

        $photos = [];
        foreach ($payload['hits'] as $photo) {
            if (! is_array($photo)) {
                continue;
            }

            $webUrl = $this->stringValue($photo['webformatURL'] ?? null);
            $largeUrl = $this->stringValue($photo['largeImageURL'] ?? null) ?: $webUrl;
            $previewUrl = $this->stringValue($photo['previewURL'] ?? null) ?: $webUrl;
            $sourceUrl = $this->stringValue($photo['pageURL'] ?? null);
            $user = $this->stringValue($photo['user'] ?? null);
            $userId = max(0, (int) ($photo['user_id'] ?? 0));
            $photos[] = [
                'source' => 'pixabay',
                'id' => $photo['id'] ?? null,
                'url' => $webUrl ?: $largeUrl ?: $previewUrl,
                'url_thumb' => $previewUrl ?: $webUrl,
                'thumbnail_url' => $previewUrl ?: $webUrl,
                'preview_url' => $previewUrl ?: $webUrl,
                'url_full' => $largeUrl ?: $webUrl,
                'url_large' => $largeUrl ?: $webUrl,
                'download_url' => $largeUrl ?: $webUrl,
                'source_url' => $sourceUrl,
                'pixabay_url' => $sourceUrl,
                // Search intent is not evidence of what a returned image depicts.
                'alt' => $this->stringValue($photo['tags'] ?? null),
                'photographer' => $user,
                'photographer_url' => $user !== '' && $userId > 0
                    ? 'https://pixabay.com/users/'.rawurlencode($user).'-'.$userId.'/'
                    : '',
                'width' => max(0, (int) ($photo['imageWidth'] ?? 0)),
                'height' => max(0, (int) ($photo['imageHeight'] ?? 0)),
            ];
        }

        return [
            'success' => true,
            'message' => count($photos).' photos found.',
            'data' => [
                'photos' => $photos,
                'total' => max(0, (int) ($payload['totalHits'] ?? 0)),
                'page' => max(1, (int) ($payload['page'] ?? 1)),
            ],
        ];
    }

    private function getApiKey(): ?string
    {
        return app(\hexa_core\Services\CredentialService::class)->get('pixabay', 'api_key');
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array{method: string, url: string, options: array<string, mixed>}
     */
    private function request(string $apiKey, array $query, int $timeout, int $maxBytes): array
    {
        $query = ['key' => $apiKey] + $query;

        return [
            'method' => 'GET',
            'url' => self::API_ENDPOINT.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986),
            'options' => [
                'headers' => ['Accept' => 'application/json'],
                'timeout' => $timeout,
                'max_bytes' => $maxBytes,
                'max_redirects' => 0,
            ],
        ];
    }

    /** @param array{method: string, url: string, options: array<string, mixed>} $request */
    private function execute(array $request): OutboundHttpResponse
    {
        return $this->http->request($request['method'], $request['url'], $request['options']);
    }

    private function normalizeQuery(string $query): string
    {
        $query = preg_replace('/\s+/u', ' ', trim($query)) ?? '';

        return mb_substr($query, 0, 255);
    }

    private function validApiKey(?string $apiKey): ?string
    {
        $apiKey = trim((string) $apiKey);

        return $apiKey !== ''
            && strlen($apiKey) <= 4096
            && preg_match('/[\x00-\x1f\x7f]/', $apiKey) !== 1
                ? $apiKey
                : null;
    }

    private function stringValue(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /** @return array{success: false, message: string, data: null} */
    private function failedSearch(string $message): array
    {
        return ['success' => false, 'message' => $message, 'data' => null];
    }

    private function logTransportFailure(string $operation, OutboundHttpException $exception): void
    {
        Log::warning('Pixabay request failed safely', [
            'operation' => $operation,
            'failure_code' => $exception->failureCode(),
        ]);
    }
}

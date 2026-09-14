<?php

namespace Tests\Feature;

use hexa_core\Security\Http\OutboundHttpException;
use hexa_core\Security\Http\OutboundHttpRequest;
use hexa_core\Security\Http\OutboundHttpResponse;
use hexa_core\Security\Http\OutboundUrlGuard;
use hexa_core\Security\Http\SafeOutboundHttpClient;
use hexa_package_pixabay\Services\PixabayService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PixabayServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->requireInstalledPackage('hexawebsystems/laravel-hexa-package-pixabay', PixabayService::class);
        Http::preventStrayRequests();
    }

    public function test_api_key_probe_uses_bounded_pinned_transport(): void
    {
        $requests = [];
        $service = $this->service($requests, new OutboundHttpResponse(
            200,
            [],
            '{"totalHits":123}',
        ));

        $result = $service->testApiKey('fixture-key');

        $this->assertTrue($result['success']);
        $this->assertSame('Pixabay API key is valid. Total images available: 123.', $result['message']);
        $this->assertCount(1, $requests);
        $this->assertStringStartsWith('https://pixabay.com/api/?', $requests[0]->target->url);
        parse_str((string) parse_url($requests[0]->target->url, PHP_URL_QUERY), $query);
        $this->assertSame('fixture-key', $query['key']);
        $this->assertSame(10, $requests[0]->timeoutSeconds);
        $this->assertSame(512 * 1024, $requests[0]->maxResponseBytes);
        Http::assertNothingSent();
    }

    public function test_search_contract_owns_endpoint_credentials_and_request_bounds(): void
    {
        $requests = [];
        $service = $this->service($requests, new OutboundHttpResponse(200, [], '{"hits":[]}'));

        $request = $service->searchRequest('  city   skyline  ', 999, 0, 'fixture-key');

        $this->assertNotNull($request);
        $this->assertSame('GET', $request['method']);
        $this->assertStringStartsWith('https://pixabay.com/api/?', $request['url']);
        parse_str((string) parse_url($request['url'], PHP_URL_QUERY), $query);
        $this->assertSame('fixture-key', $query['key']);
        $this->assertSame('city skyline', $query['q']);
        $this->assertSame('200', $query['per_page']);
        $this->assertSame('1', $query['page']);
        $this->assertSame('photo', $query['image_type']);
        $this->assertSame('true', $query['safesearch']);
        $this->assertSame(15, $request['options']['timeout']);
        $this->assertSame(4 * 1024 * 1024, $request['options']['max_bytes']);
        $this->assertSame(0, $request['options']['max_redirects']);
    }

    public function test_search_response_is_normalized_to_the_compatible_photo_shape(): void
    {
        $requests = [];
        $service = $this->service($requests, new OutboundHttpResponse(200, [], '{}'));
        $response = new OutboundHttpResponse(200, [], json_encode([
            'hits' => [[
                'id' => 42,
                'previewURL' => 'https://cdn.pixabay.com/preview.jpg',
                'webformatURL' => 'https://cdn.pixabay.com/web.jpg',
                'largeImageURL' => 'https://cdn.pixabay.com/large.jpg',
                'pageURL' => 'https://pixabay.com/photos/photo-42/',
                'tags' => 'city, skyline',
                'user' => 'Photo User',
                'user_id' => 7,
                'imageWidth' => 2400,
                'imageHeight' => 1600,
            ]],
            'totalHits' => 120,
            'page' => 2,
        ], JSON_THROW_ON_ERROR));

        $result = $service->parseSearchResponse($response, 'City skyline');
        $photo = $result['data']['photos'][0];

        $this->assertTrue($result['success']);
        $this->assertSame(120, $result['data']['total']);
        $this->assertSame('pixabay', $photo['source']);
        $this->assertSame($photo['source_url'], $photo['pixabay_url']);
        $this->assertSame('https://cdn.pixabay.com/preview.jpg', $photo['url_thumb']);
        $this->assertSame('city, skyline', $photo['alt']);
        $this->assertSame('https://pixabay.com/users/Photo%20User-7/', $photo['photographer_url']);
    }

    public function test_photo_description_uses_provider_evidence_never_search_intent(): void
    {
        $requests = [];
        $service = $this->service($requests, new OutboundHttpResponse(200, [], '{}'));
        $response = new OutboundHttpResponse(200, [], json_encode([
            'hits' => [
                ['id' => 1, 'tags' => 'laptop, office, hand, writing'],
                ['id' => 2, 'tags' => ''],
                ['id' => 3],
            ],
        ], JSON_THROW_ON_ERROR));

        $result = $service->parseSearchResponse($response, 'women leaders networking event');

        $this->assertTrue($result['success']);
        $this->assertSame(
            ['laptop, office, hand, writing', '', ''],
            array_column($result['data']['photos'], 'alt'),
        );
        $this->assertStringNotContainsString('women leaders', json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertSame([], $requests);
        Http::assertNothingSent();
    }

    public function test_redirect_and_transport_failures_do_not_leak_credentials_or_provider_detail(): void
    {
        $requests = [];
        $service = $this->service($requests, new OutboundHttpResponse(
            302,
            ['Location' => 'https://redirect.example.net/collect?secret=fixture-key'],
            'fixture-key provider detail',
        ));

        $result = $service->testApiKey('fixture-key');
        $pooled = $service->parseSearchResponse(new OutboundHttpException('transport_failed'));
        $serialized = json_encode([$result, $pooled], JSON_THROW_ON_ERROR);

        $this->assertFalse($result['success']);
        $this->assertFalse($pooled['success']);
        $this->assertStringNotContainsString('fixture-key', $serialized);
        $this->assertStringNotContainsString('provider detail', $serialized);
        $this->assertCount(1, $requests);
        Http::assertNothingSent();
    }

    public function test_service_source_has_no_raw_http_or_exception_detail_fallback(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/src/Services/PixabayService.php');

        $this->assertStringContainsString('SafeOutboundHttpClient', $source);
        $this->assertStringNotContainsString('Facades\\Http', $source);
        $this->assertStringNotContainsString('Http::', $source);
        $this->assertStringNotContainsString('->getMessage()', $source);
    }

    /** @param list<OutboundHttpRequest> $requests */
    private function service(array &$requests, OutboundHttpResponse $response): PixabayService
    {
        $client = new SafeOutboundHttpClient(
            new OutboundUrlGuard(static fn (string $host): array => ['93.184.216.34']),
            static function (OutboundHttpRequest $request) use (&$requests, $response): OutboundHttpResponse {
                $requests[] = $request;

                return $response;
            },
        );

        return new PixabayService($client);
    }
}

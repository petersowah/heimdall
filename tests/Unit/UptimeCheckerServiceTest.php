<?php

use GuzzleHttp\Psr7\Uri;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\Factories\UserFactory;
use PeterSowah\Heimdall\Models\Domain;
use PeterSowah\Heimdall\Services\Checkers\UptimeCheckerService;
use PeterSowah\Heimdall\Support\HostGuard;

beforeEach(function () {
    $user = UserFactory::new()->create();
    $this->domain = Domain::create(['user_id' => $user->id, 'name' => 'example.com']);
    $this->service = new UptimeCheckerService;
});

it('returns ok status for a 200 response', function () {
    Http::fake(['https://example.com' => Http::response('', 200)]);

    $result = $this->service->check($this->domain);

    expect($result['status'])->toBe('ok');
    expect($result['value'])->toBeInt();
});

it('returns critical status for a 500 response', function () {
    Http::fake(['https://example.com' => Http::response('', 500)]);

    $result = $this->service->check($this->domain);

    expect($result['status'])->toBe('critical');
    expect($result['raw_data']['http_status'])->toBe(500);
});

it('returns critical status for a 404 response', function () {
    Http::fake(['https://example.com' => Http::response('', 404)]);

    $result = $this->service->check($this->domain);

    expect($result['status'])->toBe('critical');
});

it('returns warning status for a 301 redirect', function () {
    Http::fake(['https://example.com' => Http::response('', 301)]);

    $result = $this->service->check($this->domain);

    expect($result['status'])->toBe('warning');
});

it('returns critical status when request throws an exception', function () {
    Http::fake(['https://example.com' => fn () => throw new Exception('Connection refused')]);

    $result = $this->service->check($this->domain);

    expect($result['status'])->toBe('critical');
    expect($result['value'])->toBeNull();
    expect($result['message'])->toContain('Connection refused');
});

it('includes response time in raw data', function () {
    Http::fake(['https://example.com' => Http::response('', 200)]);

    $result = $this->service->check($this->domain);

    expect($result['raw_data'])->toHaveKey('response_time_ms');
    expect($result['raw_data'])->toHaveKey('http_status');
});

it('follows a redirect to a public host', function () {
    Http::fake([
        'https://example.com' => Http::response('', 301, ['Location' => 'https://www.example.com/']),
        'https://www.example.com/' => Http::response('', 200),
    ]);

    expect($this->service->check($this->domain)['status'])->toBe('ok');
});

it('follows a redirect to a public ip address', function () {
    Http::fake([
        'https://example.com' => Http::response('', 302, ['Location' => 'https://93.184.216.34/']),
        'https://93.184.216.34/' => Http::response('', 200),
    ]);

    expect($this->service->check($this->domain)['status'])->toBe('ok');
});

it('refuses to follow a redirect to a private host', function () {
    HostGuard::resolveUsing(fn (string $host) => $host === 'internal.example.com' ? ['10.0.0.5'] : ['93.184.216.34']);

    Http::fake([
        'https://example.com' => Http::response('', 301, ['Location' => 'http://internal.example.com/admin']),
        '*' => Http::response('', 200),
    ]);

    $result = $this->service->check($this->domain);

    expect($result['status'])->toBe('critical')
        ->and($result['message'])->toContain('disallowed host internal.example.com');

    Http::assertSentCount(1);
});

it('does not request a domain that resolves to a private address', function () {
    HostGuard::resolveUsing(fn () => ['127.0.0.1']);
    Http::fake();

    expect($this->service->check($this->domain)['status'])->toBe('error');

    Http::assertNothingSent();
});

it('pins requests to the vetted addresses', function () {
    HostGuard::resolveUsing(fn () => ['93.184.216.34', '2606:2800:220:1::1']);

    $service = new class extends UptimeCheckerService
    {
        public function options(string $url): array
        {
            return $this->requestOptions(new Uri($url));
        }
    };

    expect($service->options('https://example.com')['curl'][CURLOPT_RESOLVE])
        ->toBe(['example.com:443:93.184.216.34,[2606:2800:220:1::1]'])
        ->and($service->options('http://example.com:8080/x')['curl'][CURLOPT_RESOLVE][0])->toStartWith('example.com:8080:93.184.216.34')
        ->and($service->options('https://93.184.216.34/'))->not->toHaveKey('curl')
        ->and($service->options('https://example.com')['allow_redirects'])->toBeFalse();
});

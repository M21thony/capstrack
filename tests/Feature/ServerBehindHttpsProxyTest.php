<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * The server's HTTPS comes from a proxy in front of the container, which
 * reaches it over plain HTTP. The login page wrote its Google sign-in address
 * as http://, the browser refused to call it from the https:// page, and
 * signing in only ever said "CapsTrack could not be reached".
 */
class ServerBehindHttpsProxyTest extends TestCase
{
    private function signInAddress(string $html): string
    {
        $this->assertSame(1, preg_match("/fetch\\('([^']+)'/", $html, $match), 'the page calls the sign-in address');

        return $match[1];
    }

    public function test_behind_the_proxy_the_sign_in_address_is_https(): void
    {
        $html = $this->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'capstrack-ccs.cspc.edu.ph', 'X-Forwarded-Port' => '443'])
            ->get('http://capstrack-ccs.cspc.edu.ph/login')->assertOk()->getContent();

        $this->assertSame('https://capstrack-ccs.cspc.edu.ph/login/google', $this->signInAddress($html));
    }

    public function test_a_site_set_up_on_https_writes_https_even_without_the_proxys_header(): void
    {
        config(['app.url' => 'https://capstrack-ccs.cspc.edu.ph']);
        (new AppServiceProvider($this->app))->boot();

        $html = $this->get('http://capstrack-ccs.cspc.edu.ph/login')->assertOk()->getContent();

        $this->assertSame('https://capstrack-ccs.cspc.edu.ph/login/google', $this->signInAddress($html));
        URL::forceScheme('http');
    }

    public function test_a_plain_http_install_stays_http(): void
    {
        config(['app.url' => 'http://localhost:8080']);

        $html = $this->get('http://localhost:8080/login')->assertOk()->getContent();

        $this->assertSame('http://localhost:8080/login/google', $this->signInAddress($html));
    }
}

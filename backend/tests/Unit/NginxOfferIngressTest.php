<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class NginxOfferIngressTest extends TestCase
{
    public function test_only_real_offer_routes_reach_the_private_fastcgi_location(): void
    {
        $config = file_get_contents(dirname(__DIR__, 3).'/deploy/nginx/current/drive-phangan.conf');
        preg_match('~location \\~ "([^"\n]*offer/[^"\n]*)" \\{(.*?)\n    \\}~s', $config, $match);
        $this->assertNotEmpty($match);
        $route = '#'.$match[1].'#';
        foreach (['en', 'ru', 'uk'] as $locale) {
            $this->assertSame(1, preg_match($route, '/'.$locale.'/offer/'.str_repeat('a', 64)));
        }
        foreach (['/en/offer/short', '/en/offer/'.str_repeat('A', 64), '/en/offer/'.str_repeat('a', 65), '/zz/offer/'.str_repeat('a', 64), '/en/offer/'.str_repeat('a', 64).'/extra', '/en/offer/'.str_repeat('a', 64)."\n"] as $uri) {
            $this->assertSame(0, preg_match($route, $uri), $uri);
        }
        $this->assertStringContainsString('^(?:GET|HEAD|POST)$', $match[2]);
        $this->assertStringContainsString('fastcgi_pass_request_body on;', $match[2]);
        $this->assertStringContainsString('drive-phangan-public-fastcgi.conf;', $match[2]);
        $this->assertStringNotContainsString('public-get.conf', $match[2]);
    }

    public function test_log_mask_covers_decoded_raw_and_malformed_offer_paths_without_masking_normal_pages(): void
    {
        $config = file_get_contents(dirname(__DIR__, 3).'/deploy/nginx/current/drive-phangan.conf');
        preg_match('~map "\\$uri\\|\\$request_uri" \\$drive_phangan_offer_loggable \\{\s*default 1;\s*\\~\\*(.*?) 0;~s', $config, $match);
        $this->assertNotEmpty($match);
        $mask = '#'.$match[1].'#i';
        foreach (['/ru/offer/secret|/ru/offer/secret', '/ru/offer/short|/ru/%6f%66%66%65%72/short', '|/ru/%6Fffer%2fsecret%00', '/zz/OFFER/x|/zz/OFFER/x', '/ru/offer|/ru/offer?token=secret'] as $uri) {
            $this->assertSame(1, preg_match($mask, $uri), $uri);
        }
        foreach (['/ru|/ru', '/ru/vehicles/1-x|/ru/vehicles/1-x', '/ru/offering|/ru/offering'] as $uri) {
            $this->assertSame(0, preg_match($mask, $uri), $uri);
        }
    }
}

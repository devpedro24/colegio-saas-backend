<?php

namespace Tests;

use App\Support\CampusOrigin;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected static function platformUrl(string $path = ''): string
    {
        return config('frontend.platform_url').$path;
    }

    protected static function publicUrl(string $path = ''): string
    {
        return config('frontend.url').$path;
    }

    protected static function schoolUrl(string $subdomain, string $path = ''): string
    {
        $origin = new CampusOrigin(config('frontend.url'));

        return $origin->url($subdomain.'.'.$origin->host).$path;
    }
}

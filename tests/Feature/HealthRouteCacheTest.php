<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Tests\TestCase;

/**
 * With `route:cache` (the Docker entrypoint runs it) /up answered 500 and the container
 * never turned healthy: the cached action was the wrong closure. Serialize the route
 * the way route:cache does and call what comes back.
 */
class HealthRouteCacheTest extends TestCase
{
    public function test_up_still_answers_ok_from_a_cached_route(): void
    {
        $route = clone app('router')->getRoutes()->match(Request::create('/up'));
        $route->prepareForSerialization();

        $result = unserialize($route->getAction('uses'))->getClosure()();

        $this->assertInstanceOf(Response::class, $result);
        $this->assertSame('OK', $result->getContent());
    }
}

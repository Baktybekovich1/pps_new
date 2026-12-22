<?php

namespace App\Tests\Security;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

/** The only way in is Bilimtrack. */
class GoogleLoginRemovedTest extends WebTestCase
{
    public function testThereAreNoGoogleRoutes(): void
    {
        $paths = array_map(
            static fn ($route) => $route->getPath(),
            static::getContainer()->get(RouterInterface::class)->getRouteCollection()->all(),
        );

        self::assertSame([], preg_grep('/google/i', $paths));
        self::assertContains('/api/auth/bilimtrack', $paths);
    }
}

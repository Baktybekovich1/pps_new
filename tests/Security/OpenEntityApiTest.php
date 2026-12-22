<?php

namespace App\Tests\Security;

use App\Entity\Teacher;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Expert and Director used to be exposed as API Platform resources next to
 * their guarded controllers. Expert had no access rule at all: an anonymous
 * POST could create a teacher with any roles.
 */
class OpenEntityApiTest extends WebTestCase
{
    /** @dataProvider requests */
    public function testEntityRoutesAreGone(string $method, string $uri): void
    {
        $client = static::createClient();
        $client->request($method, $uri, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: '{}');

        self::assertSame(404, $client->getResponse()->getStatusCode());
    }

    public static function requests(): iterable
    {
        foreach (['experts', 'directors'] as $resource) {
            yield ['GET', "/api/$resource"];
            yield ['POST', "/api/$resource"];
            yield ['PATCH', "/api/$resource/1"];
            yield ['DELETE', "/api/$resource/1"];
        }
    }

    public function testAnonymousCannotCreatePrivilegedTeacher(): void
    {
        $client = static::createClient();
        $email = 'intruder-'.uniqid().'@example.test';
        $client->request('POST', '/api/experts', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: json_encode([
            'jobTitle' => 'x',
            'teacher' => ['email' => $email, 'roles' => ['ROLE_SUPER_ADMIN']],
        ]));

        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertNull($em->getRepository(Teacher::class)->findOneBy(['email' => $email]));
    }
}

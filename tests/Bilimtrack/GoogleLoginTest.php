<?php

namespace App\Tests\Bilimtrack;

use App\Controller\Auth\GoogleController;
use League\OAuth2\Client\Provider\Google;
use League\OAuth2\Client\Provider\GoogleUser;
use League\OAuth2\Client\Token\AccessToken;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;

class GoogleLoginTest extends BilimtrackTestCase
{
    public function testUnknownEmailIsSentToBilimtrack(): void
    {
        $this->signIn('stranger@example.test');

        self::assertResponseStatusCodeSame(401);
        self::assertStringContainsString('Войдите через Bilimtrack', $this->client->getResponse()->getContent());
        self::assertSame(0, $this->rows('teacher'));
    }

    public function testKnownEmailSignsInWhateverTheCase(): void
    {
        $this->teacher('Owner@Example.test', 'Калматова', 'Айгерим');

        $this->signIn('owner@example.TEST');

        self::assertSame('Owner@Example.test', $this->signedInEmail());
        self::assertSame(1, $this->rows('teacher'));
    }

    public function testExactEmailWinsAndAnAmbiguousOneIsRefused(): void
    {
        $this->teacher('Owner@example.test', 'Калматова', 'Айгерим');
        $this->teacher('owner@example.test', 'Сейтмуратов', 'Эрлан');

        $this->signIn('owner@example.test');
        self::assertSame('owner@example.test', $this->signedInEmail());

        $this->signIn('OWNER@example.test');
        self::assertResponseStatusCodeSame(401);
    }

    private function signIn(string $email): void
    {
        $google = $this->createStub(Google::class);
        $google->method('getAccessToken')->willReturn(new AccessToken(['access_token' => 'x']));
        $google->method('getResourceOwner')->willReturn(new GoogleUser(['sub' => '1', 'email' => $email]));
        $controller = static::getContainer()->get(GoogleController::class);
        (new \ReflectionProperty($controller, 'google'))->setValue($controller, $google);

        $this->client->request('GET', '/api/auth/google/check?code=x');
    }

    private function signedInEmail(): string
    {
        self::assertResponseRedirects();
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), PHP_URL_QUERY), $query);

        return static::getContainer()->get(JWTEncoderInterface::class)->decode($query['token'])['username'];
    }
}

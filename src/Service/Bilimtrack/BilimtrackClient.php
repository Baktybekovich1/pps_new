<?php

namespace App\Service\Bilimtrack;

use App\Exception\BilimtrackLoginDenied;
use App\Exception\BilimtrackUnavailable;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Exchanges the one-time code for the profile, server to server.
 */
class BilimtrackClient
{
    private const TIMEOUT = 5;
    /** 32 random bytes in base64url; anything else is not worth a request. */
    private const CODE = '/\A[A-Za-z0-9_-]{43}\z/';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[Autowire('%env(BILIMTRACK_API_URL)%')]
        private readonly string              $apiUrl,
        #[Autowire('%env(BILIMTRACK_SSO_SECRET)%')]
        #[\SensitiveParameter]
        private readonly string              $secret,
    )
    {
    }

    /**
     * @throws BilimtrackLoginDenied
     * @throws BilimtrackUnavailable
     */
    public function exchange(#[\SensitiveParameter] string $code): BilimtrackProfile
    {
        if ('' === $this->secret) {
            throw new BilimtrackUnavailable('BILIMTRACK_SSO_SECRET is empty, the login is switched off.');
        }
        if (1 !== preg_match(self::CODE, $code)) {
            throw BilimtrackLoginDenied::codeInvalid();
        }

        try {
            $response = $this->httpClient->request('POST', rtrim($this->apiUrl, '/').'/auth/pps/exchange/', [
                // Proxies mask this header in their logs, unlike a custom one.
                'auth_bearer' => $this->secret,
                'json' => ['code' => $code],
                'timeout' => self::TIMEOUT,
                'max_duration' => self::TIMEOUT,
                // The secret is meant for this address only.
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();
            if (400 === $status) {
                throw BilimtrackLoginDenied::codeInvalid();
            }
            if (401 === $status || 403 === $status) {
                throw new BilimtrackUnavailable('Bilimtrack refused our secret: check BILIMTRACK_SSO_SECRET.');
            }
            if (200 !== $status) {
                throw new BilimtrackUnavailable(sprintf('Bilimtrack answered with status %d.', $status));
            }

            $data = $response->toArray()['data'] ?? null;
        } catch (ExceptionInterface $e) {
            throw new BilimtrackUnavailable(sprintf('Bilimtrack could not be reached (%s).', $e::class));
        }

        try {
            return BilimtrackProfile::fromArray(is_array($data) ? $data : []);
        } catch (\InvalidArgumentException $e) {
            throw new BilimtrackUnavailable('Bilimtrack answered with something else: '.$e->getMessage());
        }
    }
}

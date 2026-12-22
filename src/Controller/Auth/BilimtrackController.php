<?php

namespace App\Controller\Auth;

use App\Exception\BilimtrackLoginDenied;
use App\Exception\BilimtrackUnavailable;
use App\Service\Bilimtrack\BilimtrackClient;
use App\Service\Bilimtrack\BilimtrackLoginService;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class BilimtrackController extends AbstractController
{
    public function __construct(
        private readonly BilimtrackClient         $bilimtrack,
        private readonly BilimtrackLoginService   $loginService,
        private readonly JWTTokenManagerInterface $jwt,
        private readonly LoggerInterface          $logger,
    )
    {
    }

    /** Вход по одноразовому коду, который выдал Bilimtrack */
    #[Route('/api/auth/bilimtrack', name: 'bilimtrack_auth', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        $body = json_decode($request->getContent(), true);
        $code = is_array($body) ? $body['code'] ?? null : null;

        try {
            $teacher = $this->loginService->login($this->bilimtrack->exchange(is_string($code) ? $code : ''));
        } catch (BilimtrackLoginDenied $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => $e->errorCode], $e->status);
        } catch (BilimtrackUnavailable $e) {
            $this->logger->error('Bilimtrack login failed: '.$e->getMessage());

            return $this->json([
                'error' => 'Вход через Bilimtrack сейчас недоступен. Попробуйте ещё раз чуть позже.',
                'code' => 'bilimtrack_unavailable',
            ], 503);
        }

        return $this->json(['token' => $this->jwt->create($teacher)]);
    }
}

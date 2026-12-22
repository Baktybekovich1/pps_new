<?php

namespace App\Controller\Auth;

use App\Repository\TeacherRepository;
use League\OAuth2\Client\Provider\Google;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class GoogleController extends AbstractController
{
    private Google $google;

    public function __construct(
        private TeacherRepository        $repo,
        private JWTTokenManagerInterface $jwt
    )
    {
        $this->google = new Google([
            'clientId' => $_ENV['GOOGLE_CLIENT_ID'],
            'clientSecret' => $_ENV['GOOGLE_CLIENT_SECRET'],
            'redirectUri' => $_ENV['GOOGLE_REDIRECT_URI'],
        ]);
    }

    /** Редирект на Google */
    #[Route('/api/auth/google', name: 'google_auth')]
    public function googleRedirect(): Response
    {
        $url = $this->google->getAuthorizationUrl(['scope' => ['email', 'profile']]);
        return $this->redirect($url);
    }

    /** Google возвращает сюда */
    #[Route('/api/auth/google/check', name: 'google_check')]
    public function googleCheck(Request $request): Response
    {
        try {
            $code = $request->query->get('code');

            $token = $this->google->getAccessToken('authorization_code', [
                'code' => $code
            ]);

            $googleUser = $this->google->getResourceOwner($token);
        } catch (\Throwable $e) {
            return $this->json([
                'error' => 'Google auth failed',
                'details' => $e->getMessage()
            ], 401);
        }

        $email = $googleUser->getEmail();
        if (!$email) {
            return $this->json(['error' => 'Email not provided'], 401);
        }

        $teacher = $this->repo->findOneByEmailIgnoringCase($email);

        if (!$teacher) {
            // Новые аккаунты заводит только вход через Bilimtrack: созданный
            // здесь не был бы ни с кем связан. Браузер показывает этот ответ
            // как есть, поэтому кириллица не экранируется.
            return $this->json(
                ['error' => 'Аккаунт с этой почтой не найден. Войдите через Bilimtrack.'],
                401,
                [],
                ['json_encode_options' => JSON_UNESCAPED_UNICODE]
            );
        }

        $jwt = $this->jwt->create($teacher);

        return $this->redirect(
            $_ENV['FRONT_OAUTH_SUCCESS'] . '?token=' . $jwt
        );
    }
}

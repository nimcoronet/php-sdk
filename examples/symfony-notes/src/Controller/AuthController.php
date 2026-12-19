<?php

declare(strict_types=1);

namespace App\Controller;

use App\Support\ClientErrorFormatter;
use Coronet\Client;
use Coronet\ClientResponseError;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final class AuthController extends AbstractController
{
    public function __construct(private readonly Client $pb)
    {
    }

    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function home(): Response
    {
        return $this->redirectToRoute(
            $this->pb->authStore->isValid() ? 'app_notes' : 'app_signin'
        );
    }

    #[Route('/signin', name: 'app_signin', methods: ['GET', 'POST'])]
    public function signin(Request $request): Response
    {
        if ($request->isMethod('POST')
            && !$this->isCsrfTokenValid('signin', (string) $request->request->get('_token', ''))
        ) {
            $this->addFlash('error', 'Invalid or missing CSRF token. Please reload the page and try again.');

            return $this->redirectToRoute('app_signin');
        }

        if ($this->pb->authStore->isValid()) {
            return $this->redirectToRoute('app_notes');
        }

        $email = trim((string) $request->request->get('email', ''));

        if ($request->isMethod('POST')) {
            $password = (string) $request->request->get('password', '');
            try {
                $this->pb->collection('users')->authWithPassword($email, $password);
                $this->addFlash('success', 'Signed in.');

                return $this->redirectToRoute('app_notes');
            } catch (ClientResponseError $error) {
                $this->addFlash('error', ClientErrorFormatter::format($error));
            }
        }

        return $this->render('auth/signin.html.twig', [
            'email' => $email,
            'guestUnavailable' => (bool) $request->getSession()->get('guest_unavailable', false),
        ]);
    }

    #[Route('/signup', name: 'app_signup', methods: ['GET', 'POST'])]
    public function signup(Request $request): Response
    {
        if ($request->isMethod('POST')
            && !$this->isCsrfTokenValid('signup', (string) $request->request->get('_token', ''))
        ) {
            $this->addFlash('error', 'Invalid or missing CSRF token. Please reload the page and try again.');

            return $this->redirectToRoute('app_signup');
        }

        if ($this->pb->authStore->isValid()) {
            return $this->redirectToRoute('app_notes');
        }

        $email = trim((string) $request->request->get('email', ''));
        $name = trim((string) $request->request->get('name', ''));

        if ($request->isMethod('POST')) {
            $password = (string) $request->request->get('password', '');
            $passwordConfirm = (string) $request->request->get('passwordConfirm', '');
            try {
                $this->pb->collection('users')->create([
                    'email' => $email,
                    'password' => $password,
                    'passwordConfirm' => $passwordConfirm,
                    'name' => $name,
                ]);
                $this->pb->collection('users')->authWithPassword($email, $password);
                $request->getSession()->remove('guest_unavailable');
                $this->addFlash('success', 'Account created. Welcome!');

                return $this->redirectToRoute('app_notes');
            } catch (ClientResponseError $error) {
                $this->addFlash('error', ClientErrorFormatter::format($error));
            }
        }

        return $this->render('auth/signup.html.twig', [
            'email' => $email,
            'name' => $name,
        ]);
    }

    #[Route('/guest', name: 'app_guest', methods: ['POST'])]
    public function guest(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('guest', (string) $request->request->get('_token', ''))) {
            $this->addFlash('error', 'Invalid or missing CSRF token. Please reload the page and try again.');

            return $this->redirectToRoute('app_signin');
        }

        try {
            $this->pb->collection('users')->authAnonymous();
            $request->getSession()->remove('guest_unavailable');
            $this->addFlash('success', 'Signed in as guest.');

            return $this->redirectToRoute('app_notes');
        } catch (ClientResponseError $error) {
            if ($error->status === 403 || $error->status === 404) {
                $request->getSession()->set('guest_unavailable', true);
                $this->addFlash(
                    'notice',
                    'Guest sign-in is not available on this server (the anonymous auth endpoint returned '
                        . $error->status . '). Sign up or sign in with email and password instead.'
                );

                return $this->redirectToRoute('app_signin');
            }
            $this->addFlash('error', ClientErrorFormatter::format($error));

            return $this->redirectToRoute('app_signin');
        }
    }

    #[Route('/signout', name: 'app_signout', methods: ['POST'])]
    public function signout(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('signout', (string) $request->request->get('_token', ''))) {
            $this->addFlash('error', 'Invalid or missing CSRF token. Please reload the page and try again.');

            return $this->redirectToRoute(
                $this->pb->authStore->isValid() ? 'app_notes' : 'app_signin'
            );
        }

        $this->pb->authStore->clear();
        $this->addFlash('success', 'Signed out.');

        return $this->redirectToRoute('app_signin');
    }
}

<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class HomepageController extends AbstractController
{
    #[Route('/', name: 'homepage')]
    public function index(Request $request): Response
    {
        $rawLocale = $request->query->all()['locale'] ?? 'fr';
        $locale    = is_string($rawLocale) && in_array($rawLocale, ['fr', 'en'], true) ? $rawLocale : 'fr';
        $request->setLocale($locale);

        return $this->render('homepage/index.html.twig', [
            'locale' => $locale,
        ]);
    }
}

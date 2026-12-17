<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class FrontendController extends AbstractController
{
    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function index(#[Autowire('%kernel.project_dir%')] string $projectDir): Response
    {
        $index = $projectDir.'/public/build/index.html';
        if (!is_file($index)) {
            return new Response('Compila el frontend con npm run build en frontend/.', 503);
        }

        return new Response(file_get_contents($index));
    }
}

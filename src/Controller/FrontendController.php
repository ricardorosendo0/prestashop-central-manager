<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class FrontendController extends AbstractController
{
    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function index(Request $request, #[Autowire('%kernel.project_dir%')] string $projectDir): Response
    {
        $index = $projectDir.'/public/build/index.html';
        if (!is_file($index)) {
            return new Response('Compila el frontend con npm run build en frontend/.', 503);
        }

        $base = htmlspecialchars($request->getBasePath(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $dispatch = $request->attributes->getBoolean('_pcm_query_routing') ? 'query' : 'path';
        $html = str_replace(
            ['<head>', 'src="./assets/', 'href="./assets/'],
            ['<head><meta name="pcm-base" content="'.$base.'"><meta name="pcm-routing" content="'.$dispatch.'">', 'src="'.$base.'/build/assets/', 'href="'.$base.'/build/assets/'],
            file_get_contents($index),
        );

        return new Response($html);
    }
}

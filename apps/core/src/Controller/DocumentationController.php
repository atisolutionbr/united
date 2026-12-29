<?php

namespace App\Controller;

use App\Entity\User;
use App\Service\DocumentationCatalog;
use App\Service\KFlowAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class DocumentationController extends AbstractController
{
    #[Route('/kflow/documentation/{chapter}', name: 'kflow_documentation', defaults: ['chapter' => 'inicio'], requirements: ['chapter' => '[a-z0-9-]+'], methods: ['GET'])]
    public function index(string $chapter, Request $request, DocumentationCatalog $catalog, KFlowAccess $access): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$access->isPlatformAdmin($user)) {
            throw $this->createAccessDeniedException('Documentação restrita aos administradores.');
        }

        $html = $catalog->html($chapter);
        if ($html === null) { throw $this->createNotFoundException('Capítulo não encontrado.'); }
        $query = trim(mb_substr($request->query->getString('q'), 0, 100));
        $chapters = $catalog->chapters();
        $slugs = array_keys($chapters);
        $position = array_search($chapter, $slugs, true);
        $response = $this->render('kflow/documentation.html.twig', [
            'chapters' => $chapters, 'chapter' => $chapter, 'content' => $html,
            'query' => $query, 'results' => $query !== '' ? $catalog->search($query) : [],
            'previous' => $slugs[$position - 1] ?? null, 'next' => $slugs[$position + 1] ?? null,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        return $response;
    }
}

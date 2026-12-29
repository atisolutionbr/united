<?php

namespace App\Controller;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class OperationalAuditController extends AbstractController
{
    #[Route('/kflow/audit', name: 'kflow_operational_audit', methods: ['GET'])]
    public function index(Connection $db, Request $request): Response
    {
        $q = mb_substr(trim((string) $request->query->get('q','')), 0, 100); $page = max(1, min(100000, $request->query->getInt('page',1)));
        $where = 'TRUE'; $args = [];
        if ('' !== $q) {
            $where .= ' AND (a.action ILIKE ? OR a.user_identifier ILIKE ? OR a.description ILIKE ?)';
            $args = ['%'.$q.'%','%'.$q.'%','%'.$q.'%'];
        }
        $company = $request->query->getInt('company');
        if ($company > 0) { $where .= ' AND a.tenant_id = ?'; $args[] = $company; }
        $from = (string) $request->query->get('from',''); $to = (string) $request->query->get('to','');
        foreach (['from' => $from, 'to' => $to] as $key => $date) {
            if ('' === $date) continue;
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if (!$parsed || $parsed->format('Y-m-d') !== $date) throw $this->createNotFoundException('Data inválida.');
            $where .= $key === 'from' ? ' AND a.created_at >= ?' : ' AND a.created_at < ?';
            $args[] = $key === 'from' ? $date : $parsed->modify('+1 day')->format('Y-m-d');
        }
        $total = (int) $db->fetchOne('SELECT COUNT(*) FROM audit_logs a WHERE '.$where, $args);
        $rows = $db->fetchAllAssociative('SELECT a.* FROM audit_logs a WHERE '.$where.' ORDER BY a.id DESC LIMIT 30 OFFSET '.(($page-1)*30), $args);
        foreach ($rows as &$row) foreach (['before_value','after_value','metadata'] as $key) $row[$key] = json_decode($row[$key] ?? '{}', true);
        unset($row);
        foreach ($rows as &$row) foreach (['before_value','after_value'] as $key) {
            if (is_array($row[$key]) && isset($row[$key]['rfq'])) $row[$key] = \App\Service\ProcurementFlow::visibleState($row[$key]);
        }
        $response = $this->render('kflow/procurement/audit.html.twig', compact('rows','total','page','q','company','from','to'));
        $response->headers->set('Cache-Control','private, no-store'); return $response;
    }
}

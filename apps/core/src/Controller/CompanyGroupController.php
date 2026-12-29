<?php

namespace App\Controller;

use App\Service\OperationalAudit;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class CompanyGroupController extends AbstractController
{
    #[Route('/kflow/company-groups', name: 'kflow_company_groups', methods: ['GET', 'POST'])]
    public function index(Request $request, Connection $db, OperationalAudit $audit): Response
    {
        $id = max(0, $request->query->getInt('id'));
        $group = $id ? $db->fetchAssociative('SELECT * FROM kflow_company_group WHERE id = ?', [$id]) : null;
        if ($id && !$group) throw $this->createNotFoundException();
        $selected = $id ? array_map('intval', $db->fetchFirstColumn('SELECT company_id FROM kflow_company_group_member WHERE group_id = ?', [$id])) : [];
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('company-group-'.$id, (string) $request->request->get('_token'))) throw $this->createAccessDeniedException();
            $name = trim((string) $request->request->get('name'));
            $active = $request->request->getBoolean('active');
            $selected = array_values(array_unique(array_map('intval', $request->request->all('companies'))));
            try {
                if ('' === $name || mb_strlen($name) > 160) throw new \InvalidArgumentException('Informe um nome com até 160 caracteres.');
                $db->transactional(function () use ($db, $audit, $id, $name, $active, $selected): void {
                    // Serialize membership edits so a CNPJ cannot be claimed by two groups.
                    $db->executeStatement('LOCK TABLE kflow_company_group_member IN SHARE ROW EXCLUSIVE MODE');
                    $before = $id ? $db->fetchAssociative('SELECT * FROM kflow_company_group WHERE id = ? FOR UPDATE', [$id]) : [];
                    if ($id) $before['companies'] = $db->fetchFirstColumn('SELECT company_id FROM kflow_company_group_member WHERE group_id = ?', [$id]);
                    foreach ($selected as $company) {
                        if (!$db->fetchOne('SELECT id FROM company WHERE id = ?', [$company])) throw new \InvalidArgumentException('Empresa não encontrada.');
                        $owner = $db->fetchOne('SELECT group_id FROM kflow_company_group_member WHERE company_id = ?', [$company]);
                        if ($owner && (int) $owner !== $id) throw new \InvalidArgumentException('Uma empresa selecionada já pertence a outro grupo. Remova o vínculo anterior antes de transferir.');
                    }
                    $target = $id;
                    if ($id) $db->executeStatement('UPDATE kflow_company_group SET name = ?, active = ? WHERE id = ?', [$name, $active ? 'true' : 'false', $id]);
                    else $target = (int) $db->fetchOne('INSERT INTO kflow_company_group(name, active) VALUES (?, ?) RETURNING id', [$name, $active ? 'true' : 'false']);
                    $db->delete('kflow_company_group_member', ['group_id' => $target]);
                    foreach ($selected as $company) $db->insert('kflow_company_group_member', ['group_id' => $target, 'company_id' => $company]);
                    $audit->record('company_group.save', 'Grupo de empresas', (string) $target, null, $before ?: [], ['name' => $name, 'active' => $active, 'companies' => $selected]);
                });
                $this->addFlash('success', 'Grupo salvo. As permissões das empresas foram preservadas.');
                return $this->redirectToRoute('kflow_company_groups', [], Response::HTTP_SEE_OTHER);
            } catch (\InvalidArgumentException $e) { $error = $e->getMessage(); }
            catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException $e) { $error = 'Já existe um grupo com esse nome.'; }
            $group = ['name' => $name, 'active' => $active];
        }
        return $this->render('kflow/company_groups.html.twig', [
            'id' => $id, 'group' => $group, 'selected' => $selected, 'error' => $error,
            'companies' => $db->fetchAllAssociative('SELECT c.id, c.name, c.document, m.group_id, g.name AS group_name FROM company c LEFT JOIN kflow_company_group_member m ON m.company_id = c.id LEFT JOIN kflow_company_group g ON g.id = m.group_id ORDER BY c.name'),
            'groups' => $db->fetchAllAssociative('SELECT g.*, COUNT(m.company_id) AS members FROM kflow_company_group g LEFT JOIN kflow_company_group_member m ON m.group_id = g.id GROUP BY g.id ORDER BY g.name'),
        ]);
    }
}

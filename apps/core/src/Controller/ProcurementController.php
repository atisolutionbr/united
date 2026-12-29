<?php

namespace App\Controller;

use App\Entity\{ErpConnection, User};
use App\Service\{KFlowAccess, ProcurementFlow, ProcurementStore, OperationalAudit};
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response, BinaryFileResponse, ResponseHeaderBag};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

#[Route('/kflow/procurement')]
#[IsGranted('ROLE_USER')]
final class ProcurementController extends AbstractController
{
    public const VIEWS = ['dashboard' => ['dashboard', 'Dashboard de compras'], 'requisitions' => ['requisition', 'Requisições de compra'], 'approvals' => ['approval', 'Análise de requisições'], 'rfq' => ['rfq', 'Cotações / RFQ'], 'portal' => ['supplier_portal', 'Portal Fornecedor'], 'comparison' => ['comparison', 'Mapa Comparativo'], 'orders' => ['orders', 'Ordens de Compra'], 'receipts' => ['receipts', 'Recebimento'], 'invoices' => ['invoices', 'Faturas / Match'], 'payments' => ['payments', 'Pagamentos']];
    private const ACTION_MENUS = ['start' => 'requisition', 'analysis' => 'approval', 'approve' => 'approval', 'reject' => 'approval', 'rfq' => 'rfq', 'supplier' => 'rfq', 'supplier_review'=>'rfq', 'bid' => 'supplier_portal', 'close' => 'rfq', 'award' => 'comparison', 'draft' => 'receipts', 'receive' => 'receipts', 'resolve' => 'receipts', 'invoice' => 'invoices', 'release' => 'invoices', 'pay' => 'payments', 'note' => 'receipts', 'upload' => 'receipts'];
    public function __construct(private readonly EntityManagerInterface $em, private readonly Connection $db, private readonly KFlowAccess $access, private readonly ProcurementStore $store, private readonly OperationalAudit $audit, private readonly MailerInterface $mailer, #[Autowire('%app.notifications.email_sender%')] private readonly string $emailSender) {}

    private function scope(string $menu): ErpConnection
    {
        $u = $this->getUser();
        if (!$u instanceof User || !$this->access->can($u, $menu)) throw $this->createAccessDeniedException();
        $company = $this->access->activeCompany($u); $erp = $this->access->activeErp($u);
        $c = $company && $erp ? $this->em->getRepository(ErpConnection::class)->findOneBy(['company' => $company, 'erpName' => $erp, 'isActive' => true]) : null;
        if (!$c) throw $this->createNotFoundException('Selecione a empresa e um ERP ativo.');
        return $c;
    }

    #[Route('/view/{view}', name: 'kflow_procurement', methods: ['GET'])]
    public function index(string $view, Request $request): Response
    {
        if (!isset(self::VIEWS[$view])) throw $this->createNotFoundException();
        $c = $this->scope(self::VIEWS[$view][0]); $page = max(1, min(100000, $request->query->getInt('page', 1)));
        $q = mb_substr(trim((string) $request->query->get('q', '')), 0, 100);
        $result = $this->store->listing($c->getId(), $view, $q, $page);
        $suppliers = []; foreach ($this->store->suppliers($c->getId()) as $supplier) $suppliers[$supplier['id']] = $supplier;
        $documents = 'requisitions' === $view ? $this->db->fetchAllAssociative("SELECT d.id, d.kind, d.payload, d.delivery_status FROM kflow_document d WHERE d.connection_id = ? AND d.kind IN ('requisitions', 'requests') AND d.stage = ? AND d.delivery_status IN ('draft', 'sent') AND NOT EXISTS (SELECT 1 FROM kflow_procurement p WHERE p.document_id = d.id) ORDER BY d.id DESC", [$c->getId(), 'erp-integration']) : [];
        foreach ($documents as &$doc) $doc['payload'] = json_decode($doc['payload'], true);
        foreach ($result['rows'] as &$row) {
            $row['files'] = 'receipts' === $view ? $this->db->fetchAllAssociative('SELECT id, filename, created_at FROM kflow_procurement_file WHERE procurement_id = ? ORDER BY id DESC', [$row['id']]) : [];
            $row['invitations'] = [];
            if (in_array($view, ['rfq','portal'], true) && isset($row['state']['rfq'])) foreach ($this->store->invitations($c->getId(), (int)$row['id']) as $invitation) {
                $invitation['url'] = $this->generateUrl('kflow_supplier_quote', ['token'=>$invitation['token']], UrlGeneratorInterface::ABSOLUTE_URL);
                unset($invitation['token'], $invitation['token_encrypted'], $invitation['token_hash']);
                $row['invitations'][(int)$invitation['supplier_id']] = $invitation;
            }
        }
        $response = $this->render('kflow/procurement/index.html.twig', $result + ['view' => $view, 'title' => self::VIEWS[$view][1], 'page' => $page, 'q' => $q, 'suppliers' => $suppliers, 'documents' => $documents, 'metrics' => $this->store->metrics($c->getId()), 'statuses' => ProcurementFlow::STATUS, 'receiptActions' => ProcurementFlow::ACTIONS]);
        $response->headers->set('Cache-Control', 'private, no-store'); return $response;
    }

    #[Route('/action/{action}', name: 'kflow_procurement_action', methods: ['POST'])]
    public function action(string $action, Request $request): Response
    {
        if (!isset(self::ACTION_MENUS[$action])) throw $this->createNotFoundException();
        $c = $this->scope(self::ACTION_MENUS[$action]);
        if (!$this->isCsrfTokenValid('procurement', (string) $request->request->get('_token'))) throw $this->createAccessDeniedException('Sessão expirada. Atualize a página.');
        $i = $request->request->all();
        $view = (string) $request->request->get('view', 'requisitions');
        if (!isset(self::VIEWS[$view]) || !$this->access->can($this->getUser(), self::VIEWS[$view][0])) {
            foreach (self::VIEWS as $key => $definition) if (self::ACTION_MENUS[$action] === $definition[0]) { $view = $key; break; }
        }
        try {
            $invitationResult = null;
            if ('start' === $action) $this->store->start($c, $request->request->getInt('document'), $i);
            elseif ('supplier' === $action) $this->store->supplier($c, $i);
            elseif ('supplier_review' === $action) $this->store->reviewSupplier($c, $request->request->getInt('supplier'), $this->getUser()->getId(), $i);
            elseif ('upload' === $action) $this->upload($c, $request);
            else {
                $this->store->change($c, $request->request->getInt('id'), $request->request->getInt('revision'), $action, $i, $this->getUser()->getUserIdentifier(), $this->getUser()->getId());
                if ('rfq' === $action) $invitationResult = $this->sendInvitations($c, $request->request->getInt('id'));
            }
            $message = 'Registro confirmado no KFlow360.';
            if ($invitationResult) $message .= sprintf(' %d convite(s) preparado(s) por e-mail%s.', $invitationResult['sent'], $invitationResult['failed'] ? sprintf('; %d requer(em) reenvio manual', $invitationResult['failed']) : '');
            $this->addFlash('success', $message);
        } catch (\InvalidArgumentException $e) { $this->addFlash('warning', $e->getMessage()); }
        return $this->redirectToRoute('kflow_procurement', ['view' => $view], Response::HTTP_SEE_OTHER);
    }

    private function upload(ErpConnection $c, Request $request): void
    {
        $row = $this->store->get($c->getId(), $request->request->getInt('id'));
        $file = $request->files->get('file');
        if (!$file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile || !$file->isValid() || $file->getSize() > 5 * 1024 * 1024 || !in_array($file->getMimeType(), ['image/jpeg', 'image/png', 'application/pdf'], true)) throw new \InvalidArgumentException('Envie JPG, PNG ou PDF de até 5 MB.');
        $key = bin2hex(random_bytes(24)); $dir = $this->getParameter('kernel.project_dir').'/var/procurement-files';
        $name = mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 180); $mime = $file->getMimeType();
        $file->move($dir, $key);
        try {
            $this->db->transactional(function () use ($row, $name, $key, $mime, $c): void {
                $this->db->insert('kflow_procurement_file', ['procurement_id' => $row['id'], 'filename' => $name, 'storage_key' => $key, 'mime' => $mime, 'actor_id' => $this->getUser()->getId()]);
                $this->audit->record('procurement.attachment', 'Compras', (string) $row['id'], $c->getCompany()?->getId(), [], ['filename' => $name]);
            });
        } catch (\Throwable $e) { unlink($dir.'/'.$key); throw $e; }
    }

    /** @return array{sent: int, failed: int} */
    private function sendInvitations(ErpConnection $connection, int $procurement): array
    {
        $sent = 0; $failed = 0;
        foreach ($this->store->invitations($connection->getId(), $procurement) as $invitation) {
            if (empty($invitation['email']) || !filter_var($invitation['email'], FILTER_VALIDATE_EMAIL)) continue;
            $url = $this->generateUrl('kflow_supplier_quote', ['token' => $invitation['token']], UrlGeneratorInterface::ABSOLUTE_URL);
            try {
                $message = (new Email())
                    ->from($this->emailSender)
                    ->to((string) $invitation['email'])
                    ->subject(sprintf('KFlow360 · Cotação RFQ-%d', $procurement))
                    ->text(sprintf("Olá, %s.\n\nVocê foi convidado a responder a cotação RFQ-%d até %s.\nAcesse o link protegido: %s\n\nOs valores permanecerão lacrados até todos os convidados responderem.\n", $invitation['name'], $procurement, (new \DateTimeImmutable((string) $invitation['expires_at']))->format('d/m/Y H:i'), $url));
                $this->mailer->send($message);
                $this->db->update('kflow_quote_invitation', ['sent_at' => date('Y-m-d H:i:s')], ['id' => $invitation['id']]);
                ++$sent;
            } catch (\Throwable) { ++$failed; }
        }
        $this->audit->record('procurement.invitations', 'Compras', (string) $procurement, $connection->getCompany()?->getId(), [], ['sent' => $sent, 'failed' => $failed]);
        return ['sent' => $sent, 'failed' => $failed];
    }

    #[Route('/file/{id}', name: 'kflow_procurement_file', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function download(int $id): Response
    {
        $c = $this->scope('receipts');
        $file = $this->db->fetchAssociative('SELECT f.* FROM kflow_procurement_file f JOIN kflow_procurement p ON p.id = f.procurement_id WHERE f.id = ? AND p.connection_id = ?', [$id, $c->getId()]);
        if (!$file) throw $this->createNotFoundException();
        $response = new BinaryFileResponse($this->getParameter('kernel.project_dir').'/var/procurement-files/'.$file['storage_key']);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $file['filename']);
        $response->headers->set('Cache-Control', 'private, no-store'); $response->headers->set('X-Content-Type-Options', 'nosniff');
        return $response;
    }
}

<?php

namespace App\Controller;

use App\Entity\{ErpConnection, User};
use App\Service\{ApprovalLevels,PlatformRequester,PortalApproval};
use App\Service\{KFlowAccess, PurchasingCatalog, ProcessGateway, IntegrationFields, DatabaseSchemaInspector};
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response, RequestStack};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/kflow/purchasing')]
#[IsGranted('ROLE_USER')]
final class PurchasingController extends AbstractController
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Connection $db, private readonly KFlowAccess $access, private readonly ProcessGateway $gateway, private readonly DatabaseSchemaInspector $schema, private readonly \App\Service\LookupCatalog $lookups, private readonly \App\Service\OperationalAudit $operationalAudit, private readonly RequestStack $requestStack,private readonly \App\Service\ProductDerivations $derivations, private readonly \Psr\Log\LoggerInterface $logger, private readonly \App\Service\DocumentVerification $verification, private readonly \App\Service\ErpRequesterProfile $requesterProfiles, private readonly \App\Service\MovementHistory $movementHistory, private readonly PortalApproval $portalApproval, private readonly ApprovalLevels $rules, private readonly PlatformRequester $platform,private readonly \App\Service\DepartmentAllocation $departments,private readonly \App\Service\PurchaseDraft $drafts,private readonly \App\Service\ManagementView $management) {}

    private function connection(string $menu): ErpConnection
    {
        $user = $this->getUser();
        if (!$user instanceof User || ('' !== $menu && !$this->access->can($user, $menu))) throw $this->createAccessDeniedException();
        $company = $this->access->activeCompany($user);
        $erp = $this->access->activeErp($user);
        $connection = $company && $erp ? $this->em->getRepository(ErpConnection::class)->findOneBy(['company' => $company, 'erpName' => $erp, 'isActive' => true]) : null;
        // Sessões anteriores à seleção de ERP não podem transformar uma tela válida em 404.
        // Mantém o seletor no topo e escolhe uma conexão permitida apenas como recuperação.
        if (!$connection && $company instanceof \App\Entity\Company) {
            $allowed = $this->access->availableErps($user);
            $connections = array_values(array_filter(
                $this->em->getRepository(ErpConnection::class)->findBy(['company' => $company, 'isActive' => true], ['erpName' => 'ASC']),
                static fn (ErpConnection $candidate): bool => in_array($candidate->getErpName(), $allowed, true),
            ));
            usort($connections, static fn (ErpConnection $left, ErpConnection $right): int => ('Senior' === $left->getErpName() ? -1 : ('Senior' === $right->getErpName() ? 1 : strcasecmp($left->getErpName(), $right->getErpName()))));
            $connection = $connections[0] ?? null;
            if ($connection instanceof ErpConnection) $this->requestStack->getSession()?->set('kflow_selected_erp', $connection->getErpName());
        }
        if (!$connection) throw $this->createNotFoundException('Selecione uma empresa e um ERP ativo em Conectar ERP.');
        return $connection;
    }

    /** @return array<string, string> */
    private function documentContext(ErpConnection $connection, ?User $author=null, bool $allowLocal=true): array
    {
        $user = $author ?? $this->getUser();
        if (!$user instanceof User) throw $this->createAccessDeniedException();
        $settings = $connection->getSettingsForMethod($connection->getConnectionMethod() ?? '');
        $membership=$this->platform->membership($connection,$user);
        $local=$allowLocal && PlatformRequester::local($membership);
        $membership ??= $author ? null : $this->access->activeMembership($user);
        $requesterCode=$local ? ($this->platform->technicalCode($connection) ?? PlatformRequester::LOGIN) : ($membership?->getErpIdentifier() ?: $user->getUserIdentifier());
        $requesterName=(!$local ? $membership?->getErpDisplayName() : null) ?: ($user->getFullName() ?: $user->getUserIdentifier());
        $fixed=trim((string)$membership?->getErpCostCenterCode());
        $profile=($local || $fixed!=='') ? ['cost_center'=>$fixed] : $this->requesterProfiles->preview($connection,$requesterCode);
        $costCenter=$profile['cost_center'];
        $costCenterMessage=!empty($profile['pending'])?'Consultando o centro de custo em segundo plano.':(!empty($profile['unavailable'])?'Consulta do ERP temporariamente indisponível.':'');

        return [
            'company_code' => trim((string) ($settings['company_code'] ?? '')),
            'branch_code' => trim((string) ($settings['branch_code'] ?? '')),
            'erp_requester_code' => $requesterCode,
            'platform_only'=>$local,'fixed_center'=>$fixed!=='',
            'application_user_code' => $local ? $requesterCode : ($membership?->getErpIdentifier() ?? ''),
            'request_date' => (new \DateTimeImmutable('now',new \DateTimeZone('America/Sao_Paulo')))->format('Y-m-d'),
            'requester' => $requesterName,
            'cost_center' => $costCenter,
            'cost_center_message' => $costCenterMessage,
        ];
    }

    /** @param array<string, mixed> $input @param array<string, string> $context */
    private function applyDocumentContext(array $input, array $context): array
    {
        foreach (['company_code', 'branch_code', 'erp_requester_code', 'requester'] as $key) $input[$key] = $context[$key];
        $input['application_user_code']=$context['application_user_code'];
        if ($context['platform_only'] || $context['fixed_center']) {
            $input['cost_center']=$context['cost_center'];
        }
        foreach (['application_user_code','request_date'] as $key) if (empty($input[$key])) $input[$key]=$context[$key];
        if ('' === trim((string) ($input['cost_center'] ?? '')) && '' !== $context['cost_center']) $input['cost_center'] = $context['cost_center'];
        return $input;
    }

    private function process(string $process): void { if (!isset(PurchasingCatalog::CARDS[$process])) throw $this->createNotFoundException(); }
    private function formContext(ErpConnection $c,User $user,string $kind,int $doc=0): array
    {
        $key=[$c->getId(),$user->getId(),$kind,$doc];
        $request=$this->requestStack->getCurrentRequest();
        $drafts=$this->drafts->listing($key);
        $selected=$request->isMethod('POST')?$request->request->getString('draft_revision'):$request->query->getString('draft');
        $draft=null;
        foreach ($drafts as $row) {
            if (($doc>0 && (int)$row['document_id']!==$doc) || $selected!==$row['revision']) continue;
            $key[3]=(int)$row['document_id'];
            $draft=$this->drafts->get($key);
            if (($draft['revision']??'')!==$selected) $draft=null;
            break;
        }
        if ($selected!=='' && !$draft) throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException('Rascunho já atualizado ou enviado. Reabra a lista.');
        return ['writeMethod'=>$c->getConnectionMethod()??'database','departments'=>$this->departments->options($c,$user),'restricted'=>$this->departments->restricted($c,$user),'drafts'=>$drafts,'draft'=>$draft,'draftKey'=>$key,'unit'=>$c->getId()];
    }

    private function draftResponse(array $context, Request $r): Response
    {
        try { return $this->json(['revision'=>$this->drafts->save($context['draftKey'],$r)]); }
        catch (\InvalidArgumentException|\JsonException $e) { return $this->json(['error'=>$e->getMessage()],422); }
    }

    #[Route('/priorities', name:'kflow_purchase_priorities', methods:['GET'])]
    public function priorities(Request $r,\App\Service\PurchaseOrderFeed $feed): Response
    {
        $kind=$r->query->getString('kind');
        $c=$this->connection($kind==='product-needs'?'product_needs':$this->documentMenu($kind));
        if ($r->query->getInt('unit')!==$c->getId()) throw $this->createAccessDeniedException();
        $this->schema->releaseSession();
        try { $rows=$feed->priorities($c); }
        catch (\Throwable) { $rows=[]; }
        return $this->json(['rows'=>$rows],200,['Cache-Control'=>'private,no-store']);
    }

    #[Route('/department-centers',name:'kflow_department_centers',methods:['GET'])]
    public function centers(Request $r, \App\Service\Finance\FinanceDirectory $directory): Response
    {
        $kind=$r->query->getString('kind');
        $c=$this->connection($kind==='product-needs'?'product_needs':$this->documentMenu($kind));
        if ($this->departments->restricted($c,$this->getUser()) || $c->getId()!==$r->query->getInt('unit')) throw $this->createAccessDeniedException();
        try {
            return $this->json($directory->search($c,$this->getUser(),'center',$r->query->getString('q'),$r->query->getInt('page',1)),200,['Cache-Control'=>'private, no-store']);
        } catch (\Throwable) { return $this->json(['error'=>'Não foi possível carregar os centros. Tente novamente ou escolha um departamento cadastrado.'],502); }
    }

    private function documentMenu(string $kind): string
    {
        return match ($kind) {
            'requests' => 'solicitation',
            'requisitions' => 'requisition',
            'purchase-orders' => 'orders',
            default => throw $this->createNotFoundException(),
        };
    }
    private function token(Request $request, string $id): void { if (!$this->isCsrfTokenValid($id, (string) $request->request->get('_token'))) throw $this->createAccessDeniedException('Atualize a página e tente novamente.'); }
    private function bindings(ErpConnection $c, string $process): array
    {
        $rows = $this->db->fetchAllAssociative('SELECT * FROM kflow_process_binding WHERE connection_id = ? AND process = ? ORDER BY id', [$c->getId(), $process]);
        foreach ($rows as &$row) $row['config'] = json_decode($row['config'], true, 512, JSON_THROW_ON_ERROR);
        if ($process==='purchase-orders' && !array_filter($rows,fn($row)=>($row['config']['purpose']??'')==='create') && $c->getConnectionMethod()==='webservice' && strcasecmp($c->getErpName(),'Senior')===0) {
            try {
                \App\Service\SeniorSupply::wsdl($c);
                $preset=\App\Service\SeniorPurchasingContract::presets($process)['senior-gravar-ordem'];
                $rows[]=['id'=>-708,'label'=>$preset['label'],'config'=>['_branch_order'=>true]+$preset['config']];
            } catch (\InvalidArgumentException) {}
        }
        return $rows;
    }
    private function lineDepartments(ErpConnection $c, User $author, array $context,array $items): array
    {
        $resolved=[];
        foreach ($items as &$line) {
            $key=$line['department_choice']??'';
            if ($key==='') continue;
            $selection=$resolved[$key]??=$this->departments->choose($c,$author,$key,$context);
            $line['_line_department']=$selection['department'];
            $line['cost_center']=$selection['cost_center'];
        }
        unset($line);
        return $items;
    }

    private function directRequestBinding(ErpConnection $c, string $kind): ?int
    {
        if (!in_array($kind,['requests','requisitions'],true) || $c->getConnectionMethod() !== 'webservice'
            || strcasecmp($c->getErpName(),'Senior') !== 0) return null;
        $organization = strtoupper(trim((string)$c->getCompany()->getOrganization()?->getName()));
        if (!in_array($organization,['WLM','SUPER'],true)) return null;
        return PortalApproval::directBinding($organization,$kind,$this->bindings($c,$kind));
    }

    private function binding(ErpConnection $c, string $process, int $id): array
    {
        foreach ($this->bindings($c, $process) as $row) if ((int) $row['id'] === $id) return $row;
        throw $this->createNotFoundException('Vínculo não encontrado nesta empresa e ERP.');
    }
    private function confirmReadOrder(array $doc,ErpConnection $c,string $number,string $state='unconfirmed'):void
    {
        $id=(int)$doc['id'];
        $receipt='OC '.$number;
        $data=$doc['payload'];
        $data['_erp_number']=$number;
        $data['_portal_approval']['revision']=PortalApproval::revision($data);
        $this->db->transactional(function()use($id,$receipt,$data,$c,$state){
            $this->db->fetchOne('SELECT id FROM erp_connection WHERE id=? FOR UPDATE',[$c->getId()]);
            if ($this->db->fetchOne("SELECT id FROM kflow_document WHERE connection_id=? AND kind='purchase-orders' AND receipt=?",[$c->getId(),$receipt]))
                throw new \InvalidArgumentException('Ordem já vinculada. Atualize a tela.');
            if (1!==$this->db->update('kflow_document',['payload'=>json_encode($data,JSON_THROW_ON_ERROR),'delivery_status'=>'sent','receipt'=>$receipt],
                ['id'=>$id,'connection_id'=>$c->getId(),'delivery_status'=>$state]))
                throw new \InvalidArgumentException('O estado desta ordem mudou. Atualize a tela.');
            $this->audit($c,'document.sent',['receipt'=>$receipt,'source'=>'Senior GetDBInfo','verification'=>'header_and_lines'],$id);
        });
        $this->addFlash('success',$receipt.' confirmada por consulta ao Senior.');
    }

    private function audit(ErpConnection $c, string $action, array $details, ?int $document = null): void
    {
        $this->db->insert('kflow_process_audit', ['connection_id' => $c->getId(), 'document_id' => $document, 'actor_id' => $this->getUser()->getId(), 'action' => $action, 'details' => json_encode($details, JSON_THROW_ON_ERROR)]);
        $this->operationalAudit->record($action, 'Processo ERP', $document ? (string) $document : null, $c->getCompany()->getId(), [], $details);
    }

    /** @param array<string, mixed> $payload @param array<string, array<string, mixed>> $fields */
    private function assertRequiredDocumentData(array $payload, array $fields): void
    {
        foreach ($fields as $key => $field) {
            if (str_starts_with($key, 'new_product_') && empty($payload['new_product'])) continue;
            if (empty($field['required'])) continue;
            $value = $payload[$key] ?? null;
            if (!is_scalar($value) || '' === trim((string) $value)) {
                throw new \InvalidArgumentException('Complete o dado obrigatório antes de integrar: '.$field['label'].'.');
            }
        }
    }

    /** @param array<string, mixed> $payload @param array<string, mixed> $config */
    private function assertSeniorPresetItems(array $payload, array $config): void
    {
        $preset = (string) ($config['preset'] ?? '');
        if (!in_array($preset, ['senior-requisicao-agrupada', 'senior-gerar-solicitacao', 'senior-gravar-ordem'], true)) return;
        if (!ctype_digit((string) ($payload['erp_requester_code'] ?? '')) || (int) $payload['erp_requester_code'] <= 0) throw new \InvalidArgumentException('Vincule o codigo numerico do usuario Senior ao usuario da plataforma antes de enviar.');
        $items = $payload['items'] ?? [];
        if (!is_array($items) || [] === $items) throw new \InvalidArgumentException('Adicione pelo menos um item antes de enviar ao ERP.');
        foreach ($items as $index => $item) {
            if (!is_array($item)) throw new \InvalidArgumentException('Item '.($index + 1).' inválido.');
            \App\Service\MeaningfulObservation::validate((string)($item['notes']??''));
            if(mb_strlen((string)($item['notes']??''))>(int)($config['item_notes_max_length']??1000))throw new \InvalidArgumentException('Item '.($index+1).': observação maior que o limite de '.($config['item_notes_max_length']??1000).' caracteres do ERP.');
            $minimum=max(0,min(4000,(int)($config['item_notes_min_length']??0))); if ($minimum===50) $minimum=20;
            if(mb_strlen(trim((string)($item['notes']??'')))<$minimum)throw new \InvalidArgumentException('Item '.($index+1).': descreva a aplicação na observação com pelo menos '.$minimum.' caracteres, conforme exigido pelo ERP.');
            $type = 'service' === ($item['type'] ?? '') ? 'serviço' : 'produto';
            $code = 'service' === ($item['type'] ?? '') ? ($item['service_code'] ?? '') : ($item['product_code'] ?? '');
            foreach (['code' => $code, 'unit' => $item['unit'] ?? '', 'quantity' => $item['quantity'] ?? ''] as $field => $value) {
                if ('' === trim((string) $value) || ('quantity' === $field && (float) $value <= 0)) throw new \InvalidArgumentException('Complete código, unidade e quantidade do '.$type.' no item '.($index + 1).'.');
            }
            if ('' === trim((string) ($item['transaction_code'] ?? ''))) throw new \InvalidArgumentException('Informe a transação do '.$type.' no item '.($index + 1).' ou a transação padrão do documento.');
            if ('senior-gerar-solicitacao' === $preset) {
                if ('' === trim((string) ($item['delivery_date'] ?? ''))) throw new \InvalidArgumentException('Informe a previsão de entrega do item '.($index + 1).' antes de enviar a solicitação Senior.');
                if ('produto' === $type && '' === trim((string) ($item['warehouse'] ?? ''))) throw new \InvalidArgumentException('Informe o depósito do produto no item '.($index + 1).' antes de enviar a solicitação Senior.');
            }
        }
    }

    #[Route('/approvals', name: 'kflow_approvals', methods: ['GET'])]
    public function approvals(\App\Service\ProcurementStore $procurement, Request $request): Response
    {
        if (!$request->query->getBoolean('local') && \App\Service\PortalApproval::canApprove($this->getUser())) return $this->redirectToRoute('kflow_portal_approvals');
        $c = $this->connection('approval');
        $local = $procurement->listing($c->getId(), 'approvals', '', 1);
        $estimatedTotal = array_sum(array_map(static fn (array $row): int => (int) ($row['state']['estimated_total'] ?? ((int) ($row['state']['unit'] ?? 0) * (float) ($row['state']['quantity'] ?? 0))), $local['rows']));
        return $this->render('kflow/purchasing/approvals.html.twig', ['erp' => $c->getErpName(), 'procurement' => $local, 'localEstimatedTotal' => $estimatedTotal]);
    }

    #[Route('/approvals/local/bulk', name: 'kflow_local_approvals_bulk', methods: ['POST'])]
    public function bulkLocalApprovals(Request $request, \App\Service\ProcurementStore $procurement): Response
    {
        $c = $this->connection('approval');
        $this->token($request, 'local-approvals-bulk');
        $decision = (string) $request->request->get('decision');
        if (!in_array($decision, ['approve', 'reject'], true)) throw $this->createAccessDeniedException();
        $note = trim((string) $request->request->get('note'));
        if ('' === $note || mb_strlen($note) > 2000) {
            $this->addFlash('warning', 'Registre uma justificativa de até 2.000 caracteres para a decisão em lote.');
            return $this->redirectToRoute('kflow_approvals',['local'=>1]);
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) $request->request->all('ids')), static fn (int $id): bool => $id > 0)));
        if ([] === $ids || count($ids) > 50) {
            $this->addFlash('warning', 'Selecione entre uma e cinquenta pendências locais.');
            return $this->redirectToRoute('kflow_approvals',['local'=>1]);
        }
        $processed = 0;
        $failed = 0;
        foreach ($ids as $id) {
            try {
                $row = $procurement->get($c->getId(), $id);
                if (!in_array($row['state']['status'] ?? '', ['pending', 'analysis'], true)) throw new \InvalidArgumentException();
                $procurement->change($c, $id, (int) $row['revision'], $decision, ['note' => $note], $this->getUser()->getUserIdentifier(), $this->getUser()->getId());
                ++$processed;
            } catch (\Throwable) {
                ++$failed;
            }
        }
        $this->addFlash($failed ? 'warning' : 'success', sprintf('%d decisão(ões) confirmada(s)%s.', $processed, $failed ? sprintf('; %d pendência(s) foram atualizadas por outra pessoa ou exigem revisão.', $failed) : ''));

        return $this->redirectToRoute('kflow_approvals',['local'=>1]);
    }

    #[Route('/bindings/{process}', name: 'kflow_process_bindings', methods: ['GET', 'POST'])]
    public function configure(string $process, Request $request): Response
    {
        $this->process($process);
        $c = $this->connection('connections');
        $id = $request->query->getInt('id');
        $existing = $id ? $this->binding($c, $process, $id) : null;
        $config = $existing['config'] ?? ['method' => $c->getConnectionMethod() ?? 'database', 'purpose' => PurchasingCatalog::supportsDocument($process) ? 'create' : 'approval', 'mapping' => []];
        $label = $existing['label'] ?? '';
        $error = null;
        if ($request->isMethod('POST') && 'catalog-filters' === (string) $request->request->get('action')) {
            $this->token($request, 'catalog-filters-'.$process);
            $method = (string) $request->request->get('filter_method', $c->getConnectionMethod() ?? 'database');
            if (!in_array($method, ['database', 'api', 'webservice'], true)) throw $this->createAccessDeniedException();
            $values = static function (mixed $selected, string $manual): array {
                $selected = is_array($selected) ? $selected : [];
                $manual = preg_split('/[,;\\r\\n]+/', $manual) ?: [];
                return array_values(array_unique(array_filter(array_map(static fn (mixed $value): string => trim((string) $value), [...$selected, ...$manual]), static fn (string $value): bool => '' !== $value)));
            };
            $filters = (array) $request->request->all('filters');
            $settings = $c->getSettingsForMethod($method);
            $settings['product_catalog_filters'][$process] = [
                'origins' => $values($filters['origins'] ?? [], (string) ($filters['origins_manual'] ?? '')),
                'families' => $values($filters['families'] ?? [], (string) ($filters['families_manual'] ?? '')),
            ];
            $c->setSettingsForMethod($method, $settings);
            $this->em->flush();
            $this->audit($c, 'catalog.filters.saved', ['process' => $process, 'method' => $method, 'filters' => $settings['product_catalog_filters'][$process]]);
            $this->addFlash('success', 'Origens e famílias salvas. A lista de produtos deste processo seguirá somente esses vínculos.');
            return $this->redirectToRoute('kflow_process_bindings', ['process' => $process]);
        }
        if ($request->isMethod('POST')) {
            $this->token($request, 'process-binding-'.$process);
            $config = $request->request->all('config');
            if (($config['purpose'] ?? '') !== 'create' || !PurchasingCatalog::supportsDocument($process)
                || ($existing && $existing['config']['purpose'] !== 'create')) {
                throw $this->createAccessDeniedException('Aprovações são configuradas em Níveis e alçadas.');
            }
            $label = mb_substr(trim((string) $request->request->get('label')), 0, 120);
            try {
                if ('' === $label) throw new \InvalidArgumentException('Dê um nome ao vínculo.');
                $config = $this->gateway->validate($c, $config);
                $data = ['label' => $label, 'config' => json_encode($config, JSON_THROW_ON_ERROR)];
                if ($id) $this->db->update('kflow_process_binding', $data, ['id' => $id, 'connection_id' => $c->getId()]);
                else $this->db->insert('kflow_process_binding', $data + ['connection_id' => $c->getId(), 'process' => $process]);
                $this->audit($c, 'binding.saved', ['process' => $process, 'label' => $label, 'config' => $config]);
                $this->addFlash('success', 'Vínculo salvo. A configuração não envia dados ao ERP.');
                return $this->redirectToRoute('kflow_process_bindings', ['process' => $process]);
            } catch (\InvalidArgumentException $e) { $error = $e->getMessage(); }
            catch (\Throwable $e) { $error = 'Não foi possível salvar. Confira a conexão e use um nome exclusivo para o vínculo.'; }
        } else {
            $presetProcess = ('approval' === ($config['purpose'] ?? '') ? $process.'-approval' : $process);
            $preset = \App\Service\SeniorPurchasingContract::preset($presetProcess, (string) $request->query->get('preset'));
            if ($preset && 'Senior' === $c->getErpName()) {
                $config = $preset['config'];
                $label = $preset['label'];
            }
            foreach (['method', 'purpose', 'table'] as $key) if ($request->query->has($key)) $config[$key] = (string) $request->query->get($key);
        }
        $method = in_array($config['method'] ?? '', ['database', 'api', 'webservice'], true) ? $config['method'] : 'database';
        $settings = $c->getSettingsForMethod($method);
        $catalogFilters = (array) ($settings['product_catalog_filters'][$process] ?? ['origins' => [], 'families' => []]);
        $catalogOptions = PurchasingCatalog::supportsDocument($process) ? $this->lookups->productFilterOptions($c) : ['origins' => [], 'families' => []];
        $fields = 'create' === ($config['purpose'] ?? '') ? IntegrationFields::forConnection($c, $process, PurchasingCatalog::fields($process)) : ['id' => ['label' => 'Identificador'], 'description' => ['label' => 'Descrição / objeto'], 'requester' => ['label' => 'Solicitante'], 'amount' => ['label' => 'Valor'], 'date' => ['label' => 'Data'], 'document' => ['label' => 'Documento']];
        $tables = 'database' === $method ? $this->schema->tables($settings) : ['tables' => [], 'error' => null];
        $columns = 'database' === $method && !empty($config['table']) ? $this->schema->columns($settings, $config['table']) : ['columns' => [], 'error' => null];
        $webServices = array_values(array_filter((array) ($settings['webservices'] ?? []), static fn ($service): bool => is_array($service) && !empty($service['id']) && !empty($service['active'])));
        $presetProcess = ('approval' === ($config['purpose'] ?? '') ? $process.'-approval' : $process);
        return $this->render('kflow/purchasing/bindings.html.twig', ['process' => $process, 'title' => PurchasingCatalog::CARDS[$process], 'erp' => $c->getErpName(), 'bindings' => $this->bindings($c, $process), 'config' => $config, 'label' => $label, 'fields' => $fields, 'itemFields' => PurchasingCatalog::itemFields(), 'tables' => $tables['tables'], 'columns' => $columns['columns'], 'error' => $error ?? $tables['error'] ?? $columns['error'], 'id' => $id, 'webServices' => $webServices, 'catalogFilters' => $catalogFilters, 'catalogOptions' => $catalogOptions, 'contractPresets' => 'Senior' === $c->getErpName() ? \App\Service\SeniorPurchasingContract::presets($presetProcess) : []]);
    }

    #[Route('/approvals/{process}', name: 'kflow_approval_items', methods: ['GET','POST'])]
    public function items(string $process, Request $request): Response
    {
        if ($request->isMethod('POST')) throw $this->createAccessDeniedException('As decisões são registradas somente no KFlow360.');
        return $this->redirectToRoute('kflow_approvals');
    }

    private function layoutFields(ErpConnection $c, string $kind, bool $editor = false): array
    {
        $fields = IntegrationFields::forConnection($c, $kind, PurchasingCatalog::fields($kind));
        if (in_array($kind, ['requests', 'requisitions'], true)) {
            unset($fields['requester_approval']);
            $fields['notes'] ??= PurchasingCatalog::fields($kind)['notes'];
        }
        $rules = $c->getSettingsForMethod($c->getConnectionMethod())['document_layout'][$kind] ?? [];
        if (!$editor && $kind==='purchase-orders' && $c->getErpName()==='Senior' && $c->getConnectionMethod()==='webservice') {
            $fields['supplier_code'] ??= PurchasingCatalog::fields($kind)['supplier_code'];
            $rules['supplier_code']['visibility']='required';
        }
        foreach ($fields as $key => &$field) {
            $rule = $rules[$key] ?? [];
            $field['position'] = $rule['position'] ?? (array_search($key, array_keys($fields), true) + 1);
            $field['wide'] = $rule['wide'] ?? ($field['type'] === 'textarea');
            $field['visibility'] = $rule['visibility'] ?? (!empty($field['required']) ? 'required' : 'optional');
            $field['required'] = $field['visibility'] === 'required';
            if ($key === 'notes' && in_array($kind, ['requests', 'requisitions'], true)) {
                $field['visibility'] = 'required';
                $field['required'] = true;
                $field['observation'] = true;
            }
            if (array_key_exists($key, PurchasingCatalog::operationalDefaults($kind, ''))) {
                $field['visibility'] = 'managed';
                $field['required'] = false;
            }
        }
        unset($field);
        uasort($fields, static fn ($a,$b) => $a['position'] <=> $b['position']);
        return $editor ? $fields : array_filter($fields, static fn ($field) => $field['visibility'] !== 'hidden');
    }

    #[Route('/documents/{kind}/layout', name: 'kflow_document_layout', requirements: ['kind' => 'requests|requisitions|purchase-orders'], methods: ['GET','POST'])]
    public function layout(string $kind, Request $request): Response
    {
        $c = $this->connection('connections');
        $fields = $this->layoutFields($c, $kind, true);
        $locked = ['company_code','branch_code','erp_requester_code','requester','product','quantity','new_product','new_product_name','new_product_unit','new_product_ncm','new_product_specification'];
        if (in_array($kind, ['requests', 'requisitions'], true)) $locked[] = 'notes';
        $editable = array_diff_key($fields, array_flip($locked));
        $token = 'document-layout-'.$c->getId().'-'.$kind;
        if ($request->isMethod('POST')) {
            $this->token($request, $token);
            $method = $c->getConnectionMethod();
            $settings = $c->getSettingsForMethod($method);
            foreach (array_intersect_key($request->request->all('rules'), $editable) as $key => $rule) {
                if (!in_array($rule['visibility'] ?? '', ['required','optional','hidden'], true)) throw $this->createNotFoundException();
                $settings['document_layout'][$kind][$key] = ['visibility'=>$rule['visibility'],'position'=>max(1,min(999,(int)($rule['position'] ?? 1))),'wide'=>isset($rule['wide'])];
            }
            $c->setSettingsForMethod($method,$settings);
            $this->em->flush();
            return $this->redirectToRoute('kflow_documents',['kind'=>$kind]);
        }
        return $this->render('kflow/purchasing/layout.html.twig',['fields'=>$editable,'kind'=>$kind,'token'=>$token,'title'=>PurchasingCatalog::CARDS[$kind]]);
    }

    #[Route('/needs', name: 'kflow_product_needs', methods: ['GET','POST'])]
    public function productNeeds(Request $request, \App\Service\ProductNeedRouting $routing): Response
    {
        $c=$this->connection('product_needs');$user=$this->getUser();
        $context=$this->documentContext($c)+$this->formContext($c,$user,'product-needs');$fields=$this->layoutFields($c,'requests');
        foreach (array_keys($fields) as $key) if ($key === 'new_product' || str_starts_with($key, 'new_product_')) unset($fields[$key]);
        if(!$c->getCompany()->projectsEnabled())foreach(['project','phase','reserve_stock'] as $key)unset($fields[$key]);
        $managed=PurchasingCatalog::operationalDefaults('requests',$context['branch_code']);
        $input=array_replace($context,$managed);$items=[];$error=null;
        $requestKey=(string)$request->request->get('request_key','');if(!preg_match('/^[a-f0-9]{48}$/D',$requestKey))$requestKey=bin2hex(random_bytes(24));
        if($request->isMethod('POST')){
            $this->token($request,'product-need');
            if ($request->request->getInt('form_unit',$c->getId())!==$c->getId()) throw $this->createAccessDeniedException('A filial mudou. Reabra a tela.');
            if ($request->request->getBoolean('save_draft')) return $this->draftResponse($context,$request);
            if(!preg_match('/^[a-f0-9]{48}$/D',(string)$request->request->get('request_key')))throw $this->createAccessDeniedException('Atualize a tela antes de salvar.');
            $input=array_replace($this->applyDocumentContext($request->request->all('data'),$context),$managed);
            try{
                $existing=$this->db->fetchOne('SELECT id FROM kflow_product_need WHERE request_key=? AND connection_id=? AND actor_id=?',[$requestKey,$c->getId(),$user->getId()]);
                if($existing)return $this->redirectToRoute('kflow_product_need',['id'=>$existing]);
                $items=PurchasingCatalog::validateItems(json_decode((string)$request->request->get('items_json','[]'),true,128,JSON_THROW_ON_ERROR),'requests');
                foreach ($items as $item) if ($item['new_product'] === '1') throw new \InvalidArgumentException('Cadastre o item no ERP antes de gerar uma necessidade: a classificação deve ser consultada no cadastro.');
                $input['need']=$input['notes']=PurchasingCatalog::justification($items);
                $input['product']=$items[0]['description']?:$items[0]['code'];$input['quantity']=$items[0]['quantity'];
                if(!$this->access->isPlatformAdmin($user))foreach(['processing_type','operation_type','system_identifier','external_identifier','approval_required'] as $technical)if(isset($fields[$technical]))$input[$technical]=$fields[$technical]['default']??'';
                $input['notes']=\App\Service\MeaningfulObservation::validate((string)($input['notes']??''));
                $choices=$request->getSession()->get('kflow_lookup_choices',[]);$tokens=$request->request->all('lookup_tokens');
                foreach(\App\Service\LookupCatalog::FIELDS as $key){
                    if(in_array($key,['product','service','requester','warehouse','cost_center','accounting_account','financial_account'],true)||empty($input[$key])||($input[$key]??null)===($context[$key]??null))continue;
                    $choice=$choices[$tokens[$key]??'']??null;$source=$this->lookups->source($c,'product-needs',$key);
                    if(!$choice||$choice['connection']!==$c->getId()||$choice['form']!=='product-needs'||$choice['field']!==$key||$choice['value']!==(string)$input[$key]||$choice['expires']<time()||$choice['source']!==hash('sha256',json_encode($source)))throw new \InvalidArgumentException('Selecione '.$key.' na lista da empresa ativa.');
                }
                if(!empty($input['application_user_code']))$input['erp_requester_code']=$input['application_user_code'];
                $data=PurchasingCatalog::validate($input,$fields);
                $context=$this->departments->choose($c,$user,$request->request->getString('department'),$context);
                $data=PlatformRequester::stamp($data,$context);
                if($context['platform_only'] || empty($context['application_user_code']))$data['notes'].=' Usuário '.$user->getUserIdentifier().', '.(new \DateTimeImmutable('now',new \DateTimeZone('America/Sao_Paulo')))->format('d/m/Y H:i:s').', efetuou a necessidade de produtos na plataforma Kflow360.';
                if ($context['platform_only'] || isset($data['_department'])) $items=PlatformRequester::authorItems($data,$items);
                if (!isset($data['_department']) && $context['fixed_center']) {
                    $data['cost_center']=$context['cost_center'];
                    $data['_fixed_center']=true;
                }
                $items=$this->lineDepartments($c,$user,$context,$items);
                $groups=$routing->groups($c,$items);
                foreach(array_keys($groups) as $kind)if(!$this->access->can($user,$this->documentMenu($kind)))throw $this->createAccessDeniedException('Seu acesso não permite o processo exigido pela classificação dos itens.');
                $dispatch=[];
                $id=$this->db->transactional(function()use($c,$user,$data,$items,$groups,$requestKey,$context,$request,&$dispatch):int{
                    $id=$this->db->fetchOne('INSERT INTO kflow_product_need(connection_id,actor_id,actor_name,payload,request_key) VALUES(?,?,?,?,?) ON CONFLICT(request_key) DO NOTHING RETURNING id',[$c->getId(),$user->getId(),$user->getUserIdentifier(),json_encode($data+['items'=>$items],JSON_THROW_ON_ERROR),$requestKey]);
                    if(!$id){$id=$this->db->fetchOne('SELECT id FROM kflow_product_need WHERE request_key=? AND connection_id=? AND actor_id=?',[$requestKey,$c->getId(),$user->getId()]);if(!$id)throw new \InvalidArgumentException('Identificador inválido. Reabra a tela.');return (int)$id;}
                    $this->drafts->finish($context['draftKey'],$request); foreach($groups as $kind=>$lines){
                        $payload=$data;foreach(PurchasingCatalog::fields($kind) as $key=>$field)if(!array_key_exists($key,$payload))$payload[$key]=$field['default']??'';
                        $payload=PurchasingCatalog::needDefaults($kind,$payload);
                        $payload['_product_need_id']=(int)$id;$payload['product']=$lines[0]['description']?:$lines[0]['code'];$payload['quantity']=$lines[0]['quantity'];
                        $payload['items']=PurchasingCatalog::applyItemDefaults($kind,$payload,$lines);$payload['item_count']=count($lines);$payload['estimated_total']=array_sum(array_map(fn($i)=>$i['quantity']*$i['estimated_unit_price'],$lines));
                        $key=substr(hash('sha256',$requestKey.'|'.$kind),0,48);
                        $document=(int)$this->db->fetchOne('INSERT INTO kflow_document(connection_id,kind,actor_id,payload,request_key) VALUES(?,?,?,?,?) RETURNING id',[$c->getId(),$kind,$user->getId(),json_encode($payload,JSON_THROW_ON_ERROR),$key]);
                        $payload['external_identifier']=(string)$document;
                    $binding=$this->directRequestBinding($c,$kind);
                    if ($request->request->getBoolean('confirmed_direct') && $binding && !PurchasingCatalog::requiresLocalReview($kind,$payload)) {
                        $payload=PortalApproval::directRequest($payload);
                        $dispatch[$document]=$binding;
                        $this->audit($c,'document.direct_request',['binding'=>$binding,'need'=>$id],$document);
                    } else {
                        $payload=PortalApproval::begin($this->rules,(int)$c->getId(),$kind,$user->getId(),$payload);
                    }
                    $this->db->update('kflow_document',['payload'=>json_encode($payload,JSON_THROW_ON_ERROR)],['id'=>$document]);
                        $this->db->insert('kflow_product_need_document',['need_id'=>$id,'document_id'=>$document,'kind'=>$kind]);$this->audit($c,'document.created.from_need',['need_id'=>$id,'kind'=>$kind],$document);
                    }
                    return (int)$id;
                });
                foreach ($dispatch as $document=>$binding) {
                    try {
                        $this->documentResponse($document,$request->duplicate(null,['action'=>'send','binding'=>$binding]),null,true);
                    } catch (\Throwable $error) {
                        $this->logger->error('Need dispatch failed',['id'=>$document,'type'=>$error::class]);
                        $this->addFlash('warning','Confira a situação do documento #'.$document.' antes de tentar novamente.');
                    }
                }
                $this->addFlash('success','Necessidade salva. Confira a situação de cada documento abaixo.');
                return $this->redirectToRoute('kflow_product_need',['id'=>$id]);
            }catch(\InvalidArgumentException|\JsonException $e){$error=$e instanceof \JsonException?'Revise os itens e tente novamente.':$e->getMessage();}
            catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){throw $e;}
            catch(\Throwable $e){
                $this->logger->error('product_need.save_failed',['connection'=>$c->getId(),'error_type'=>$e::class]);
                $error='Não foi possível concluir a conferência e salvar a necessidade. Os itens permanecem nesta tela. Tente novamente; o mesmo pedido não será duplicado.';
            }
        }
        [$scope,$scopeValues]=$this->movementHistory->scope($user);
        $from=" FROM (SELECT n.*, 'document' AS source, 'product-needs' AS type FROM kflow_product_need n) x JOIN erp_connection e ON e.id=x.connection_id JOIN company c ON c.id=e.company_id WHERE x.connection_id=? AND ".$scope;
        $values=[$c->getId(),...$scopeValues];
        try{$needFilters=\App\Service\MovementHistory::filters($request->query->all());}
        catch(\InvalidArgumentException $e){$error=$e->getMessage();$needFilters=\App\Service\MovementHistory::filters([]);}
        if (!$request->query->has('date_from') && !$request->query->getBoolean('all')) $needFilters['date_from']=$needFilters['date_to']=\App\Service\MovementHistory::today();
        $needFilters['author']=mb_substr(trim((string)$request->query->get('author','')),0,180);
        foreach(['date_from','date_to'] as $key)if($needFilters[$key]!==''){
            $date=new \DateTimeImmutable($needFilters[$key],new \DateTimeZone('America/Sao_Paulo'));
            if($key==='date_to')$date=$date->modify('+1 day');
            $from.=$key==='date_from'?' AND x.created_at >= ?':' AND x.created_at < ?';
            $values[]=$date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
        foreach(['author'=>"x.actor_name",'requester'=>"concat_ws(' ',x.payload->>'requester',x.payload->>'erp_requester_code',x.payload#>>'{_labels,requester}')"] as $key=>$expression)if($needFilters[$key]!==''){
            $from.=' AND '.$expression.' ILIKE ?';$values[]='%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$needFilters[$key]).'%';
        }
        $total=(int)$this->db->fetchOne('SELECT COUNT(*)'.$from,$values);
        $page=max(1,min($request->query->getInt('page',1),max(1,(int)ceil($total/5))));
        $history=$this->db->fetchAllAssociative('SELECT x.id,x.actor_name,x.created_at'.$from.' ORDER BY x.id DESC LIMIT 5 OFFSET '.(($page-1)*5),$values);
        return $this->render('kflow/purchasing/needs.html.twig',['board'=>$this->management->summary($user,$c,$request,'product-needs'),'automaticRequest'=>$this->directRequestBinding($c,'requests') && $this->directRequestBinding($c,'requisitions'),'needMode'=>true,'needFilters'=>$needFilters,'needHistory'=>$history,'needTotal'=>$total,'needPage'=>$page,'kind'=>'requests','title'=>'Necessidade de Produtos','fields'=>$fields,'error'=>$error,'input'=>$input,'items'=>$items,'requestKey'=>$requestKey,'lookupFields'=>\App\Service\LookupCatalog::FIELDS,'lookupTokens'=>$request->request->all('lookup_tokens'),'erp'=>$c->getErpName(),'context'=>$context,'lockedFields'=>['company_code','branch_code','erp_requester_code','requester']]);
    }

    #[Route('/need/{id}', name: 'kflow_product_need', requirements:['id'=>'\d+'], methods:['GET'])]
    public function productNeed(int $id):Response
    {
        $c=$this->connection('product_needs');$need=$this->db->fetchAssociative('SELECT * FROM kflow_product_need WHERE id=? AND connection_id=?',[$id,$c->getId()]);
        if(!$need||!$this->movementHistory->canRead($this->getUser(),$c->getId(),(int)$need['actor_id']))throw $this->createNotFoundException();
        $documents=$this->db->fetchAllAssociative('SELECT d.* FROM kflow_document d JOIN kflow_product_need_document n ON n.document_id=d.id WHERE n.need_id=? ORDER BY d.id',[$id]);
        foreach($documents as &$doc){$doc['decisions']=$this->db->fetchAllAssociative("SELECT a.action,a.created_at,a.details::jsonb->>'level' AS level,a.details::jsonb->>'reason' AS reason,u.username FROM kflow_process_audit a LEFT JOIN app_user u ON u.id=a.actor_id WHERE a.connection_id=? AND a.document_id=? AND a.action IN ('document.portal.approved','document.portal.rejected') ORDER BY a.id",[$c->getId(),$doc['id']]);$doc['verification']=$doc['delivery_status']==='draft'?null:$this->verification->status((int)$doc['id']);$doc['bindings']=array_values(array_filter($this->bindings($c,$doc['kind']),fn($b)=>$b['config']['purpose']==='create'));}unset($doc);
        return $this->render('kflow/purchasing/need.html.twig',['need'=>$need,'documents'=>$documents]);
    }


    #[Route('/documents/{kind}', name: 'kflow_documents', requirements: ['kind' => 'requests|requisitions|purchase-orders'], methods: ['GET', 'POST'])]
    public function documents(string $kind, Request $request, ?\App\Service\PurchaseOrderFeed $orderLookup=null): Response
    {
        if (!PurchasingCatalog::supportsDocument($kind)) throw $this->createNotFoundException();
        $c = $this->connection($this->documentMenu($kind));
        $fields = $this->layoutFields($c, $kind);
        $editing=$request->attributes->get('_editing_document');
        $directBinding=$editing ? null : $this->directRequestBinding($c,$kind);
        $author=$editing ? $this->em->find(User::class,(int)$editing['actor_id']) : null;
        if ($editing && !$author) throw $this->createNotFoundException('Autor do documento não encontrado.');
        $context = $this->documentContext($c,$author)+$this->formContext($c,$this->getUser(),$kind,(int)($editing['id']??0));
        if (!$c->getCompany()->projectsEnabled()) {
            foreach (['project', 'phase', 'reserve_stock'] as $field) unset($fields[$field]);
        }
        $error = null;
        $managed = PurchasingCatalog::operationalDefaults($kind, $context['branch_code']);
        $input = array_replace($context, $managed);
        $items = [];
        $sources=[];
        $origin=null;
        $originId=$request->query->getInt('invoice');
        if ($originId) {
            if ($kind!=='purchase-orders' || $editing || !$this->access->can($this->getUser(),'receipts') || $request->query->getInt('source')) throw $this->createAccessDeniedException();
            $origin=json_decode($this->db->fetchOne("SELECT detail FROM kflow_inbound WHERE id=? AND actor_id=? AND connection_id=? AND state='physical'",[$originId,$this->getUser()->getId(),$c->getId()])?:'null',true);
            if (!$origin || $origin['scope']!==\App\Service\Finance\PayableContract::context($c)['scope']) throw $this->createAccessDeniedException();
            if (!empty($origin['order'])) return $this->redirectToRoute('kflow_document',['id'=>$origin['order']]);
            if (!\App\Service\InvoiceOrigin::eligible($origin)) {
                $this->addFlash('warning','Esta nota já indica uma ordem. Confira o vínculo existente.');
                return $this->redirectToRoute('kflow_incoming',['id'=>$originId]);
            }
            $items=\App\Service\InvoiceOrigin::lines($origin);
            $input['supplier_name']=$origin['supplier'];
            $input['notes']='Regularização da NF '.$origin['number'].' série '.$origin['series'].' de '.$origin['supplier'];
            $input['order_date']=date('Y-m-d');
        }
        $sourceId=$request->query->getInt('source');
        if ($kind==='purchase-orders' && !$editing && $this->access->can($this->getUser(),'solicitation')) {
            [$scope,$values]=$this->movementHistory->scope($this->getUser());
            $sources=$this->db->fetchAllAssociative("SELECT x.id,x.payload->>'product' AS label FROM
                (SELECT d.*,d.kind AS type,'document' AS source FROM kflow_document d) x
                JOIN erp_connection e ON e.id=x.connection_id JOIN company c ON c.id=e.company_id
                WHERE x.connection_id=? AND x.kind='requests' AND ($scope)
                AND x.delivery_status NOT IN ('failed','rejected','sending','unconfirmed')
                AND x.payload#>>'{_portal_approval,decision}'='approved' ORDER BY x.id DESC LIMIT 100",[$c->getId(),...$values]);
            if ($sourceId) {
                if (!in_array($sourceId,array_map('intval',array_column($sources,'id')),true)) throw $this->createAccessDeniedException();
                $source=json_decode($this->db->fetchOne("SELECT payload FROM kflow_document WHERE id=? AND connection_id=? AND kind='requests'",[$sourceId,$c->getId()]),true);
                if (!PortalApproval::status($source)['approved'] || !empty($source['new_product'])) throw $this->createAccessDeniedException();
                foreach ($source['items'] as $item) {
                    foreach (['transaction_code','erp_requester_code','application_user_code','department_choice','_line_department','cost_center'] as $key) unset($item[$key]);
                    $item['estimated_unit_price']=0;
                    $items[]=$item;
                }
                $input['notes']=$source['notes']??'';
            }
        } else $sourceId=0;
        $savedInput=$editing?json_decode($editing['payload'],true):[];
        if($editing){$input=array_replace($this->applyDocumentContext($savedInput,$context),$managed);$items=$input['items']??[];}
        $requestKey = (string) $request->request->get('request_key', '');
        if($editing)$requestKey=$editing['request_key'];
        if (!preg_match('/^[a-f0-9]{48}$/D', $requestKey)) $requestKey = bin2hex(random_bytes(24));
        if ($request->isMethod('POST')) {
            $this->token($request, 'document-'.$kind);
            if ($request->request->getInt('form_unit',$c->getId())!==$c->getId()) throw $this->createAccessDeniedException('A filial mudou. Reabra a tela.');
            if ($request->request->getBoolean('save_draft')) return $this->draftResponse($context,$request);
            $input = array_replace($this->applyDocumentContext($request->request->all('data'), $context), $managed);
            if (!$this->access->isPlatformAdmin($this->getUser())) {
                foreach (['processing_type', 'operation_type', 'system_identifier', 'external_identifier', 'approval_required'] as $technical) {
                    if (isset($fields[$technical])) $input[$technical] = $fields[$technical]['default'] ?? '';
                }
            }
            try {
                $itemsJson = (string) $request->request->get('items_json', '[]');
                $itemsInput = json_decode($itemsJson, true, 128, JSON_THROW_ON_ERROR);
                $items = PurchasingCatalog::validateItems($itemsInput, $kind);
                if ($managed) {
                    $input['need']=$input['notes']=PurchasingCatalog::justification($items);
                    if (array_filter($items,fn($item)=>!empty($item['new_product'])) && empty($input['new_product'])) throw new \InvalidArgumentException('Finalize o cadastro do item novo antes de enviar.');
                }
                $firstItem = $items[0];
                // Saving is local. The selected product/derivation is checked against
                // the ERP before transmission, so an ERP outage cannot lose a draft.
                $input['product'] = (string) ($firstItem['description'] ?: $firstItem['code']);
                $input['quantity'] = (string) $firstItem['quantity'];
                $warehouseFromItem = '' === trim((string) ($input['warehouse'] ?? ''));
                if ($warehouseFromItem) $input['warehouse'] = (string) $firstItem['warehouse'];
                $labels = [];
                $tokens = $request->request->all('lookup_tokens');
                $choices = $request->getSession()->get('kflow_lookup_choices', []);
                $newProduct = '1' === (string) ($input['new_product'] ?? '0');
                foreach ($fields as $key => $field) {
                    // Product is a summary derived from the validated item lines above,
                    // not a selectable header field with its own lookup token.
                    if (in_array($key,['company_code','branch_code','erp_requester_code','requester','product'],true)) continue;
                    if (array_key_exists($key, $managed)) continue;
                    // An item-level depot is not a separate header lookup selection.
                    if ('warehouse' === $key && $warehouseFromItem) continue;
                    if (in_array($key, ['application_user_code', 'cost_center'], true) && ($input[$key]??'') === $context[$key]) continue;
                    // The stored document was already validated in this connection.
                    // Only an unchanged selection can be kept without a new session token.
                    if ($editing && isset($savedInput[$key]) && (string)($input[$key]??'') === (string)$savedInput[$key]) {
                        if (isset($savedInput['_labels'][$key])) $labels[$key]=$savedInput['_labels'][$key];
                        continue;
                    }
                    if ('' === trim((string) ($input[$key] ?? ''))) continue;
                    if ($newProduct && 'product' === $key) continue;
                    $isLookup = in_array($key, \App\Service\LookupCatalog::FIELDS, true);
                    if (!$isLookup) foreach (['database', 'api', 'webservice'] as $method) if (!empty($c->getSettingsForMethod($method)['lookup_sources'][$kind][$key]['enabled'])) $isLookup = true;
                    if (!$isLookup) continue;
                    $choice = $choices[$tokens[$key] ?? ''] ?? null;
                    $source = $this->lookups->source($c, $kind, $key);
                    if (!$choice || $choice['connection'] !== $c->getId() || $choice['form'] !== $kind || $choice['field'] !== $key || $choice['value'] !== (string) $input[$key] || $choice['expires'] < time() || $choice['source'] !== hash('sha256', json_encode($source))) throw new \InvalidArgumentException('Selecione '.$field['label'].' na lista vinculada.');
                    $labels[$key] = $choice['label'];
                }
                if ($managed && '' !== trim((string) ($input['application_user_code'] ?? ''))) {
                    // The default membership or a validated directory choice identifies
                    // the ERP requester. The platform actor remains in the audit record.
                    $input['erp_requester_code'] = $input['application_user_code'];
                    $labels['application_user_code'] ??= $context['requester'];
                }
                if (in_array($kind,['requests','requisitions'],true)) $input['notes']=\App\Service\MeaningfulObservation::validate((string)($input['notes']??''));
                $data = array_replace(PurchasingCatalog::validate($input, $fields), $managed);
                $context=$this->departments->choose($c,$this->getUser(),$request->request->getString('department'),$context);
                $data=PlatformRequester::stamp($data,$context);
                if ($managed && ($context['platform_only'] || empty($context['application_user_code']))) {
                    $login=($author ?? $this->getUser())->getUserIdentifier();
                    if (!str_contains($data['notes'],'Usuário '.$login.', ')) {
                        $data['notes'].=' Usuário '.$login.', '.(new \DateTimeImmutable('now',new \DateTimeZone('America/Sao_Paulo')))->format('d/m/Y H:i:s').', efetuou '.($kind==='requests'?'a solicitação':'a requisição').' na plataforma Kflow360.';
                    }
                }
                if (!isset($data['_department']) && $context['fixed_center']) {
                    $data['cost_center']=$context['cost_center'];
                    $data['_fixed_center']=true;
                }
                $items = PurchasingCatalog::applyItemDefaults($kind, $data, $items);
                if ($context['platform_only'] || isset($data['_department'])) $items=PlatformRequester::authorItems($data,$items);
                if (!empty($data['new_product'])) $labels['product'] = $data['new_product_name'];
                if ($managed || $origin) $items=$this->lineDepartments($c,$author??$this->getUser(),$context,$items);
                if ($sourceId) $data['_source_request']=$sourceId;
                if ($origin) {
                    if (!$request->request->getBoolean('checked_origin') || (string)($data['processing_type']??'1')!=='1' || count($items)!==count($origin['items']))
                        throw new \InvalidArgumentException('Confirme a inexistência de OC e mantenha todos os itens da nota.');
                    try {
                        if ($orderLookup->entryByKey($c,$origin['key'])) throw new \LogicException();
                        $orderLookup->verifyInvoiceSupplier($c,$origin['tax_id'],(string)$data['supplier_code']);
                        if (!empty($origin['electronic'])) {
                            $fresh=$orderLookup->electronicDetail($c,$origin['key'],true);
                            if (!\App\Service\InvoiceOrigin::eligible($fresh) || $fresh['items']!=$origin['items']) throw new \LogicException();
                        }
                    } catch (\Throwable) { throw new \InvalidArgumentException('Confira a entrada fiscal, o CNPJ do fornecedor e os itens no Senior. Sem confirmação, nenhuma ordem foi criada.'); }
                    foreach ($items as $n=>$line) {
                        $nfLine=$origin['items'][$n];
                        if ((float)$line['quantity']!==(float)$nfLine['qCom'] || (float)$line['estimated_unit_price']!==(float)$nfLine['vUnCom'] || mb_strtoupper($nfLine['uCom'])!==$line['unit'])
                            throw new \InvalidArgumentException('Confira quantidade, unidade e preço do item '.($n+1).' da nota antes de criar a OC.');
                        if (empty($line['cost_center']) && empty($data['cost_center'])) throw new \InvalidArgumentException('Selecione o centro de custo para o item '.($n+1).'.');
                    }
                    $data['_inbound_id']=$originId;
                }
                $data['_labels'] = $labels;
                $data['items'] = $items;
                $data['item_count'] = count($items);
                $data['estimated_total'] = round(array_sum(array_map(static fn (array $item): float => (float) $item['quantity'] * (float) $item['estimated_unit_price'], $items)), 6);
                $key = (string) $request->request->get('request_key');
                if (!preg_match('/^[a-f0-9]{48}$/D', $key)) throw new \InvalidArgumentException('Atualize a página antes de salvar.');
                if($editing){
                    $documentId=$this->db->transactional(function()use($editing,$c,$data,$request,$context):int{
                        $current=$this->db->fetchAssociative('SELECT * FROM kflow_document WHERE id=? AND connection_id=? FOR UPDATE',[$editing['id'],$c->getId()]);
                        $v=$this->db->fetchAssociative('SELECT * FROM kflow_document_verification WHERE document_id=? FOR UPDATE',[$editing['id']]);
                        if(!$current||!\App\Service\DocumentEditPolicy::allowed($current['delivery_status'],$v?:null))throw new \InvalidArgumentException('O documento foi enviado ou está em conferência. Reabra o documento.');
                        if(!hash_equals(hash('sha256',$current['payload']),(string)$request->request->get('edit_revision')))throw new \InvalidArgumentException('Este documento mudou durante a edição. Reabra para evitar sobrescrever outra alteração.');
                        $this->drafts->finish($context['draftKey'],$request); $old=json_decode($current['payload'],true);$next=$data;
                        foreach($old as $field=>$value)if(str_starts_with($field,'_')&&!in_array($field,['_labels','_portal_approval','_department','_platform_only','_fixed_center'],true))$next[$field]=$value;
                        $next['external_identifier']=$old['external_identifier']??(string)$current['id'];
                        $next=PortalApproval::begin($this->rules,(int)$c->getId(),$current['kind'],(int)$current['actor_id'],$next);
                        $this->db->update('kflow_document',['payload'=>json_encode($next,JSON_THROW_ON_ERROR)],['id'=>$current['id']]);
                        $this->audit($c,'document.edited',['before'=>$old,'after'=>$next],(int)$current['id']);return (int)$current['id'];
                    });
                    $this->addFlash('success','Alterações salvas. Documento reenviado para aprovação desde o primeiro nível.');
                    return $this->redirectToRoute('kflow_document',['id'=>$documentId]);
                }
                $sendNow=false;
                $documentId = $this->db->transactional(function () use ($c, $kind, $data, $key,$context,$request,&$sendNow,$directBinding,$originId,$origin): int {
                    if ($origin) {
                        $raw=$this->db->fetchOne("SELECT detail FROM kflow_inbound WHERE id=? AND connection_id=? AND actor_id=? AND state='physical' FOR UPDATE",[$originId,$c->getId(),$this->getUser()->getId()]);
                        $locked=json_decode($raw?:'null',true);
                        if ($locked && !empty($locked['order'])) return (int)$locked['order'];
                        if (!$locked || $locked!==$origin) throw new \InvalidArgumentException('A nota mudou. Reabra a conferência.');
                    }
                    $id = $this->db->fetchOne('INSERT INTO kflow_document (connection_id, kind, actor_id, payload, request_key) VALUES (?, ?, ?, ?, ?) ON CONFLICT (request_key) DO NOTHING RETURNING id', [$c->getId(), $kind, $this->getUser()->getId(), json_encode($data, JSON_THROW_ON_ERROR), $key]);
                    if (!$id) {
                        $id = $this->db->fetchOne('SELECT id FROM kflow_document WHERE request_key = ? AND connection_id = ? AND kind = ? AND actor_id = ?', [$key, $c->getId(), $kind, $this->getUser()->getId()]);
                        if (!$id) throw new \InvalidArgumentException('Identificador de envio inválido. Atualize a página.');
                        return (int) $id;
                    }
                    if ($origin) {
                        $event=['action'=>'origin-order','actor'=>$this->getUser()->getUserIdentifier(),'at'=>gmdate('c'),'note'=>'OC interna #'.$id.' encaminhada para aprovação.'];
                        $locked['order']=(int)$id;
                        $this->db->executeStatement('UPDATE kflow_inbound SET detail=?,events=events||CAST(? AS jsonb) WHERE id=? AND connection_id=?',[json_encode($locked,JSON_THROW_ON_ERROR),json_encode([$event],JSON_THROW_ON_ERROR),$originId,$c->getId()]);
                    }
                    if (empty($data['external_identifier'])) $data['external_identifier']=(string)$id;
                    $this->drafts->finish($context['draftKey'],$request);
                    $sendNow=$directBinding!==null && $request->request->getBoolean('confirmed_direct') && !PurchasingCatalog::requiresLocalReview($kind,$data);
                    $data=$sendNow ? PortalApproval::directRequest($data) : PortalApproval::begin($this->rules,(int)$c->getId(),$kind,$this->getUser()->getId(),$data);
                    $this->db->update('kflow_document',['payload'=>json_encode($data,JSON_THROW_ON_ERROR)],['id'=>$id,'connection_id'=>$c->getId()]);
                    $this->audit($c, 'document.created', ['kind' => $kind, 'new_product' => !empty($data['new_product'])], (int) $id);
                    if ($sendNow) $this->audit($c,'document.direct_request',['binding'=>$directBinding],(int)$id);
                    return (int) $id;
                });
                if ($sendNow) {
                    try {
                        return $this->documentResponse($documentId,$request->duplicate(null,[
                            'action'=>'send','binding'=>$directBinding,
                        ]),null,true);
                    } catch (\Throwable $error) {
                        $this->logger->error('Direct request failed',['id'=>$documentId,'type'=>get_class($error)]);
                        $this->addFlash('warning','Solicitação salva. Confira a situação do envio neste documento antes de tentar novamente.');
                        return $this->redirectToRoute('kflow_document',['id'=>$documentId]);
                    }
                }
                if (!empty($data['new_product']) && 'purchase-orders' !== $kind) {
                    $this->addFlash('success', 'Documento salvo. Agora revise os semelhantes e abra o fluxo do novo cadastro.');
                    return $this->redirectToRoute('kflow_write', ['form' => 'products', 'method' => $c->getConnectionMethod() ?? 'database', 'action' => 'insert', 'source_document' => $documentId, 'data' => ['product_name' => $data['new_product_name'], 'unit' => $data['new_product_unit'], 'ncm' => $data['new_product_ncm']]]);
                }
                $this->addFlash('success', 'Documento salvo. Confira a situação abaixo.');
                return $this->redirectToRoute('kflow_document', ['id' => $documentId]);
            } catch (\InvalidArgumentException|\JsonException $e) { $error = $e instanceof \JsonException ? 'Os itens do documento não puderam ser interpretados. Reabra o editor de itens.' : $e->getMessage(); }
            catch (\Throwable $e) { $this->logger->error('Document save failed', ['kind'=>$kind,'exception_class'=>get_class($e)]); $error = 'Não foi possível concluir o salvamento. Seus campos foram preservados nesta tela; tente novamente.'; }
        }
        $lookupFields = \App\Service\LookupCatalog::FIELDS;
        foreach (['database', 'api', 'webservice'] as $method) foreach ($c->getSettingsForMethod($method)['lookup_sources'][$kind] ?? [] as $key => $source) if (!empty($source['enabled'])) $lookupFields[] = $key;
        $page = max(1, $request->query->getInt('page', 1));
        $total = 0; $docs = []; // The daily history component reads only five rows in the selected branch.
        return $this->render('kflow/purchasing/documents.html.twig', ['origin'=>$origin,'originId'=>$originId,'sources'=>$sources,'sourceId'=>$sourceId,'automaticRequest'=>$directBinding!==null,'board'=>$this->management->summary($this->getUser(),$c,$request,$kind),'editRevision'=>$editing?hash('sha256',$editing['payload']):'', 'editing'=> $editing, 'kind' => $kind, 'title' => PurchasingCatalog::CARDS[$kind], 'fields' => $fields, 'documents' => $docs, 'page' => $page, 'total' => $total, 'error' => $error, 'input' => $input, 'items' => $items, 'requestKey' => $requestKey, 'lookupFields' => $lookupFields, 'lookupTokens' => $request->request->all('lookup_tokens'), 'erp' => $c->getErpName(), 'stages' => PurchasingCatalog::STAGES, 'context' => $context, 'lockedFields' => ['company_code', 'branch_code', 'erp_requester_code', 'requester']]);
    }

    #[Route('/requester-profile', name: 'kflow_requester_profile', methods: ['GET'])]
    public function requesterProfile(Request $request): Response
    {
        $c=$this->connection('');$user=$this->getUser();$id=$request->query->getInt('document');
        if($id){
            $doc=$this->db->fetchAssociative('SELECT actor_id,payload,kind FROM kflow_document WHERE id=? AND connection_id=?',[$id,$c->getId()]);
            $assigned=$doc && PortalApproval::participant($user,(int)$doc['actor_id'],PortalApproval::status(json_decode($doc['payload'],true)));
            if(!$doc || (!$this->movementHistory->canRead($user,(int)$c->getId(),(int)$doc['actor_id']) && !$assigned))throw $this->createNotFoundException();
            if(!$this->access->can($user,$this->documentMenu($doc['kind'])) && !$assigned)throw $this->createAccessDeniedException();
            $payload=json_decode($doc['payload'],true);
            if (!empty($payload['_platform_only']) || !empty($payload['_department']) || !empty($payload['cost_center'])) return $this->json(['cost_center'=>$payload['cost_center']]);
            $identifier=(string)($payload['erp_requester_code']??'');
        }else{
            if(!$this->access->can($user,'requisition') && !$this->access->can($user,'solicitation') && !$this->access->can($user,'product_needs') && !$this->access->can($user,'orders'))throw $this->createAccessDeniedException();
            $m=$this->platform->membership($c,$user);
            if (PlatformRequester::local($m) || trim((string)$m?->getErpCostCenterCode())!=='') return $this->json(['cost_center'=>$m->getErpCostCenterCode()??'']);
            $identifier=$this->access->activeMembership($user)?->getErpIdentifier() ?: $user->getUserIdentifier();
        }
        $this->schema->releaseSession();
        try{$result=$this->requesterProfiles->read($c,$identifier);}
        catch(\Throwable){$result=['cost_center'=>'','unavailable'=>true];}
        return $this->json($result,200,['Cache-Control'=>'private, no-store']);
    }

    #[Route('/approval-levels', name:'kflow_approval_levels', methods:['GET','POST'])]
    public function levels(Request $request): Response
    {
        $user=$this->getUser();
        if (!$this->access->canGovern($user)) throw $this->createAccessDeniedException();
        $c=$this->connection('connections');
        $kinds=ApprovalLevels::KINDS;
        $kind=$request->query->getString('kind','requests');
        $author=$request->query->getInt('author');
        if (!isset($kinds[$kind]) || $author<0) throw $this->createNotFoundException();
        $token='levels-'.$c->getId().'-'.$kind.'-'.$author;
        $error=null;
        if ($request->isMethod('POST')) {
            $this->token($request,$token);
            try {
                $this->rules->configure($c,$kind,$author,$request->request->all(),$user);
                $this->addFlash('success','Alçadas atualizadas para os próximos lançamentos e reenvios desta filial.');
                return $this->redirectToRoute('kflow_approval_levels',compact('kind','author'),303);
            } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException|\InvalidArgumentException $e) {
                $error=$e instanceof \InvalidArgumentException ? $e->getMessage() : 'Outra pessoa cadastrou a regra. Atualize a página.';
            }
        }
        $rules=$this->rules->rules($c->getId());
        $version='';
        $rows=[];
        foreach ($rules as $rule) {
            if ($rule['process']===$kind && (int)$rule['author_id']===$author) {
                $version=$rule['version'];
                foreach ($rule['levels'] as $level) $rows[]=['users'=>$level['users'],'limit'=>$level['cap']===null?'':number_format($level['cap']/100,2,',','.')];
            }
        }
        if ($error) {
            $rows=$request->request->all('levels');
            $version=$request->request->getString('version');
        }
        $rows=$rows ?: [['users'=>[],'limit'=>'']];
        $people=$this->rules->people($c,$kind,$user);
        if (!$this->access->isKAdmin($user)) {
            $rules=array_filter($rules,fn($r)=>!$r['author_id'] || isset($people['authors'][$r['author_id']]));
            if ($author && !isset($people['authors'][$author])) throw $this->createAccessDeniedException();
        }
        if ($kind==='finance') unset($people['eligible'][$author]);
        return $this->render('kflow/purchasing/levels.html.twig',compact('kinds','kind','author','rules','version','token','error','rows')+$people);
    }

    #[Route('/portal-approvals',name:'kflow_portal_approvals',methods:['GET','POST'])]
    public function portalApprovals(Request $request): Response
    {
        $user=$this->getUser();
        if (!PortalApproval::canApprove($user)) throw $this->createAccessDeniedException();
        $c=$this->connection('');
        $connection=(int)$c->getId();
        $kind=$request->query->getString('kind','all');
        $tab=$request->query->getString('tab','pending');
        $q=trim(mb_substr($request->query->getString('q'),0,90));
        $page=max(1,$request->query->getInt('page',1));
        if (!in_array($kind,['all','requisitions','requests','needs','purchase-orders'],true) || !in_array($tab,['pending','history'],true)) throw $this->createNotFoundException();
        $token='portal-queue-'.$connection;
        if ($request->isMethod('POST')) {
            $this->token($request,$token);
            if ($tab!=='pending') throw $this->createAccessDeniedException();
            $ids=array_unique($request->request->all('ids'));
            $one=$request->request->getString('one');
            if ($one!=='') $ids=[$one];
            $decision=$request->request->getString('decision');
            $reason=$request->request->getString('reason');
            $versions=$request->request->all('versions');
            $tokens=$request->request->all('steps');
            try {
                if (!$ids || count($ids)>20) throw new \InvalidArgumentException('Selecione de 1 a 20 documentos desta página.');
                $this->db->transactional(function() use($ids,$versions,$tokens,$connection,$user,$decision,$reason) {
                    sort($ids,SORT_NUMERIC);
                    foreach ($ids as $id) {
                        if (!is_string($id) || !ctype_digit($id)) throw new \InvalidArgumentException('Documento inválido.');
                        $this->portalApproval->approve((int)$id,$connection,$user,(string)($versions[$id]??''),$decision,(string)($tokens[$id]??''),$reason);
                    }
                });
                $this->addFlash('success',count($ids).' documento(s) processado(s). Confira em Minhas decisões.');
            } catch (\InvalidArgumentException $e) {
                $this->addFlash('warning',$e->getMessage().' A fila foi atualizada.');
            }
            return $this->redirectToRoute('kflow_portal_approvals',compact('kind','q','page'),303);
        }

        $params=[$connection];
        $from=' FROM kflow_document d LEFT JOIN app_user u ON u.id=d.actor_id ';
        $where="d.connection_id=? AND d.kind IN ('requests','requisitions','purchase-orders')";
        $history=$tab==='history';
        if ($history) {
            $from.=' JOIN kflow_process_audit a ON a.document_id=d.id AND a.connection_id=d.connection_id ';
            $where.=" AND a.actor_id=? AND a.action IN ('document.portal.approved','document.portal.rejected')";
            $params[]=$user->getId();
        } else {
            $legacy='TRUE';
            $params[]=(int)$user->getId();
            if (!PortalApproval::canApprove($user,0)) {
                $ids=array_unique([...$user->getApprovalUserIds(),$user->getId()]);
                $legacy='d.actor_id IN ('.implode(',',array_fill(0,count($ids),'?')).')';
                array_push($params,...array_values($ids));
            }
            $where.=" AND d.delivery_status IN ('draft','failed')
                AND (d.payload->>'_portal_approval' IS NULL OR d.payload#>>'{_portal_approval,decision}'='pending')
                AND CASE WHEN d.payload#>>'{_portal_approval,plan}' IS NOT NULL
                 THEN (d.payload#>'{_portal_approval,plan,current}')::jsonb @> jsonb_build_array(CAST(? AS int))
                 ELSE $legacy END";
        }
        if ($kind==='needs') $where.=" AND d.payload->>'_product_need_id' IS NOT NULL";
        elseif ($kind!=='all') { $where.=' AND d.kind=?';$params[]=$kind; }
        if ($q!=='') {
            $where.=" AND strpos(lower(concat_ws(' ',d.id,d.payload->>'_product_need_id',d.payload->>'requester',u.username,d.actor_name,d.payload->>'product',d.payload->>'items')),lower(?))>0";
            $params[]=ltrim($q,'#');
        }
        $from.=' WHERE '.$where;
        $total=(int)$this->db->fetchOne('SELECT count(*)'.$from,$params);
        $page=min($page,max(1,(int)ceil($total/20)));
        $select=$history?',a.action,a.details,a.created_at AS decided_at':'';
        $order=$history?'a.id DESC':'d.id ASC';
        $rows=$this->db->fetchAllAssociative('SELECT d.*,u.username,(SELECT string_agg(ref->>\'number\',\', \') FROM kflow_document_verification v CROSS JOIN LATERAL jsonb_array_elements(v.response_refs) ref WHERE v.document_id=d.id) AS erp_number'.$select.$from.' ORDER BY '.$order.' LIMIT 20 OFFSET '.(($page-1)*20),$params);
        foreach ($rows as &$row) {
            $row['payload']=json_decode($row['payload'],true);
            $row['approval']=PortalApproval::status($row['payload']);
            $row['erp_number']=$row['payload']['_erp_number']??$row['erp_number'];
            if ($history) $row['event']=json_decode($row['details'],true);
        }
        unset($row);
        return $this->render('kflow/purchasing/portal_approvals.html.twig',compact('rows','kind','q','tab','page','total','token','c'));
    }

    #[Route('/document/{id}/edit', name: 'kflow_document_edit', requirements:['id'=>'\d+'], methods:['GET','POST'])]
    public function editDocument(int $id,Request $request):Response
    {
        $c=$this->connection('');$doc=$this->db->fetchAssociative('SELECT * FROM kflow_document WHERE id=? AND connection_id=?',[$id,$c->getId()]);
        if(!$doc||!in_array($doc['kind'],['requests','requisitions'],true)||((int)$doc['actor_id']!==$this->getUser()->getId()&&!$this->access->isPlatformAdmin($this->getUser())))throw $this->createNotFoundException();
        $v=$this->db->fetchAssociative('SELECT * FROM kflow_document_verification WHERE document_id=?',[$id]);
        if(!\App\Service\DocumentEditPolicy::allowed($doc['delivery_status'],$v?:null)){$this->addFlash('warning','Confira o ERP antes de editar: há envio em andamento, retorno incerto ou documento confirmado.');return $this->redirectToRoute('kflow_document',['id'=>$id]);}
        $request->attributes->set('_editing_document',$doc);
        return $this->documents($doc['kind'],$request);
    }

    #[Route('/document/{id}', name: 'kflow_document', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function document(int $id, Request $request, \App\Service\PurchaseOrderFeed $orderFeed): Response
    {
        return $this->documentResponse($id,$request,$orderFeed);
    }

    private function documentResponse(int $id, Request $request, ?\App\Service\PurchaseOrderFeed $orderFeed, bool $createdHere=false): Response
    {
        $user = $this->getUser();
        $c = $this->connection('');
        $doc = $this->db->fetchAssociative('SELECT * FROM kflow_document WHERE id = ? AND connection_id = ?', [$id, $c->getId()]);
        if (!$doc) throw $this->createNotFoundException();
        $doc['payload']=json_decode($doc['payload'],true);
        $portalReview=PortalApproval::status($doc['payload']);
        $participant=PortalApproval::participant($user,(int)$doc['actor_id'],$portalReview);
        if (!$this->movementHistory->canRead($user,(int)$c->getId(),(int)$doc['actor_id']) && !$participant) throw $this->createNotFoundException();
        if (!$participant && !$this->access->can($user,$this->documentMenu((string)$doc['kind']))) throw $this->createAccessDeniedException();
        if ($request->isMethod('POST') && (int)$doc['actor_id']!==$user->getId() && !$participant && !$this->access->can($user,'approval')) throw $this->createAccessDeniedException();
        $portalRequired = \App\Service\PortalApproval::required($doc['kind']);
        $documentFields = $this->layoutFields($c, $doc['kind']);
        $registration = null;
        if (!empty($doc['payload']['_registration_write_id'])) {
            $registration = $this->db->fetchAssociative('SELECT id,status,workflow,receipt FROM kflow_erp_write WHERE id=? AND connection_id=? AND form=?', [(int) $doc['payload']['_registration_write_id'], $c->getId(), 'products']);
            if ($registration) $registration['workflow'] = json_decode((string) $registration['workflow'], true, 512, JSON_THROW_ON_ERROR) ?: \App\Service\RegistrationFlow::initial();
        }
        $lastStage = array_key_last(PurchasingCatalog::STAGES);
        $registrationReady = empty($doc['payload']['new_product']) || ($registration && 'confirmed' === $registration['status']);
        $requiresReview = $doc['kind']!=='purchase-orders' && PurchasingCatalog::requiresLocalReview($doc['kind'], $doc['payload']);
        $readyForErp = (!$requiresReview || $doc['stage'] === $lastStage) && $registrationReady && (!$portalRequired || $portalReview['approved']);
        $bindings = array_values(array_filter($this->bindings($c, $doc['kind']), static fn ($b) => 'create' === $b['config']['purpose']));
        if ($request->isMethod('POST')) {
            // Only the CSRF-validated insert above can dispatch a newly created request.
            if (!$createdHere) $this->token($request, 'document-'.$id);
            elseif (!in_array($doc['kind'],['requests','requisitions'],true) || ($doc['payload']['_portal_approval']['policy']??'')!=='direct-request'
                || (int)$doc['actor_id']!==$user->getId() || $request->request->get('action')!=='send'
                || $this->directRequestBinding($c,$doc['kind'])!==$request->request->getInt('binding')) {
                throw $this->createAccessDeniedException();
            }
            $action = (string) $request->request->get('action');
            try {
                if ($action==='check-order' && $doc['kind']==='purchase-orders' && $doc['delivery_status']==='unconfirmed' && $portalReview['approved']) {
                    $number=$orderFeed->reconcile($c,$doc['payload'],$doc['request_key']);
                    if (!$number) throw new \InvalidArgumentException('Sem correspondência única no Senior. Confira os itens com o suporte. Nenhum reenvio foi feito.');
                    $this->confirmReadOrder($doc,$c,$number);
                    return $this->redirectToRoute('kflow_document',['id'=>$id]);
                }
                if (in_array($action, ['portal-approve','portal-reject'], true)) {
                    $state=$this->portalApproval->approve($id,(int)$c->getId(),$user,$request->request->getString('approval_revision'),
                        $action==='portal-reject'?'rejected':'approved',$request->request->getString('step'),$request->request->getString('reason'));
                    $this->addFlash('success',match($state) {
                        'rejected'=>'Documento recusado. O envio ao ERP está bloqueado.',
                        'pending'=>'Nível aprovado. Documento encaminhado ao próximo nível.',
                        'unchanged'=>'Esta decisão já estava registrada.',
                        default=>'Aprovação concluída. Consulte o documento para enviar ao ERP.'
                    });
                    return $this->redirectToRoute('kflow_portal_approvals',[],303);
                } elseif ('complete-order' === $action) {
                    if ((int)$doc['actor_id']!==$user->getId() || 'purchase-orders' !== $doc['kind'] || 'draft' !== $doc['delivery_status']) throw new \InvalidArgumentException('Esta ordem não pode mais ser alterada nesta etapa.');
                    $input = $request->request->all('data');
                    $editable = ['supplier_code', 'supplier_name', 'order_number', 'purchase_transaction_product', 'purchase_transaction_service', 'order_date', 'freight_total', 'payment_term', 'close_order', 'processing_type', 'system_identifier', 'external_identifier', 'cost_center', 'delivery_address', 'notes'];
                    $originalOrder=json_encode($doc['payload'], JSON_THROW_ON_ERROR); $raw = $doc['payload'];
                    foreach ($editable as $key) if (array_key_exists($key, $input)) $raw[$key] = $input[$key];
                    $validated = PurchasingCatalog::validate($raw, PurchasingCatalog::fields('purchase-orders'));
                    foreach ($validated as $key => $value) $doc['payload'][$key] = $value;
                    $doc['payload']['items'] = PurchasingCatalog::applyItemDefaults('purchase-orders', $doc['payload'], (array) ($doc['payload']['items'] ?? []));
                    $updated=PortalApproval::begin($this->rules,(int)$c->getId(),'purchase-orders',(int)$doc['actor_id'],$doc['payload']);
                $changed=$this->db->executeStatement("UPDATE kflow_document SET payload=? WHERE id=? AND connection_id=? AND delivery_status='draft' AND payload::jsonb=CAST(? AS jsonb)",[json_encode($updated, JSON_THROW_ON_ERROR),$id,$c->getId(),$originalOrder]);
                if(!$changed) throw new \InvalidArgumentException('A ordem mudou. Atualize a página.');
                    $this->audit($c, 'document.order.completed', ['fields' => array_keys(array_filter($input, static fn ($value): bool => is_scalar($value) && '' !== trim((string) $value)))], $id);
                    $this->addFlash('success', 'Dados da ordem salvos. A versão atualizada segue para aprovação.');
                } elseif (in_array($action,['send','retry'],true)) {
                    if ((int)$doc['actor_id'] !== $user->getId() && !$participant) throw new \InvalidArgumentException('Somente o autor ou seu aprovador autorizado pode enviar este documento.');
                    if ($portalRequired && !$portalReview['approved']) throw new \InvalidArgumentException('Aguardando aprovação do responsável antes do envio ao ERP.');
                    if (!$readyForErp) throw new \InvalidArgumentException('Conclua todas as etapas e, quando houver item novo, confirme primeiro o cadastro no ERP.');
                    $local=!empty($doc['payload']['_platform_only']);
                    $savedCenter=$doc['payload']['cost_center']??'';
                    $doc['payload'] = array_replace($doc['payload'], PurchasingCatalog::operationalDefaults($doc['kind'], (string)($c->getSettingsForMethod($c->getConnectionMethod())['branch_code']??'')));
                    $allocated=!empty($doc['payload']['_department']) || !empty($doc['payload']['_fixed_center']);
                    if ($local || $allocated) $doc['payload']['cost_center']=$savedCenter;
                    $this->departments->verify($c,$doc['payload']);
                    if ($portalRequired) $doc['payload']['requester_approval']='N';
                    $doc['payload']['items'] = PurchasingCatalog::applyItemDefaults($doc['kind'], $doc['payload'], $doc['payload']['items'] ?? []);
                    $binding = $this->binding($c, $doc['kind'], $request->request->getInt('binding'));
                    if ($local) {
                        $doc['payload']=$this->platform->forDelivery($c,(int)$doc['actor_id'],$doc['payload']);
                    } elseif ($allocated) {
                        $doc['payload']['items']=PlatformRequester::authorItems($doc['payload'],$doc['payload']['items']);
                    } else if(!empty($binding['config']['require_item_cost_center'])||in_array($doc['kind'],['requests','requisitions'],true)){
                        try{$costCenter=$this->requesterProfiles->read($c,(string)$doc['payload']['erp_requester_code'])['cost_center'];}catch(\Throwable $e){if(!empty($binding['config']['require_item_cost_center']))throw new \InvalidArgumentException('Não foi possível consultar o centro de custo do requisitante no ERP. Confira a origem de usuários configurada.',0,$e);$costCenter='';}
                        if(!empty($binding['config']['require_item_cost_center'])&&$costCenter==='')throw new \InvalidArgumentException('Preencha o centro de custo no cadastro do usuário '.$doc['payload']['erp_requester_code'].' no ERP. O portal usa esse vínculo automaticamente.');
                        $doc['payload']['cost_center']=$costCenter;
                        foreach($doc['payload']['items'] as &$item)$item['cost_center']=$costCenter;unset($item);
                    }
                    foreach ($doc['payload']['items'] as &$line) {
                        if (!isset($line['_line_department'])) continue;
                        $selected=$line['_line_department'];
                        $this->departments->verify($c,['_department'=>$selected,'cost_center'=>$selected['cost_center']]);
                        $line['cost_center']=$selected['cost_center'];
                    }
                    unset($line);
                    if($action==='retry'){
                        foreach($request->request->all('retry_notes') as $index=>$notes)if(isset($doc['payload']['items'][$index])&&is_string($notes)&&trim($notes)!==trim((string)($doc['payload']['items'][$index]['notes']??'')))throw new \InvalidArgumentException('Para alterar observações, edite o documento e solicite nova aprovação antes de reenviar.');
                        if(($binding['config']['preset']??'')==='senior-gerar-solicitacao')$doc['payload']['request_number']='';
                    }
                    $originVerified=false;
                    if ($doc['kind']==='purchase-orders' && ($binding['config']['preset']??'')==='senior-gravar-ordem') {
                        foreach ([['mapping','payment_term','codCpg'],['product_item_mapping','cost_center','codCcu']] as [$group,$field,$target]) {
                            $mapped=$binding['config'][$group]??[];
                            if ($group==='product_item_mapping') $mapped+=($binding['config']['item_mapping']??[]);
                            if (!isset($mapped[$field]) && !in_array($target,$mapped,true)) $binding['config'][$group][$field]=$target;
                        }
                        if (!empty($doc['payload']['_inbound_id'])) {
                            if (!$orderFeed) throw new \InvalidArgumentException('Reabra a OC para conferir a nota.');
                            $originVerified=$orderFeed->verifyOriginProducts($c,$id,$doc['payload']);
                        }
                    }
                    $doc['payload'] = \App\Service\SeniorPurchasingContract::prepareRequisition($binding['config'], $doc['payload']);
                    $mappedFields = array_keys(array_merge(
                        (array) ($binding['config']['mapping'] ?? []),
                        (array) ($binding['config']['root_mapping'] ?? []),
                        (array) ($binding['config']['item_mapping'] ?? []),
                        (array) ($binding['config']['product_item_mapping'] ?? []),
                        (array) ($binding['config']['service_item_mapping'] ?? []),
                    ));
                    if(in_array($doc['kind'],['requests','requisitions'],true)) \App\Service\MeaningfulObservation::validate((string)($doc['payload']['notes']??''));
                    $this->assertRequiredDocumentData($doc['payload'], $documentFields);
                    $this->assertSeniorPresetItems($doc['payload'], $binding['config']);
                    if(!$originVerified && !empty($this->derivations->config($c)['enabled']))foreach($doc['payload']['items'] as &$line){
                        if(($line['type']??'product')!=='product')continue;
                        $choices=$this->derivations->list($c,array_replace($line['derivation_keys']??[],['product_code'=>$line['product_code']??$line['code']??'']));
                        $choice = \App\Service\ProductDerivations::select($choices, (string) ($line['derivation'] ?? ''), !empty($line['derivation_selected']));
                        $line['derivation'] = $choice['value']; $line['derivation_selected'] = true; $line['derivation_details'] = $choice;
                    }
                    unset($line);
                    // Required screen fields are validated above. ERP payload fields are governed by the selected contract.
                    if (!$mappedFields) throw new \InvalidArgumentException('Configure os campos de envio no vínculo selecionado.');
                    $verifyRequired=in_array($doc['kind'],['requests','requisitions'],true) || !empty($binding['config']['verification']['enabled']);
                    // Normalize only server-derived fields. The lock below still checks the exact pre-send revision.
                    if ($portalRequired) $doc['payload']['_portal_approval']['revision']=PortalApproval::revision($doc['payload']);
                    if($action==='retry')$this->verification->retry($id,$c,$binding,$doc['payload'],$user->getId(),$portalReview['revision']);
                    else $this->db->transactional(function() use($doc,$id,$c,$binding,$verifyRequired,$portalReview):void {
                        $this->portalApproval->assertApproved($id,(int)$c->getId(),$portalReview['revision']);
                        if (1 !== $this->db->executeStatement("UPDATE kflow_document SET delivery_status = 'sending', payload = ? WHERE id = ? AND connection_id = ? AND delivery_status = 'draft'", [json_encode($doc['payload'], JSON_THROW_ON_ERROR), $id, $c->getId()])) throw new \InvalidArgumentException('Este documento já foi enviado ou aguarda conferência.');
                        if($verifyRequired)$this->verification->begin($id,$binding);
                    });
                    $this->audit($c, 'document.send.started', ['binding' => $binding['id']], $id);
                    $receivedResponse = false;
                    $isSeniorOrder=$doc['kind']==='purchase-orders' && ($binding['config']['preset']??'')==='senior-gravar-ordem' && !$verifyRequired;
                    $erpDiagnostic='';
                    try {
                        $receipt = $this->gateway->create($c, $binding['config'], $doc['payload'], $doc['request_key'], function(array $response) use($id,$binding,$verifyRequired,&$receivedResponse,&$erpDiagnostic):void {
                            $receivedResponse=true;
                            $erpDiagnostic=\App\Service\SeniorDocumentReceipt::diagnostic($response);
                            if($verifyRequired)$this->verification->capture($id,$response,$binding['config']);
                        });
                        if($verifyRequired)$this->verification->acknowledged($id,true,$receipt);
                        else {
                        if ($doc['kind']==='purchase-orders' && preg_match('/^OC ([0-9]+)$/D',$receipt,$match)) {
                            $doc['payload']['_erp_number']=$match[1];
                            // The receipt is server-provided metadata on an already approved order.
                            $doc['payload']['_portal_approval']['revision']=PortalApproval::revision($doc['payload']);
                            $this->db->update('kflow_document',['payload'=>json_encode($doc['payload'],JSON_THROW_ON_ERROR),'delivery_status'=>'sent','receipt'=>$receipt],['id'=>$id]);
                        } else $this->db->update('kflow_document',['delivery_status'=>'sent','receipt'=>$receipt],['id'=>$id]);
                    }
                        $this->audit($c, $verifyRequired?'document.submitted':'document.sent', ['receipt' => $receipt], $id);
                        $this->addFlash('success', $verifyRequired?'Envio recebido. A consulta de confirmação será executada automaticamente.':$receipt);
                    } catch (\Throwable $e) {
                        if ($isSeniorOrder && $action==='send' && !$receivedResponse && $e instanceof \App\Service\OrderContractUnavailable) {
                            $this->db->transactional(function () use($c,$id,$e) {
                                $changed=$this->db->executeStatement("UPDATE kflow_document SET delivery_status='draft' WHERE id=? AND connection_id=? AND delivery_status='sending' AND kind='purchase-orders'",[$id,$c->getId()]);
                                if ($changed!==1) throw new \InvalidArgumentException('A situação mudou. Reabra a ordem.');
                                $this->audit($c,'document.contract.failed',['message'=>$e->getMessage()],$id);
                            });
                            $this->addFlash('danger',$e->getMessage());
                            return $this->redirectToRoute('kflow_document',['id'=>$id]);
                        }
                        if ($isSeniorOrder) {
                            // The SOAP write is never repeated, including after a transport timeout.
                            try {
                                $number=$orderFeed->reconcile($c,$doc['payload'],$doc['request_key']);
                                if ($number) {
                                    $this->confirmReadOrder($doc,$c,$number,'sending');
                                    return $this->redirectToRoute('kflow_document',['id'=>$id]);
                                }
                            } catch (\Throwable $readError) {
                                $this->logger->warning('OC pendente de consulta',['id'=>$id,'type'=>$readError::class]);
                            }
                        }
                        if($verifyRequired)$this->verification->acknowledged($id,$receivedResponse ? false : null,$erpDiagnostic?:null);
                        else $this->db->update('kflow_document',['delivery_status'=>'unconfirmed'],['id'=>$id]);
                        $this->audit($c, 'document.unconfirmed', ['message'=>$erpDiagnostic?:'Sem retorno conclusivo do ERP. A consulta será realizada antes de permitir nova tentativa.'], $id);
                        if($erpDiagnostic)$this->addFlash('danger','ERP: '.$erpDiagnostic);
                        $this->logger->warning('ERP document submission unconfirmed',['document'=>$id,'connection'=>$c->getId(),'exception_class'=>get_class($e),'response_received'=>$receivedResponse,'source'=>basename($e->getFile()),'line'=>$e->getLine()]);
                        $this->addFlash('warning', $verifyRequired?'Envio sem confirmação. A plataforma consultará o ERP; não haverá reenvio automático.':'Envio sem confirmação. Confira o ERP para evitar duplicidade.');
                    }
                } elseif ('verification-reference' === $action) {
                    if (!$this->access->isPlatformAdmin($user)) throw $this->createAccessDeniedException();
                    $this->verification->reference($id,$c,$user->getId(),trim((string)$request->request->get('erp_number')));
                    $this->addFlash('success','Referência registrada. O status só será confirmado após consultar o ERP.');
                } elseif ('advance' === $action) {
                    if (!$this->access->can($user, 'approval')) throw $this->createAccessDeniedException();
                    $note = trim((string) $request->request->get('note'));
                    if ('' === $note || mb_strlen($note) > 4000) throw new \InvalidArgumentException('Registre a conferência e a referência do documento no ERP.');
                    $stages = array_keys(PurchasingCatalog::STAGES);
                    $current = array_search($doc['stage'], $stages, true);
                    if (false === $current || !isset($stages[$current + 1])) throw new \InvalidArgumentException('Fluxo já concluído.');
                    if (in_array($doc['stage'], ['compliance', 'final-result'], true)) {
                        $lastActor = $this->db->fetchOne("SELECT actor_id FROM kflow_process_audit WHERE document_id = ? AND action = 'workflow.advance' ORDER BY id DESC LIMIT 1", [$id]);
                        if ((int) $lastActor === $user->getId()) throw new \InvalidArgumentException('A dupla verificação deve ser feita por outra pessoa.');
                    }
                    $this->db->transactional(function () use ($doc, $stages, $current, $note, $c, $id): void {
                        if (1 !== $this->db->executeStatement('UPDATE kflow_document SET stage = ? WHERE id = ? AND stage = ?', [$stages[$current + 1], $id, $doc['stage']])) throw new \InvalidArgumentException('Outra pessoa atualizou o fluxo. Recarregue a página.');
                        $this->audit($c, 'workflow.advance', ['from' => $doc['stage'], 'to' => $stages[$current + 1], 'reference' => $note], $id);
                    });
                    $this->addFlash('success', 'Conferência registrada no fluxo local.');
                }
            } catch (\InvalidArgumentException $e) { $this->addFlash('warning', $e->getMessage()); }
            catch (\Throwable $e) { $this->addFlash('warning', 'Não foi possível concluir a operação. Recarregue o documento para conferir seu estado antes de tentar novamente.'); }
            return $this->redirectToRoute('kflow_document', ['id' => $id]);
        }
        $preferred=array_values(array_filter($bindings,fn($b)=>($b['config']['method']??'')===$c->getConnectionMethod()));
        $preferredId=count($preferred)===1?$preferred[0]['id']:(count($bindings)===1?$bindings[0]['id']:0);
        $audit = $this->db->fetchAllAssociative('SELECT a.*, u.username FROM kflow_process_audit a LEFT JOIN app_user u ON u.id = a.actor_id WHERE document_id = ? ORDER BY a.id DESC LIMIT 100', [$id]);
        $requesterProfile=(!empty($doc['payload']['_platform_only']) || !empty($doc['payload']['cost_center'])) ? ['cost_center'=>$doc['payload']['cost_center']] : $this->requesterProfiles->preview($c,(string)($doc['payload']['erp_requester_code']??''));
        foreach ($audit as &$event) $event['details'] = json_decode($event['details'], true);
        $waiting=[];
        if ($portalRequired && !$portalReview['approved'] && !$portalReview['rejected'] && !$portalReview['invalid']) {
            $eligible=$this->rules->people($c,$doc['kind'])['eligible'];
            $ids=$portalReview['plan']['current']??array_keys($eligible);
            foreach ($this->em->getRepository(User::class)->findBy(['id'=>$ids]) as $approver) {
                if (isset($eligible[$approver->getId()]) && ($portalReview['plan'] || PortalApproval::canApprove($approver,(int)$doc['actor_id']))) {
                    $waiting[]=$approver->getFullName() ?: $approver->getUserIdentifier();
                }
            }
        }
        $editableVerification=$this->db->fetchAssociative('SELECT * FROM kflow_document_verification WHERE document_id=?',[$id]);
        return $this->render('kflow/purchasing/document.html.twig', ['preferredId'=>$preferredId,'unitConnection'=>$c,'waiting'=>$waiting,'portalRequired'=>$portalRequired, 'portalReview'=>$portalReview, 'canApprovePortal'=>PortalApproval::assigned($user,(int)$doc['actor_id'],$portalReview), 'canEdit'=>in_array($doc['kind'],['requests','requisitions'],true) && ((int)$doc['actor_id']===$user->getId()||$this->access->isPlatformAdmin($user)) && \App\Service\DocumentEditPolicy::allowed($doc['delivery_status'],$editableVerification?:null), 'doc' => $doc, 'requesterProfile'=>$requesterProfile, 'fields' => $documentFields, 'bindings' => $bindings, 'stages' => PurchasingCatalog::STAGES, 'audit' => $audit, 'registration' => $registration, 'registrationStages' => \App\Service\RegistrationFlow::STAGES, 'readyForErp' => $readyForErp, 'requiresReview' => $requiresReview, 'registrationReady' => $registrationReady, 'verification'=>$doc['delivery_status']!=='draft' && (in_array($doc['kind'],['requests','requisitions'],true) || $this->db->fetchOne('SELECT 1 FROM kflow_document_verification WHERE document_id=?',[$id])) ? $this->verification->status($id) : null, 'connectionMethod' => $c->getConnectionMethod() ?? 'database']);
    }

    #[Route('/document/{id}/verify', name: 'kflow_document_verify', requirements: ['id'=>'\d+'], methods: ['POST'])]
    public function verify(int $id, Request $request): Response
    {
        $c=$this->connection('');
        $doc=$this->db->fetchAssociative('SELECT kind,delivery_status,actor_id FROM kflow_document WHERE id=? AND connection_id=?',[$id,$c->getId()]);
        if(!$doc)throw $this->createNotFoundException();
        if(!$this->movementHistory->canRead($this->getUser(),(int)$c->getId(),(int)$doc['actor_id']) && !$this->access->can($this->getUser(),'approval'))throw $this->createNotFoundException();
        if(!$this->access->can($this->getUser(),$this->documentMenu($doc['kind'])))throw $this->createAccessDeniedException();
        $this->token($request,'document-verify-'.$id);
        if($doc['delivery_status']==='draft')return $this->json(['error'=>'O documento ainda não foi enviado.'],409);
        $request->getSession()->save();
        return $this->json($this->verification->check($id,$this->getUser()->getId(),$request->request->getBoolean('manual')));
    }
}

<?php

namespace App\Controller;

use App\Entity\{ErpConnection, User};
use App\Service\{KFlowAccess, LookupCatalog, PurchasingCatalog, DatabaseSchemaInspector, ProcessGateway};
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response, JsonResponse};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class LookupController extends AbstractController
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly KFlowAccess $access, private readonly LookupCatalog $lookups, private readonly DatabaseSchemaInspector $schema, private readonly LoggerInterface $logger) {}
    private function connection(string $permission): ErpConnection
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$this->access->can($user, $permission)) throw $this->createAccessDeniedException();
        $c = $this->em->getRepository(ErpConnection::class)->findOneBy(['company' => $this->access->activeCompany($user), 'erpName' => $this->access->activeErp($user), 'isActive' => true]);
        if (!$c) throw $this->createNotFoundException('Selecione um ERP ativo.');
        return $c;
    }

    #[Route('/kflow/lookups/{form}/{field}', name: 'kflow_lookup', requirements: ['form' => 'requests|requisitions|purchase-orders|product-needs', 'field' => '[a-z_]+'], methods: ['GET'])]
    public function search(string $form, string $field, Request $request, \App\Service\CatalogTotals $totals, \App\Service\PurchaseOrderFeed $feed): JsonResponse
    {
        $c = $this->connection(match ($form) {'product-needs'=>'product_needs','requests'=>'solicitation','purchase-orders'=>'orders',default=>'requisition'});
        if (!isset(\App\Service\IntegrationFields::forConnection($c, $form, PurchasingCatalog::fields($form))[$field]) && !in_array($field, LookupCatalog::FIELDS, true)) throw $this->createNotFoundException();
        try {
            $term = mb_substr(trim((string) $request->query->get('q')), 0, 120);
            if ($form==='purchase-orders' && $field==='supplier_code' && $request->query->getBoolean('suggest')) {
                $request->getSession()->save();
                if($term==='')return $this->json(['items'=>[]]);
                return $this->json($feed->suggest($c,$term,max(1,$request->query->getInt('page')),null));
            }
            $source = $this->lookups->source($c, $form, $field);
            if(($source['adapter']??'')==='senior_service_directory')$source['_term']=$term;
            // Do not keep the session locked while waiting for the ERP. New searches can supersede this one.
            $request->getSession()->save();
            if ($field==='product' && $term!=='' && $request->query->getBoolean('catalog') && $c->getErpName()==='Senior' && $source['method']==='webservice') {
                try { return $this->json($feed->suggest($c,$term,max(1,$request->query->getInt('page')),$source)); }
                catch (\Throwable $e) { $this->logger->info('Pesquisa pelo catálogo vinculado', ['connection'=>$c->getId(),'reason'=>$e::class]); }
            }
            if ($request->query->getBoolean('total') && in_array($field,['product','service'],true) && $source['method']!=='database') return $this->json($totals->refresh($c,$source));
            $result = $this->lookups->search($c, $form, $field, $term, max(1, $request->query->getInt('page', 1)));
            // The item editor consumes catalogue rows, not header lookup tokens. Warming
            // thousands of rows must not evict the user's selected account/user tokens.
            if ($request->query->getBoolean('catalog') && in_array($field,['product','service'],true)) return $this->json($result);
            $choices = array_filter($request->getSession()->get('kflow_lookup_choices', []), static fn ($item) => $item['expires'] > time());
            foreach ($result['items'] as &$item) {
                $item['token'] = bin2hex(random_bytes(24));
                $choices[$item['token']] = ['connection' => $c->getId(), 'form' => $form, 'field' => $field, 'value' => $item['value'], 'label' => $item['label'], 'company' => $item['company'], 'source' => hash('sha256', json_encode($source)), 'expires' => time() + 3600];
            }
            $request->getSession()->set('kflow_lookup_choices', array_slice($choices, -3000, null, true));
            return $this->json($result);
        } catch (\InvalidArgumentException $e) { return $this->json(['items' => [], 'more' => false, 'error' => $e->getMessage()], 422); }
        catch (\Throwable $e) {
            $reference = bin2hex(random_bytes(6));
            // Keep credentials, SOAP bodies and customer records out of support logs.
            $this->logger->warning('ERP catalogue consultation failed', ['reference' => $reference, 'connection' => $c->getId(), 'form' => $form, 'field' => $field, 'page' => $request->query->getInt('page', 1), 'count' => $request->query->getBoolean('total'), 'error_type' => $e::class, 'fault_code' => $e instanceof \SoapFault ? $e->faultcode : null]);
            return $this->json(['items' => [], 'more' => false, 'reference' => $reference, 'error' => 'O ERP não concluiu esta consulta. Os produtos já carregados foram preservados. Tente novamente.'], 502);
        }
    }

    #[Route('/kflow/lookup-settings/{form}', name: 'kflow_lookup_settings', requirements: ['form' => 'requests|requisitions|purchase-orders|products|services'], methods: ['GET', 'POST'])]
    public function configure(string $form, Request $request): Response
    {
        $c = $this->connection('connections');
        $fields = 'products' === $form ? ['product' => ['label' => 'Produto']] : ('services' === $form ? ['service' => ['label' => 'Serviço']] : array_filter(\App\Service\IntegrationFields::forConnection($c, $form, PurchasingCatalog::fields($form)), static fn ($f, $key) => 'product' !== $key && in_array($f['type'], ['text', 'textarea'], true), ARRAY_FILTER_USE_BOTH));
        $field = (string) $request->query->get('field', array_key_first($fields));
        if (!isset($fields[$field])) throw $this->createNotFoundException();
        $defaultMethod = $c->getConnectionMethod() ?: 'database';
        foreach (['database', 'api', 'webservice'] as $candidate) if (!empty($c->getSettingsForMethod($candidate)['lookup_sources'][$form][$field]['enabled'])) $defaultMethod = $candidate;
        $method = (string) $request->query->get('method', $defaultMethod);
        if (!in_array($method, ['database', 'api', 'webservice'], true)) throw $this->createNotFoundException();
        $settings = $c->getSettingsForMethod($method);
        $source = $settings['lookup_sources'][$form][$field] ?? [];
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('lookup-'.$form.'-'.$field.'-'.$method, (string) $request->request->get('_token'))) throw $this->createAccessDeniedException();
            $source = $request->request->all('source');
            try {
                $enabled = $request->request->getBoolean('enabled');
                if ($enabled) {
                    if (in_array($form, ['products', 'services'], true) && !empty($source['mapping_form'])) {
                        $isService = 'services' === $form;
                        $mapping = LookupCatalog::catalogMapping($settings, $method, $source['mapping_form'], $form);
                        $codeKey = $isService ? 'service_code' : 'product_code'; $nameKey = $isService ? 'service_name' : 'product_name';
                        if (empty($mapping[$codeKey]) || empty($mapping[$nameKey])) throw new \InvalidArgumentException('Vincule código e nome no formulário de '.($isService ? 'Serviços' : 'Produtos').' antes de relacioná-lo à lista.');
                        $source = array_replace($source, ['value' => $mapping[$codeKey], 'label' => $mapping[$nameKey], 'barcode' => $mapping['barcode'] ?? '', 'company_column' => $mapping['company'] ?? '']);
                        if ('database' === $method) $source['table'] = $settings['bindings'][$source['mapping_form']]['table'] ?? '';
                    }
                    if ('database' === $method) {
                        ProcessGateway::identifier($source['table'] ?? '');
                        $columns = $this->schema->columns($settings, $source['table'])['columns'];
                        foreach (['value', 'label'] as $key) if (empty($source[$key]) || !in_array($source[$key], $columns, true)) throw new \InvalidArgumentException('Selecione as colunas de código e nome.');
                        foreach (['barcode', 'company_column'] as $key) if (!empty($source[$key]) && !in_array($source[$key], $columns, true)) throw new \InvalidArgumentException('Coluna adicional inválida.');
                    } else {
                        foreach (['operation', 'items_path', 'value', 'label'] as $key) if (empty($source[$key])) throw new \InvalidArgumentException('Preencha operação, coleção, código e nome.');
                        foreach (['items_path', 'value', 'label'] as $key) ProcessGateway::readPath([], $source[$key]);
                        if ('api' === $method && (!str_starts_with($source['operation'], '/') || str_starts_with($source['operation'], '//'))) throw new \InvalidArgumentException('Informe uma rota relativa iniciada por /.');
                    }
                }
                // A field has one active list across profiles; saving explicitly switches its source.
                foreach (['database', 'api', 'webservice'] as $other) {
                    $profile = $c->getSettingsForMethod($other);
                    if (isset($profile['lookup_sources'][$form][$field])) { $profile['lookup_sources'][$form][$field]['enabled'] = false; $c->setSettingsForMethod($other, $profile); }
                }
                $settings = $c->getSettingsForMethod($method);
                $settings['lookup_sources'][$form][$field] = $source + ['enabled' => $enabled];
                $settings['lookup_sources'][$form][$field]['enabled'] = $enabled;
                $c->setSettingsForMethod($method, $settings); $this->em->flush();
                $this->addFlash('success', 'Origem da lista salva. A consulta usará este vínculo.');
                return $this->redirectToRoute('kflow_lookup_settings', ['form' => $form, 'field' => $field, 'method' => $method]);
            } catch (\InvalidArgumentException $e) { $error = $e->getMessage(); }
        } elseif ($request->query->has('table')) $source['table'] = (string) $request->query->get('table');
        $tables = 'database' === $method ? $this->schema->tables($settings) : ['tables' => [], 'error' => null];
        $columns = 'database' === $method && !empty($source['table']) ? $this->schema->columns($settings, $source['table']) : ['columns' => [], 'error' => null];
        $catalogTemplate = 'services' === $form ? 'services' : 'products';
        $productForms = [$catalogTemplate => $catalogTemplate === 'services' ? 'Serviços' : 'Produtos'];
        foreach ($settings['form_catalog'] ?? [] as $entry) if (($entry['template'] ?? '') === $catalogTemplate) $productForms[$entry['id']] = $entry['label'];
        foreach ($settings['deleted_forms'] ?? [] as $deleted) unset($productForms[$deleted]);
        $relationships = [];
        $displayFields = in_array($form, ['products', 'services'], true) ? $fields : ['product' => ['label' => 'Produto'], 'service' => ['label' => 'Serviço']] + $fields;
        foreach ($displayFields as $key => $definition) {
            try { $related = $this->lookups->source($c, $form, $key); $relationships[] = ['key' => $key, 'label' => $definition['label'], 'method' => $related['method'], 'origin' => $related['table'] ?? $related['operation'] ?? '', 'code' => $related['value'] ?? '', 'name' => $related['label'] ?? '']; }
            catch (\InvalidArgumentException $e) { $relationships[] = ['key' => $key, 'label' => $definition['label'], 'method' => '', 'origin' => $e->getMessage(), 'code' => '', 'name' => '']; }
        }
        return $this->render('kflow/purchasing/lookups.html.twig', ['productForms' => $productForms, 'relationships' => $relationships,'form' => $form, 'field' => $field, 'fields' => $fields, 'method' => $method, 'source' => $source, 'tables' => $tables['tables'], 'columns' => $columns['columns'], 'error' => $error ?? $tables['error'] ?? $columns['error'], 'erp' => $c->getErpName()]);
    }
}

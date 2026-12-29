<?php

namespace App\Controller;

use App\Entity\{ErpConnection, User};
use App\Service\{KFlowAccess, ErpConnectionProfile, IntegrationFields, DatabaseSchemaInspector, ProcessGateway};
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class IntegrationFormController extends AbstractController
{
    #[Route('/kflow/forms/{form}', name: 'kflow_integration_form', requirements: ['form' => 'form-[a-f0-9]+'], methods: ['GET'])]
    public function view(string $form, Request $request, KFlowAccess $access, EntityManagerInterface $em, ErpConnectionProfile $profile, DatabaseSchemaInspector $schema, ProcessGateway $gateway): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) throw $this->createAccessDeniedException();
        $c = $em->getRepository(ErpConnection::class)->findOneBy(['company' => $access->activeCompany($user), 'erpName' => $access->activeErp($user), 'isActive' => true]);
        if (!$c instanceof ErpConnection) throw $this->createNotFoundException('Selecione o ERP ativo.');
        $method = $c->getConnectionMethod() ?? 'database';
        $settings = $c->getSettingsForMethod($method);
        $definition = null;
        foreach ($settings['form_catalog'] ?? [] as $item) if (($item['id'] ?? '') === $form) $definition = $item;
        if (!$definition) throw $this->createNotFoundException();
        $menu = match ($definition['template']) { 'customers' => 'clients', 'requests' => 'solicitation', 'requisitions' => 'requisition', default => $definition['template'] };
        if (!$access->can($user, $menu)) throw $this->createAccessDeniedException();
        $fields = IntegrationFields::forForm($settings, $form, $profile->databaseForms()[$definition['template']]['fields']);
        $binding = 'database' === $method ? ($settings['bindings'][$form] ?? []) : ['mapping' => $settings['form_mappings'][$form] ?? [], 'table' => 'api' === $method ? 'API' : 'WebService'];
        $rows = []; $total = 0; $error = null; $page = max(1, $request->query->getInt('page', 1)); $perPage = 'database' === $method ? 15 : 10;
        try {
            if ('database' === $method) {
                $driver = strtolower($settings['driver'] ?? 'sqlserver');
                $quote = static function (string $name) use ($driver): string {
                    ProcessGateway::identifier($name);
                    return implode('.', array_map(static fn ($p) => match ($driver) { 'sqlserver', 'sql server' => '['.$p.']', 'mysql', 'mariadb' => '`'.$p.'`', default => '"'.$p.'"' }, explode('.', $name)));
                };
                $table = $quote($binding['table'] ?? '');
                $available = $schema->columns($settings, $binding['table'])['columns'];
                $selects = []; $order = [];
                foreach ($fields as $key => $field) {
                    $column = $binding['mapping'][$key] ?? '';
                    if ($column && in_array($column, $available, true)) { $selects[] = $quote($column).' AS '.$quote($key); $order[] = $quote($column); }
                }
                if (!$selects) throw new \InvalidArgumentException('Vincule os campos deste formulário para consultar seus registros.');
                $pdo = $schema->open($settings);
                $total = (int) $pdo->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();
                $offset = ($page - 1) * $perPage;
                $sql = 'SELECT '.implode(', ', $selects).' FROM '.$table.' ORDER BY '.$order[0];
                $sql .= in_array($driver, ['postgresql', 'mysql', 'mariadb'], true) ? ' LIMIT '.$perPage.' OFFSET '.$offset : ' OFFSET '.$offset.' ROWS FETCH NEXT '.$perPage.' ROWS ONLY';
                $rows = $pdo->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
            } else {
                $query = $settings['form_queries'][$form] ?? [];
                if (empty(array_filter($binding['mapping'] ?? [])) || empty($query['operation']) || empty($query['items_path']) || empty($query['total_path'])) throw new \InvalidArgumentException('Configure a consulta e o De/Para deste formulário.');
                $query['method'] = $method;
                if ('webservice' === $method) $query['service_id'] = $settings['form_services'][$form] ?? '';
                $response = $gateway->readForm($c, $query, $page);
                $sourceRows = ProcessGateway::readPath($response, $query['items_path']);
                $sourceTotal = ProcessGateway::readPath($response, $query['total_path']);
                if (!is_array($sourceRows) || !array_is_list($sourceRows) || !is_numeric($sourceTotal)) throw new \InvalidArgumentException('A origem retornou uma estrutura diferente da vinculada.');
                foreach ($sourceRows as $sourceRow) {
                    if (!is_array($sourceRow)) continue;
                    $row=[];foreach($binding['mapping'] as $key=>$path) if($path) {$value=ProcessGateway::readPath($sourceRow,$path);$row[$key]=is_scalar($value)||null===$value?$value:'';}
                    $rows[]=$row;
                }
                $total=(int)$sourceTotal;
            }
        } catch (\InvalidArgumentException $e) { $error = $e->getMessage(); }
        catch (\Throwable $e) { $error = 'Não foi possível consultar a origem deste formulário. Confira a conexão e os campos vinculados.'; }
        return $this->render('kflow/integration_form.html.twig', ['definition' => $definition, 'fields' => $fields, 'binding' => $binding, 'rows' => $rows, 'page' => $page, 'perPage'=>$perPage, 'total' => $total, 'error' => $error, 'erp' => $c->getErpName(), 'method'=>$method]);
    }
}

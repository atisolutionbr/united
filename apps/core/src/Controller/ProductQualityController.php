<?php

namespace App\Controller;

use App\Entity\{ErpConnection, User};
use App\Service\{KFlowAccess, ProductQualityReview, ErpConnectionProfile, IntegrationFields, ProductNamePolicy};
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class ProductQualityController extends AbstractController
{
    #[Route('/kflow/products/quality', name: 'kflow_product_quality', methods: ['GET', 'POST'])]
    public function review(Request $request, KFlowAccess $access, EntityManagerInterface $em, \App\Service\RemoteFormCatalog $remote, ProductQualityReview $review, ErpConnectionProfile $profile, \Psr\Cache\CacheItemPoolInterface $cache): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$access->can($user, 'products')) throw $this->createAccessDeniedException();
        $c = $em->getRepository(ErpConnection::class)->findOneBy(['company' => $access->activeCompany($user), 'erpName' => $access->activeErp($user), 'isActive' => true]);
        $method = $c?->getConnectionMethod() ?? 'database';
        $settings = $c?->getSettingsForMethod($method) ?? [];
        $binding = $method === 'database' ? \App\Service\FormBindingRegistry::resolve($settings, 'products', $c?->getProductMapping() ?? []) : ($c ? \App\Service\RemoteFormCatalog::binding($c, 'products') : []);
        $case = (string) $request->query->get('case', 'upper');
        if (!in_array($case, ['upper', 'lower', 'sentence'], true)) $case = 'upper';
        $symbols = mb_substr((string) $request->query->get('symbols', '-/.,()%+'), 0, 50);
        $checks = array_values(array_intersect(array_keys(ProductQualityReview::CHECKS), $request->query->all('checks')));
        if (!$request->query->has('analyze')) $checks = array_keys(ProductQualityReview::CHECKS);
        $fields = $c ? IntegrationFields::forConnection($c, 'products', $profile->databaseForms()['products']['fields']) : $profile->databaseForms()['products']['fields'];
        $requiredFields = array_values(array_intersect(array_keys($fields), $request->query->all('required_fields')));
        $error = null; $result = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('product-quality', (string) $request->request->get('_token'))) throw $this->createAccessDeniedException();
            $key = (string) $request->request->get('record');
            $records = $request->getSession()->get('kflow_quality_records', []);
            $record = $records[$key] ?? null;
            unset($records[$key]);
            $request->getSession()->set('kflow_quality_records', $records);
            if (!$record || $record['connection'] !== $c?->getId() || $record['expires'] < time() || $record['binding'] !== hash('sha256', json_encode($binding))) throw $this->createAccessDeniedException('Atualize a análise antes de aplicar.');
            try {
                $write = $settings['write_bindings']['products']['update'] ?? [];
                $keys = [];
                if (!empty($write['key_columns'])) foreach (\App\Service\ProcessGateway::keys($write) as $destination) {
                    $sourceKey = array_search($destination, $binding['mapping'] ?? [], true);
                    if ($sourceKey !== false && isset($record['row'][$sourceKey])) $keys[$destination] = $record['row'][$sourceKey];
                }
                return $this->redirectToRoute('kflow_write', ['form'=>'products','method'=>$method,'action'=>'update','selected'=>['product_name'],'keys'=>$keys,'data'=>['product_name'=>ProductQualityReview::normalizeDescription($record['row']['product_name'],$record['case'])]]);
            } catch (\Throwable $e) { $this->addFlash('warning', 'Não foi possível confirmar a padronização. Atualize a análise e confira o ERP.'); }
            return $this->redirectToRoute('kflow_product_quality', ['case' => $case, 'symbols' => $symbols, 'checks' => $checks, 'required_fields' => $requiredFields, 'analyze' => 1]);
        }
        if ($request->query->getBoolean('analyze')) {
            $cached = $cache->getItem('KFlow360.quality.'.hash('sha256', json_encode([$c?->getId(), $settings, $binding, $case, $symbols, $checks, $requiredFields, $request->query->getInt('page', 1)])));
            try {
                if (!$checks) throw new \InvalidArgumentException('Selecione pelo menos uma verificação para iniciar o saneamento.');
                if ($cached->isHit() && !$request->query->getBoolean('refresh')) $result = $cached->get();
                elseif ($method === 'database') $result = $review->analyze($settings, $binding, $case, $symbols, $checks, $requiredFields, $fields);
                elseif ($c) {
                    $page = $remote->list($c, 'products', max(1,$request->query->getInt('page',1)));
                    if ($page['error']) throw new \InvalidArgumentException($page['error']);
                    $result=['count'=>count($page['products']),'duplicates'=>0,'caseCount'=>0,'fiscalCount'=>0,'requiredCount'=>0,'issues'=>[],'truncated'=>true,'mapping'=>$binding['mapping']??[],'table'=>$page['sourceTable'],'checks'=>$checks,'requiredFields'=>$requiredFields];
                    $seen=[];$names=[];
                    foreach ($page['products'] as $product) {
                        $row=['company'=>$product['CodEmp'],'product_code'=>$product['CodPro'],'product_name'=>$product['DesPro'],'ncm'=>$product['Ncm'],'unit'=>$product['UniMed'],'origin_code'=>$product['CodOri']??'','family'=>$product['CodFam']??'','cst_pis'=>$product['CstPis']??'','cst_cofins'=>$product['CstCofins']??'','cst_icms'=>$product['CstIcms']??''];
                        foreach (['ibs_rate','cbs_rate','cst_ibs_cbs','cclass_trib','tax_selective'] as $key) $row[$key]=$product['X_'.$key]??'';
                        foreach ($fields as $key=>$field) if(str_starts_with($key,'extra_'))$row[$key]=$product['X_'.$key]??'';
                        $messages=ProductQualityReview::fiscalIssues($row,$binding['mapping']??[],$checks);if($messages&&(in_array('ncm',$checks,true)||in_array('reform',$checks,true)))++$result['fiscalCount'];
                        $requiredIssues=in_array('required',$checks,true)?ProductQualityReview::requiredIssues($row,$binding['mapping']??[],$requiredFields,$fields):[];if($requiredIssues){++$result['requiredCount'];$messages=[...$messages,...$requiredIssues];}
                        if(in_array('characters',$checks,true)){$forbidden=ProductNamePolicy::forbidden($row['product_name'],$symbols);if($forbidden!=='')$messages[]='Caracteres fora do padrão permitido: '.$forbidden;}
                        $suggestion=ProductQualityReview::normalizeDescription($row['product_name'],$case);$changed=$suggestion!==$row['product_name'];
                        if(in_array('casing',$checks,true)&&$changed){++$result['caseCount'];$messages[]='Padronizar descrição';}
                        if(in_array('duplicates',$checks,true)){$fingerprint=ProductNamePolicy::fingerprint($row['product_name']).'|'.ProductNamePolicy::fingerprint($row['unit']);if(isset($seen[$fingerprint])){++$result['duplicates'];$messages[]='Possível duplicidade de descrição/unidade com '.$seen[$fingerprint];}else{foreach($names as $candidateCode=>$candidateName){$score=ProductNamePolicy::similarity($row['product_name'],$candidateName);if($score>=88){++$result['duplicates'];$messages[]='Nome semelhante a '.$candidateCode.' ('.$score.'%). Conferir especificações antes de unificar.';break;}}$code=($row['company']?:'?').'/'.$row['product_code'];$seen[$fingerprint]=$code;$names[$code]=$row['product_name'];}}
                        if($messages)$result['issues'][]=['row'=>$row,'suggestion'=>$suggestion,'messages'=>array_values(array_unique($messages)),'canNormalize'=>in_array('casing',$checks,true)&&$changed];
                    }
                }
                if ($result) $cache->save($cached->set($result)->expiresAfter(300));
            }
            catch (\InvalidArgumentException $e) { $error = $e->getMessage(); }
            catch (\Throwable $e) { $error = 'Não foi possível analisar o cadastro. Confira a conexão e os campos vinculados.'; }
        }
        $pageNumber = max(1, $request->query->getInt('findings_page', 1));
        $pages = $result ? max(1, (int) ceil(count($result['issues']) / 15)) : 1;
        $pageNumber = min($pageNumber, $pages);
        if ($result) $result['issues'] = array_slice($result['issues'], ($pageNumber - 1) * 15, 15);
        $records = [];
        if ($result) foreach ($result['issues'] as &$issue) {
            $issue['token'] = bin2hex(random_bytes(24));
            $records[$issue['token']] = ['connection' => $c->getId(), 'row' => $issue['row'], 'case' => $case, 'binding' => hash('sha256', json_encode($binding)), 'expires' => time() + 900];
        }
        $request->getSession()->set('kflow_quality_records', $records);
        return $this->render('kflow/products_quality.html.twig', ['result' => $result, 'error' => $error, 'case' => $case, 'symbols' => $symbols, 'erp' => $c?->getErpName(), 'findingsPage' => $pageNumber, 'findingsPages' => $pages, 'checks' => $checks, 'checkOptions' => ProductQualityReview::CHECKS, 'requiredFields' => $requiredFields, 'fields' => $fields, 'mapping' => $binding['mapping'] ?? []]);
    }
}

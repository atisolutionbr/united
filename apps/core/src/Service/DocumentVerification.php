<?php
namespace App\Service;

use App\Entity\ErpConnection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

final class DocumentVerification
{
    public function __construct(private readonly Connection $db, private readonly EntityManagerInterface $em, private readonly ProcessGateway $gateway, private readonly LoggerInterface $logger) {}

    public function begin(int $documentId, array $binding): void
    {
        $this->db->insert('kflow_document_verification', ['document_id'=>$documentId,'binding_id'=>$binding['id'],'config'=>json_encode($binding['config'], JSON_THROW_ON_ERROR)]);
    }

    public function capture(int $id, array $response, array $binding): void
    {
        $config = DocumentVerificationContract::normalize($binding['verification'] ?? [], $binding['method']);
        $refs = DocumentVerificationContract::references($response, $config);
        if(!$refs)$refs=json_decode($this->db->fetchOne('SELECT response_refs FROM kflow_document_verification WHERE document_id=?',[$id])?:'[]',true);
        $this->db->update('kflow_document_verification', ['response_refs'=>json_encode($refs, JSON_THROW_ON_ERROR)], ['document_id'=>$id]);
    }

    public function acknowledged(int $id, ?bool $accepted, ?string $receipt): void
    {
        $this->db->transactional(function () use ($id,$accepted,$receipt): void {
            $this->db->executeStatement('UPDATE kflow_document_verification SET acknowledged=?, next_check_at=CURRENT_TIMESTAMP WHERE document_id=?', [$accepted === null ? null : ($accepted ? 1 : 0),$id]);
            $this->db->update('kflow_document', ['delivery_status'=>$accepted ? 'submitted' : 'unconfirmed','receipt'=>$receipt], ['id'=>$id]);
        });
        if($accepted===false)$this->discardRejectedReference($id);
    }

    /** A number returned by a rejected Senior inclusion is not a reservation. */
    private function discardRejectedReference(int $id): void
    {
        $this->db->transactional(function()use($id):void{
            $row=$this->db->fetchAssociative('SELECT v.*,d.connection_id,d.actor_id,d.payload FROM kflow_document_verification v JOIN kflow_document d ON d.id=v.document_id WHERE v.document_id=? FOR UPDATE OF v,d',[$id]);
            if(!$row||!in_array($row['acknowledged'],[false,0,'0','f'],true)||$row['verified_at']!==null)return;
            $binding=json_decode($row['config'],true);$refs=json_decode($row['response_refs'],true);
            if(!$refs||!in_array($binding['preset']??'',['senior-gerar-solicitacao','senior-requisicao-agrupada'],true))return;
            $this->audit($row,'document.reference.rejected',['references'=>$refs,'reason'=>'Número retornado em inclusão rejeitada não representa reserva nem documento gravado. Preservado somente no histórico.'],null);
            $payload=json_decode($row['payload'],true);
            if(($binding['preset']??'')==='senior-gerar-solicitacao')$payload['request_number']='';
            $this->db->update('kflow_document',['payload'=>json_encode($payload,JSON_THROW_ON_ERROR)],['id'=>$id]);
            $this->db->executeStatement("UPDATE kflow_document_verification SET response_refs='[]',cursor='{}',evidence='[]',state='pending',next_check_at=CURRENT_TIMESTAMP WHERE document_id=?",[$id]);
        });
    }

    public function status(int $id): array
    {
        $row = $this->db->fetchAssociative("SELECT state,message,attempts,checked_at AT TIME ZONE current_setting('TimeZone') AS checked_at,verified_at AT TIME ZONE current_setting('TimeZone') AS verified_at,next_check_at AT TIME ZONE current_setting('TimeZone') AS next_check_at,response_refs FROM kflow_document_verification WHERE document_id=?",[$id]);
        if (!$row) return ['state'=>'configuration_required','label'=>'Conferência não configurada','message'=>'Configure a consulta de confirmação no vínculo do processo.','references'=>[]];
        $labels = ['pending'=>'Aguardando consulta ao ERP','confirmed'=>'No ERP','not_found'=>'Ainda não localizado no ERP','unavailable'=>'Consulta ao ERP indisponível','configuration_required'=>'Conferência não configurada','missing_reference'=>'Aguardando número do ERP','partial'=>'Retorno do envio exige conferência'];
        $labels['failed']='Falha no envio ao ERP';
        $labels['rejected']='Envio rejeitado pelo ERP';
        $row['label']=$labels[$row['state']]??'Aguardando conferência';
        $row['can_retry']=$row['state']==='failed';
        foreach(['checked_at','verified_at','next_check_at'] as $field)if($row[$field])$row[$field]=(new \DateTimeImmutable($row[$field]))->format(DATE_ATOM);
        $row['references']=json_decode($row['response_refs'],true);unset($row['response_refs']);
        return $row;
    }

    /** Reuse the portal document, preserving the previous attempt in the audit. */
    public function retry(int $id,ErpConnection $connection,array $binding,array $payload,int $actor,?string $approvalRevision=null):void
    {
        $this->check($id,$actor,true);
        $this->db->transactional(function()use($id,$connection,$binding,$payload,$actor,$approvalRevision):void{
            (new PortalApproval($this->db))->assertApproved($id,(int)$connection->getId(),$approvalRevision);
            $doc=$this->db->fetchAssociative('SELECT * FROM kflow_document WHERE id=? AND connection_id=? FOR UPDATE',[$id,$connection->getId()]);
            $previous=$this->db->fetchAssociative("SELECT *, (checked_at>CURRENT_TIMESTAMP-INTERVAL '30 seconds') AS fresh FROM kflow_document_verification WHERE document_id=? FOR UPDATE",[$id]);
            $refs=json_decode($previous['response_refs']??'[]',true);
            if(($binding['config']['preset']??'')==='senior-gerar-solicitacao'&&!empty($payload['request_number']))throw new \InvalidArgumentException('Nova inclusão não pode reutilizar número de uma tentativa rejeitada.');
            if(!$doc||!$previous||$doc['delivery_status']!=='failed'||$previous['state']!=='failed'||!filter_var($previous['fresh'],FILTER_VALIDATE_BOOL)||$previous['lease_token']!==null||filter_var($previous['acknowledged'],FILTER_VALIDATE_BOOL)||$refs)throw new \InvalidArgumentException('Confira novamente o ERP. Reenvio bloqueado enquanto houver confirmação, dúvida ou outra tentativa em andamento.');
            $this->audit($doc,'document.retry.started',['previous_verification'=>$previous,'binding'=>$binding['id']],$actor);
            $this->db->update('kflow_document',['delivery_status'=>'sending','payload'=>json_encode($payload,JSON_THROW_ON_ERROR),'receipt'=>null],['id'=>$id]);
            $this->db->executeStatement("UPDATE kflow_document_verification SET binding_id=?,config=?,response_refs=?,acknowledged=NULL,state='pending',message='',attempts=0,cursor='{}',evidence='[]',started_at=CURRENT_TIMESTAMP,checked_at=NULL,verified_at=NULL,next_check_at=CURRENT_TIMESTAMP,lease_token=NULL,lease_until=NULL WHERE document_id=?",[$binding['id'],json_encode($binding['config'],JSON_THROW_ON_ERROR),'[]',$id]);
        });
    }

    public function reference(int $id, ErpConnection $c, int $actor, string $number): void
    {
        if (!preg_match('/^[A-Za-z0-9_.\/-]{1,80}$/D',$number)) throw new \InvalidArgumentException('Informe o número do documento no ERP.');
        $this->db->transactional(function() use($id,$c,$actor,$number):void {
            $doc=$this->db->fetchAssociative('SELECT * FROM kflow_document WHERE id=? AND connection_id=? FOR UPDATE',[$id,$c->getId()]);
            if(!$doc || $doc['delivery_status']==='draft' || $doc['delivery_status']==='sent')throw new \InvalidArgumentException('Este documento não aguarda conferência.');
            $count=$this->db->executeStatement("UPDATE kflow_document_verification SET response_refs=?, cursor='{}', evidence='[]', state='pending', next_check_at=CURRENT_TIMESTAMP WHERE document_id=? AND (lease_until IS NULL OR lease_until<CURRENT_TIMESTAMP)",[json_encode([['number'=>$number]],JSON_THROW_ON_ERROR),$id]);
            if(!$count)throw new \InvalidArgumentException('A consulta está em andamento. Aguarde antes de informar uma referência.');
            $this->audit($doc,'document.verification.reference',['reference'=>$number,'initiator'=>'user'],$actor);
        });
    }

    /** One bounded read per attempt. Pagination progress survives navigation and restarts. */
    public function check(int $id, ?int $actor = null, bool $manual = false): array
    {
        $token=bin2hex(random_bytes(24));
        $due=$manual ? "(checked_at IS NULL OR checked_at<CURRENT_TIMESTAMP-INTERVAL '10 seconds')" : 'next_check_at<=CURRENT_TIMESTAMP';
        $claimed=$this->db->executeStatement("UPDATE kflow_document_verification SET lease_token=?,lease_until=CURRENT_TIMESTAMP+INTERVAL '120 seconds' WHERE document_id=? AND verified_at IS NULL AND ".$due." AND (lease_until IS NULL OR lease_until<CURRENT_TIMESTAMP)",[$token,$id]);
        if(!$claimed)return $this->status($id);
        $this->discardRejectedReference($id);
        $row=$this->db->fetchAssociative("SELECT v.*,d.connection_id,d.actor_id,d.payload,d.request_key,d.delivery_status,(CURRENT_TIMESTAMP>v.started_at+INTERVAL '180 seconds') AS stale_send FROM kflow_document_verification v JOIN kflow_document d ON d.id=v.document_id WHERE v.document_id=?",[$id]);
        $cursor=json_decode($row['cursor'],true);$evidence=json_decode($row['evidence'],true);
        try {
            if($row['delivery_status']==='sending') {
                if(!filter_var($row['stale_send'],FILTER_VALIDATE_BOOL))return $this->finish($row,$token,'pending','Envio em andamento. A consulta não repete o envio.',$cursor,$evidence,30,$actor);
                $this->db->update('kflow_document',['delivery_status'=>'unconfirmed'],['id'=>$id,'delivery_status'=>'sending']);
            }
            $c=$this->em->find(ErpConnection::class,(int)$row['connection_id']);
            if(!$c || !$c->isActive())throw new \InvalidArgumentException('A conexão do documento está inativa.');
            $binding=json_decode($row['config'],true);
            $current=$this->db->fetchOne('SELECT config FROM kflow_process_binding WHERE id=? AND connection_id=?',[$row['binding_id'],$c->getId()]);
            if($current){$current=json_decode($current,true);if(($current['method']??'')===$binding['method'])$binding['verification']=$current['verification']??[];}
            $config=DocumentVerificationContract::normalize($binding['verification']??[],$binding['method']);
            if(empty($config['enabled']))throw new \InvalidArgumentException('Configure a consulta de confirmação no vínculo deste processo.');
            $hash=hash('sha256',json_encode($config,JSON_THROW_ON_ERROR));
            if(($cursor['config']??'')!==$hash){$cursor=['config'=>$hash];$evidence=[];}
            $data=json_decode($row['payload'],true);$refs=json_decode($row['response_refs'],true)?:[[]];$refIndex=(int)($cursor['reference']??0);$page=(int)($cursor['page']??1);
            if(empty($refs[0])&&($config['query_adapter']??'')==='senior_dbinfo'&&!empty($config['search_without_number']))return $this->searchWithoutNumber($row,$token,$c,$binding,$config,$data,$hash,$actor);
            $expected=DocumentVerificationContract::expected($config,$data,$refs[$refIndex],$row['request_key']);
            $result=$this->gateway->verificationPage($c,$binding,$config,$expected,$page);
            $match=null;
            foreach($result['rows'] as $record)if(DocumentVerificationContract::matches($record,$expected)){$match=$record;break;}
            if($match!==null){
                $evidence[]=['method'=>$binding['method'],'reference'=>$refs[$refIndex],'keys'=>array_column($expected,'value','response'),'coverage'=>$config['coverage']??'configured','returned_fields'=>array_intersect_key($match,array_flip($config['select_columns']??[])),'config_hash'=>$hash,'checked_at'=>gmdate(DATE_ATOM)];
                if($refIndex+1>=count($refs)){
                    $accepted=$row['acknowledged'];$partial=in_array($accepted,[false,0,'0','f'],true);
                    return $this->finish($row,$token,$partial?'partial':'confirmed',$partial?'Documento localizado, mas o ERP recusou parte do envio. Confira os itens; nenhum reenvio foi realizado.':'Documento localizado na empresa e filial corretas do ERP.'.(($config['coverage']??'')==='all_statuses'?' Consulta em todos os status.':''),$cursor,$evidence,$partial?3600:0,$actor);
                }
                $cursor=['config'=>$hash,'reference'=>$refIndex+1,'page'=>1];
            }elseif($result['more']){
                $pageHash=hash('sha256',json_encode($result['rows'],JSON_THROW_ON_ERROR));
                if(($cursor['page_hash']??'')===$pageHash)throw new \InvalidArgumentException('A consulta repetiu a mesma página. Revise a paginação configurada.');
                $cursor=['config'=>$hash,'reference'=>$refIndex,'page'=>$page+1,'page_hash'=>$pageHash];
            }else{
                $cursor=['config'=>$hash];$evidence=[];
                if(($config['coverage']??'')==='all_statuses'&&count($refs)===1&&in_array($row['acknowledged'],[false,0,'0','f'],true)&&($binding['preset']??'')==='senior-gerar-solicitacao'){
                    $evidence=[['method'=>$binding['method'],'reference'=>$refs[0],'keys'=>array_column($expected,'value','response'),'coverage'=>'all_statuses','count'=>0,'checked_at'=>gmdate(DATE_ATOM)]];
                    $failed=filter_var($row['stale_send'],FILTER_VALIDATE_BOOL);
                    return $this->finish($row,$token,$failed?'failed':'rejected','O ERP rejeitou a gravação. O número retornado não foi encontrado na consulta. Corrija o motivo informado e tente novamente após a conferência.',$cursor,$evidence,30,$actor);
                }
                return $this->finish($row,$token,'not_found','A consulta ainda não localizou a chave exata. O documento não será reenviado automaticamente.',$cursor,$evidence,min(3600,30*(2**min(7,(int)$row['attempts']))),$actor);
            }
            return $this->finish($row,$token,'pending','Conferência em andamento. A tela continua disponível.',$cursor,$evidence,2,$actor);
        }catch(\UnexpectedValueException $e){return $this->finish($row,$token,'missing_reference','O envio não retornou uma referência completa do documento. O suporte pode informar o número do ERP para conferir, sem repetir a inclusão.',$cursor,$evidence,3600,$actor);}
        catch(\InvalidArgumentException $e){return $this->finish($row,$token,'configuration_required',$e->getMessage(),$cursor,$evidence,600,$actor);}
        catch(\Throwable $e){
            $this->logger->warning('ERP document verification unavailable',['document'=>$id,'connection'=>$row['connection_id'],'exception_class'=>get_class($e)]);
            return $this->finish($row,$token,'unavailable','Não foi possível consultar o ERP agora. A conferência será repetida; nenhum documento será reenviado.',$cursor,$evidence,60,$actor);
        }
    }

    /** Missing receipt: an exact scoped count can prove no record was found, never prove identity. */
    private function searchWithoutNumber(array $row,string $token,ErpConnection $connection,array $binding,array $config,array $data,string $hash,?int $actor):array
    {
        $requesterColumn=$config['requester_column']??'';
        $mapped=array_merge($binding['mapping']??[],$binding['root_mapping']??[],$binding['item_mapping']??[],$binding['product_item_mapping']??[],$binding['service_item_mapping']??[]);
        if(strtolower($mapped['erp_requester_code']??'')!==strtolower($requesterColumn))throw new \UnexpectedValueException('O usuário solicitante não foi vinculado no envio original.');
        $keys=array_values(array_filter($config['keys'],fn($key)=>in_array($key['source'],['data.company_code','data.branch_code'],true)));
        $keys[]=['source'=>'data.erp_requester_code','response'=>$requesterColumn,'type'=>'number'];
        $expected=DocumentVerificationContract::expected(['keys'=>$keys],$data,[],$row['request_key']);
        $records=$this->gateway->seniorVerificationRead($connection,$binding,$config,$expected,true);
        $total=$records[0]['TOTAL']??null;
        if(count($records)!==1||!is_string($total)||!ctype_digit($total))throw new \RuntimeException('Contagem inválida na consulta Senior.');
        $evidence=[['method'=>'webservice','operation'=>'GetDBInfo','table'=>$config['table'],'coverage'=>'all_statuses','keys'=>array_column($expected,'value','response'),'count'=>(int)$total,'config_hash'=>$hash,'checked_at'=>gmdate(DATE_ATOM)]];
        // If the requester has other documents, check every original item before permitting a retry.
        if((int)$total>0&&!empty($data['items'])&&count($data['items'])<=20&&in_array($config['table'],['E405SOL','E207EME'],true)){
            $itemEvidence=[];$itemTotal=0;
            foreach($data['items'] as $item){
                $field=($item['type']??'product')==='service'?'service_code':'product_code';$column=$field==='service_code'?'CODSER':'CODPRO';
                if(strtoupper($mapped[$field]??'')!==$column||empty($item[$field]))throw new \UnexpectedValueException('Código do item original não vinculado.');
                $criteria=[...$expected,['response'=>$column,'value'=>(string)$item[$field]]];
                $found=$this->gateway->seniorVerificationRead($connection,$binding,$config,$criteria,true);$count=$found[0]['TOTAL']??null;
                if(count($found)!==1||!is_string($count)||!ctype_digit($count))throw new \RuntimeException('Contagem do item inválida.');
                $itemTotal+=(int)$count;$itemEvidence[]=array_replace($evidence[0],['keys'=>array_column($criteria,'value','response'),'count'=>(int)$count]);
            }
            $total=(string)$itemTotal;$evidence=$itemEvidence;
        }
        if((int)$total===0&&!filter_var($row['acknowledged'],FILTER_VALIDATE_BOOL)&&filter_var($row['stale_send'],FILTER_VALIDATE_BOOL)&&in_array($row['delivery_status'],['unconfirmed','failed'],true))return $this->finish($row,$token,'failed','O envio não foi confirmado e a consulta em todos os status não encontrou os registros enviados. Você pode tentar novamente; o ERP será conferido antes da nova tentativa.',['config'=>$hash],$evidence,300,$actor);
        $message=(int)$total===0?'Consulta em todos os status concluída: nenhum documento encontrado para o solicitante deste envio, na empresa e filial corretas. Nenhuma inclusão foi repetida.':'A consulta em todos os status encontrou documentos desse solicitante, mas o envio não retornou um número que permita identificar este documento com segurança. Nenhuma associação ou inclusão foi feita automaticamente.';
        return $this->finish($row,$token,(int)$total===0?'not_found':'missing_reference',$message,['config'=>$hash],$evidence,300,$actor);
    }

    private function finish(array $row,string $token,string $state,string $message,array $cursor,array $evidence,int $delay,?int $actor):array
    {
        $this->db->transactional(function()use($row,$token,$state,$message,$cursor,$evidence,$delay,$actor):void{
            $count=$this->db->executeStatement("UPDATE kflow_document_verification SET state=?,message=?,cursor=?,evidence=?,attempts=attempts+1,checked_at=CURRENT_TIMESTAMP,verified_at=CASE WHEN ?='confirmed' THEN CURRENT_TIMESTAMP ELSE verified_at END,next_check_at=CURRENT_TIMESTAMP+(? * INTERVAL '1 second'),lease_token=NULL,lease_until=NULL WHERE document_id=? AND lease_token=?",[$state,$message,json_encode($cursor,JSON_THROW_ON_ERROR),json_encode($evidence,JSON_THROW_ON_ERROR),$state,$delay,$row['document_id'],$token]);
            if(!$count)return;
            if($state==='confirmed')$this->db->update('kflow_document',['delivery_status'=>'sent'],['id'=>$row['document_id'],'connection_id'=>$row['connection_id']]);
            if($state==='failed')$this->db->update('kflow_document',['delivery_status'=>'failed'],['id'=>$row['document_id'],'connection_id'=>$row['connection_id']]);
            $this->audit($row,'document.verification.'.$state,['message'=>$message,'attempt'=>(int)$row['attempts']+1,'initiator'=>$actor?'user':'system','evidence'=>in_array($state,['confirmed','not_found','missing_reference'],true)?$evidence:[]],$actor);
        });
        return $this->status((int)$row['document_id']);
    }

    private function audit(array $doc,string $action,array $details,?int $actor):void
    {
        $this->db->insert('kflow_process_audit',['connection_id'=>$doc['connection_id'],'document_id'=>$doc['document_id']??$doc['id'],'actor_id'=>$actor??$doc['actor_id'],'action'=>$action,'details'=>json_encode($details,JSON_THROW_ON_ERROR)]);
    }
}

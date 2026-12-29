<?php
namespace App\Service;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;

final class PurchaseDraft
{
    public function __construct(private Connection $db) {}

    public function listing(array $key): array
    {
        [$connection,$actor,$kind,$doc]=$key;
        return $this->db->fetchAllAssociative("SELECT document_id,revision,updated_at, jsonb_array_length(content->'items') AS qty,
            left(coalesce(nullif(content#>>'{items,0,description}',''),content#>>'{values,data[notes]}','Sem itens'),90) AS label
            FROM kflow_purchase_draft WHERE connection_id=? AND actor_id=? AND kind=? AND (?=0 OR document_id=?) ORDER BY updated_at DESC",
            [$connection,$actor,$kind,$doc,$doc]);
    }

    public function get(array $key): ?array
    {
        $row=$this->db->fetchAssociative("SELECT revision,updated_at,content FROM kflow_purchase_draft WHERE connection_id=? AND actor_id=? AND kind=? AND document_id=?",$key);
        if (!$row) return null;
        $row['content']=json_decode($row['content'],true,64,JSON_THROW_ON_ERROR);
        return $row;
    }

    public function save(array $key,Request $r): string
    {
        $data=$r->request->all('data');
        foreach (['company_code','branch_code','application_user_code','erp_requester_code','requester','cost_center','warehouse'] as $name) unset($data[$name]);
        $items=json_decode($r->request->getString('items_json','[]'),true,32,JSON_THROW_ON_ERROR);
        if (!is_array($items) || !array_is_list($items) || count($items)>500 || array_filter($items,fn($i)=>!is_array($i))) {
            throw new \InvalidArgumentException('Confira os itens do rascunho.');
        }
        $values=[];
        foreach($data as $name=>$v) if(is_string($v) && preg_match('/^[a-z0-9_]+$/D',$name)) $values["data[$name]"]=$v;
        $values['department']=$r->request->getString('department');
        $body=json_encode(compact('values','items'),JSON_THROW_ON_ERROR);
        if(strlen($body)>1500000) throw new \InvalidArgumentException('Este rascunho excedeu o tamanho permitido.');
        $revision=bin2hex(random_bytes(16));
        $prior=$r->request->getString('draft_revision');
        if ($prior==='' && $key[3]<=0) $key[3]=-(int)$this->db->fetchOne("SELECT nextval('kflow_new_draft_id')");
        $changed=$prior===''
            ? $this->db->executeStatement("INSERT INTO kflow_purchase_draft(connection_id,actor_id,kind,document_id,revision,content) VALUES(?,?,?,?,?,?) ON CONFLICT DO NOTHING",[...$key,$revision,$body])
            : $this->db->executeStatement('UPDATE kflow_purchase_draft SET revision=?,content=?,updated_at=NOW() WHERE connection_id=? AND actor_id=? AND kind=? AND document_id=? AND revision=?',[$revision,$body,...$key,$prior]);
        if (!$changed) throw new \InvalidArgumentException('O rascunho mudou em outra tela. Reabra antes de substituir.');
        return $revision;
    }

    public function finish(array $key,Request $r): void
    {
        if ($r->request->getBoolean('draft_used') && 1!==$this->db->executeStatement('DELETE FROM kflow_purchase_draft WHERE connection_id=? AND actor_id=? AND kind=? AND document_id=? AND revision=?',[...$key,$r->request->getString('draft_revision')])) throw new \InvalidArgumentException('Rascunho já utilizado ou alterado. Consulte o histórico.');
    }
}

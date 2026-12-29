<?php
namespace App\Service;

use App\Entity\User;
use Doctrine\DBAL\Connection;

/** Approval belongs to an exact saved document revision, never to an ERP response. */
final class PortalApproval
{
    public function __construct(private readonly Connection $db) {}

    public static function required(string $kind): bool
    {
        return in_array($kind, ['requests', 'requisitions', 'purchase-orders'], true);
    }

    public static function canApprove(User $user, ?int $author = null): bool
    {
        return in_array(User::ROLE_ADMIN, $user->getRoles(), true)
            || in_array(strtolower($user->getUserIdentifier()), ['kadmin', 'kflow360'], true)
            || (in_array(User::ROLE_APPROVER, $user->getRoles(), true)
                && ($author === null || $author === $user->getId() || in_array($author, $user->getApprovalUserIds(), true)));
    }

    public static function revision(array $payload): string
    {
        unset($payload['_portal_approval']);
        // These two integration markers are updated outside the document editor.
        // Keep the original hash algorithm for documents submitted before approval cycles.
        if (isset($payload['_approval_cycle'])) unset($payload['_registration_status'], $payload['_registration_write_id']);
        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    public static function status(array $payload): array
    {
        $saved = $payload['_portal_approval'] ?? [];
        $revision = self::revision($payload);
        $valid = is_array($saved) && hash_equals($revision,(string)($saved['revision']??''));
        $decision = $valid ? ($saved['decision']??'approved') : 'pending';
        $plan = $valid ? ($saved['plan']??null) : null;
        return [
            'invalid'=>!$valid && !empty($saved['plan']),
            'approved'=>$decision==='approved', 'rejected'=>$decision==='rejected',
            'actor'=>$valid ? ($saved['actor']??'') : '', 'at'=>$valid ? ($saved['at']??'') : '',
            'revision'=>$revision,'reason'=>$valid ? ($saved['reason']??'') : '',
            'level'=>($plan['index']??0)+1, 'count'=>count($plan['steps']??[1]),
            'token'=>$plan['token']??'', 'plan'=>$plan,
        ];
    }

    public static function directBinding(string $organization,string $kind,array $bindings): ?int
    {
        if (!in_array($kind,['requests','requisitions'],true) || !in_array($organization,['WLM','SUPER'],true)) return null;
        $matches = array_filter($bindings, static fn(array $b): bool =>
            ($b['config']['purpose']??'') === 'create' &&
            ($b['config']['method']??'') === 'webservice' &&
            ($b['config']['preset']??'') === ($kind==='requests'?'senior-gerar-solicitacao':'senior-requisicao-agrupada')
        );
        return count($matches) === 1 ? (int)reset($matches)['id'] : null;
    }

    public static function directRequest(array $payload): array
    {
        unset($payload['_portal_approval']);
        $payload['_approval_cycle']=bin2hex(random_bytes(16));
        $payload['_portal_approval']=[
            'revision'=>self::revision($payload), 'decision'=>'approved',
            'policy'=>'direct-request', 'at'=>date(DATE_ATOM),
            'reason'=>'Envio direto sem aprovação'
        ];
        return $payload;
    }

    public static function begin(ApprovalLevels $rules, int $connection, string $kind, int $author, array $payload): array
    {
        if (!self::required($kind)) return $payload;
        unset($payload['_portal_approval']);
        // Even an unchanged resubmission must invalidate every previously opened form.
        $payload['_approval_cycle']=bin2hex(random_bytes(16));
        $plan=$rules->start($connection,$kind,$author,$payload);
        if ($plan) $payload['_portal_approval']=['revision'=>self::revision($payload),'decision'=>'pending','plan'=>$plan];
        return $payload;
    }

    public static function assigned(User $user, int $author, array $status): bool
    {
        if ($status['invalid'] || $status['approved'] || $status['rejected']) return false;
        return $status['plan'] ? self::canApprove($user) && in_array($user->getId(),$status['plan']['current'],true)
            : self::canApprove($user,$author);
    }

    public static function participant(User $user, int $author, array $status): bool
    {
        if ($status['invalid']) return false;
        if (!$status['plan']) return self::canApprove($user,$author);
        return self::assigned($user,$author,$status) || (self::canApprove($user)
            && in_array($user->getId(),array_column($status['plan']['trail'],'actor_id'),true));
    }

    public function approve(int $id, int $connection, User $user, string $revision, string $decision='approved', string $token='', string $reason=''): string
    {
        if (!in_array($decision,['approved','rejected'],true) || !self::canApprove($user)) throw new \InvalidArgumentException('Decisão não autorizada.');
        $reason=trim($reason);
        if (mb_strlen($reason)>500 || ($decision==='rejected' && $reason==='')) throw new \InvalidArgumentException('Para recusar, informe o motivo em até 500 caracteres.');
        return $this->db->transactional(function () use ($id,$connection,$user,$revision,$decision,$token,$reason): string {
            $doc=$this->db->fetchAssociative('SELECT * FROM kflow_document WHERE id=? AND connection_id=? FOR UPDATE',[$id,$connection]);
            if (!$doc || !self::required($doc['kind']) || !in_array($doc['delivery_status'],['draft','failed'],true)) {
                throw new \InvalidArgumentException('Documento indisponível para aprovação.');
            }
            $payload=json_decode($doc['payload'],true,512,JSON_THROW_ON_ERROR);
            $status=self::status($payload);
            if (!hash_equals($status['revision'],$revision)) throw new \InvalidArgumentException('O documento mudou. Atualize a fila.');
            if ($status['approved'] || $status['rejected']) {
                if ($status[$decision] && ($payload['_portal_approval']['actor_id']??null)===$user->getId()) return 'unchanged';
                throw new \InvalidArgumentException('Esta versão já foi decidida. Consulte o histórico.');
            }
            if (!self::assigned($user,(int)$doc['actor_id'],$status)) throw new \InvalidArgumentException('Esta etapa não pertence à sua fila.');
            $plan=$status['plan'];
            if ($plan) $plan=ApprovalLevels::decide($plan,$user,$token,$decision==='approved',$reason);
            $outcome=!empty($plan['current'])?'pending':$decision;
            $event=['revision'=>$revision,'actor_id'=>$user->getId(),'actor'=>$user->getUserIdentifier(),
                'level'=>$status['level'],'count'=>$status['count'],'at'=>gmdate('c'),'reason'=>$reason,
                'decision'=>$outcome,'amount'=>$payload['estimated_total']??0,'product'=>$payload['product']??''];
            $payload['_portal_approval']=$event+['plan'=>$plan];
            $this->db->update('kflow_document',['payload'=>json_encode($payload,JSON_THROW_ON_ERROR)],['id'=>$id]);
            $this->db->insert('kflow_process_audit',['connection_id'=>$connection,'document_id'=>$id,'actor_id'=>$user->getId(),
                'action'=>'document.portal.'.$decision,'details'=>json_encode($event,JSON_THROW_ON_ERROR)]);
            return $outcome;
        });
    }

    /** Call inside the transaction that changes the delivery status. */
    public function assertApproved(int $id, int $connection, ?string $revision = null): void
    {
        $doc = $this->db->fetchAssociative('SELECT kind,payload FROM kflow_document WHERE id=? AND connection_id=? FOR UPDATE', [$id, $connection]);
        if (!$doc) throw new \InvalidArgumentException('Documento não encontrado.');
        if (!self::required($doc['kind'])) return;
        $payload = json_decode($doc['payload'], true, 512, JSON_THROW_ON_ERROR);
        if (!self::status($payload)['approved'] || ($revision !== null && !hash_equals(self::revision($payload), $revision))) {
            throw new \InvalidArgumentException('Aguardando aprovação do responsável. Alterações exigem nova aprovação antes do envio ao ERP.');
        }
    }
}

<?php

namespace App\EventSubscriber;

use App\Entity\{Company, User};
use App\Entity\Governance\AuditLog;
use App\Service\OperationalAudit;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

#[AsDoctrineListener(event: Events::onFlush)]
final class EntityAuditSubscriber
{
    public function __construct(private readonly Security $security, private readonly RequestStack $requests) {}
    public function onFlush(OnFlushEventArgs $event): void
    {
        $em = $event->getObjectManager(); $uow = $em->getUnitOfWork(); $request = $this->requests->getCurrentRequest();
        foreach (['create'=>$uow->getScheduledEntityInsertions(), 'update'=>$uow->getScheduledEntityUpdates(), 'delete'=>$uow->getScheduledEntityDeletions()] as $action=>$entities) {
            foreach ($entities as $entity) {
                if ($entity instanceof AuditLog) continue;
                $meta=$em->getClassMetadata($entity::class); $before=[]; $after=[];
                if ('delete' === $action) foreach ($meta->getFieldNames() as $field) $before[$field]=$this->value($meta->getFieldValue($entity,$field));
                else foreach ($uow->getEntityChangeSet($entity) as $field=>$change) { $before[$field]=$this->value($change[0]); $after[$field]=$this->value($change[1]); }
                $company = $entity instanceof Company ? $entity : (method_exists($entity, 'getCompany') ? $entity->getCompany() : null);
                $id = $meta->getIdentifierValues($entity);
                $log = new AuditLog();
                $log->setAction('entity.'.$action)->setEntityType(mb_substr($meta->getName(),0,100))->setEntityId($id ? json_encode($id,JSON_THROW_ON_ERROR) : null)
                    ->setDescription('Cadastro '.$action.' · '.$meta->getName())->setUserIdentifier($this->security->getUser()?->getUserIdentifier())
                    ->setTenantId($company instanceof Company ? $company->getId() : ($request?->attributes->get('_audit_company')))
                    ->setBeforeValue(OperationalAudit::redact($before))->setAfterValue(OperationalAudit::redact($after))
                    ->setIpAddress($request?->getClientIp())->setMetadata(['route'=>$request?->attributes->get('_route')]);
                // The audit entry participates in the same ORM transaction as the changed entity.
                $em->persist($log); $uow->computeChangeSet($em->getClassMetadata(AuditLog::class),$log);
            }
        }
    }
    private function value(mixed $v): mixed
    {
        if ($v instanceof \DateTimeInterface) return $v->format(DATE_ATOM);
        if (is_object($v)) return ['type'=>$v::class, 'id'=>method_exists($v,'getId') ? $v->getId() : null];
        return $v;
    }
}

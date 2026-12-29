<?php

namespace App\EventSubscriber;

use App\Entity\User;
use App\Service\{OperationalAudit, KFlowAccess};
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\{ControllerEvent, TerminateEvent};
use Symfony\Component\Security\Http\Event\{LoginSuccessEvent, LoginFailureEvent, LogoutEvent};

final class OperationalAuditSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly OperationalAudit $audit, private readonly Security $security, private readonly KFlowAccess $access, private readonly LoggerInterface $logger) {}
    public static function getSubscribedEvents(): array
    {
        return [ControllerEvent::class => 'capture', TerminateEvent::class => ['terminate', -100], LoginSuccessEvent::class => 'login', LoginFailureEvent::class => 'failure', LogoutEvent::class => ['logout', -100]];
    }
    public function capture(ControllerEvent $event): void
    {
        if (!$event->isMainRequest()) return;
        $u = $this->security->getUser();
        if ($u instanceof User) {
            $event->getRequest()->attributes->set('_audit_actor', $u->getUserIdentifier());
            $event->getRequest()->attributes->set('_audit_company', $this->access->activeCompany($u)?->getId());
        }
    }
    public function terminate(TerminateEvent $event): void
    {
        if (!$event->isMainRequest()) return;
        $r = $event->getRequest(); $route = (string) $r->attributes->get('_route', '');
        if ('' === $route || str_starts_with($route, '_')) return;
        $actor = $r->attributes->get('_audit_actor') ?? $this->security->getUser()?->getUserIdentifier();
        if (!$actor && $event->getResponse()->getStatusCode() < 400) return;
        $this->safe('http.'.strtolower($r->getMethod()), $route, $r->attributes->get('_audit_company'), ['status' => $event->getResponse()->getStatusCode(), 'changed_fields' => array_values(array_filter(array_keys($r->request->all()), static fn ($key) => !preg_match('/pass|senha|secret|token|credential/i', $key)))], $actor);
    }
    public function login(LoginSuccessEvent $event): void
    {
        $u = $event->getUser();
        $this->safe('login', 'Sessão', $u instanceof User ? $this->access->activeCompany($u)?->getId() : null, ['result' => 'success'], $u->getUserIdentifier());
    }
    public function failure(LoginFailureEvent $event): void
    {
        $this->safe('login.failed', 'Sessão', null, ['result' => 'failure'], null);
    }
    public function logout(LogoutEvent $event): void
    {
        $u = $event->getToken()?->getUser();
        if ($u) $this->safe('logout', 'Sessão', $event->getRequest()->hasSession() ? $event->getRequest()->getSession()->get('kflow_company_id') : null, ['result' => 'success'], $u->getUserIdentifier());
    }
    private function safe(string $action, string $type, ?int $company, array $data, ?string $actor): void
    {
        // Audit transport failure must not prevent logout or turn an already committed request into a false failure.
        try { $this->audit->record($action, $type, null, $company, [], $data, $actor); }
        catch (\Throwable $e) { $this->logger->error('Falha ao persistir auditoria operacional.', ['action' => $action, 'exception_class' => $e::class]); }
    }
}

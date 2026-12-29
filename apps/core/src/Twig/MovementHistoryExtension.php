<?php
namespace App\Twig;
use App\Entity\User;
use App\Service\{MovementHistory,KFlowAccess};
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Attribute\AsTwigFunction;
final class MovementHistoryExtension
{
 public function __construct(private readonly MovementHistory $history,private readonly KFlowAccess $access,private readonly Security $security,private readonly RequestStack $requests) {}
 #[AsTwigFunction('kflow_daily_history')]
 public function daily(string $type): array {
  $user=$this->security->getUser();$company=$user instanceof User?$this->access->activeCompany($user)?->getId():null;
  if(!$company)return ['rows'=>[],'total'=>0,'page'=>1,'perPage'=>5];
  $today=MovementHistory::today();
  return $this->history->search($user,$type,$this->requests->getCurrentRequest()?->query->getInt('history_page',1)??1,$company,'',['date_from'=>$today,'date_to'=>$today],5);
 }
}

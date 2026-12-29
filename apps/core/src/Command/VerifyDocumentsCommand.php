<?php
namespace App\Command;
use App\Service\DocumentVerification;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface,InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name:'kflow:documents:verify',description:'Consulta documentos pendentes no ERP, sem criar ou reenviar documentos.')]
final class VerifyDocumentsCommand extends Command
{
    public function __construct(private readonly Connection $db,private readonly DocumentVerification $verification){parent::__construct();}
    protected function configure():void{$this->addOption('limit',null,InputOption::VALUE_REQUIRED,'Máximo de documentos por execução',3)->addOption('time-budget',null,InputOption::VALUE_REQUIRED,'Orçamento entre consultas em segundos',50);}
    protected function execute(InputInterface $input,OutputInterface $output):int
    {
        $limit=max(1,min(100,(int)$input->getOption('limit')));$deadline=microtime(true)+max(1,min(300,(int)$input->getOption('time-budget')));
        $ids=$this->db->fetchFirstColumn("SELECT document_id FROM kflow_document_verification WHERE verified_at IS NULL AND next_check_at<=CURRENT_TIMESTAMP AND (lease_until IS NULL OR lease_until<CURRENT_TIMESTAMP) ORDER BY next_check_at,document_id LIMIT ".$limit);
        foreach($ids as $id){if(microtime(true)>$deadline)break;$result=$this->verification->check((int)$id);$output->writeln(json_encode(['document'=>(int)$id,'state'=>$result['state'],'attempts'=>$result['attempts']??0],JSON_THROW_ON_ERROR));}
        return Command::SUCCESS;
    }
}

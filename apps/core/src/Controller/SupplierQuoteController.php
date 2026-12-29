<?php
namespace App\Controller;

use App\Service\ProcurementStore;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request,Response};
use Symfony\Component\Routing\Attribute\Route;

final class SupplierQuoteController extends AbstractController
{
    #[Route('/cotacao/{token}', name:'kflow_supplier_quote', requirements:['token'=>'[a-f0-9]{64}'], methods:['GET','POST'])]
    public function quote(string $token, Request $request, Connection $db, ProcurementStore $store): Response
    {
        $row = $db->fetchAssociative('SELECT i.*,s.name,s.document,p.state FROM kflow_quote_invitation i JOIN kflow_procurement_supplier s ON s.id=i.supplier_id JOIN kflow_procurement p ON p.id=i.procurement_id WHERE i.token_hash=?', [hash('sha256',$token)]);
        if (!$row || $row['expires_at'] < date('Y-m-d H:i:s')) throw $this->createNotFoundException('Convite inválido ou expirado.');
        $state = json_decode($row['state'], true, 512, JSON_THROW_ON_ERROR);
        $bid = $state['rfq']['bids'][(string)$row['supplier_id']] ?? [];
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('supplier-quote-'.hash('sha256',$token), (string)$request->request->get('_token'))) throw $this->createAccessDeniedException('Atualize a página.');
            $file = $request->files->get('file');
            try {
                if ($file && (!$file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile || !$file->isValid() || $file->getSize()>5*1024*1024 || !in_array($file->getMimeType(),['image/jpeg','image/png','application/pdf'],true))) throw new \InvalidArgumentException('O anexo deve ser JPG, PNG ou PDF de até 5 MB.');
                $saved = $store->submitExternalBid($token, $request->request->all(), 'Fornecedor '.$row['document']);
                if ($file) {
                    $key=bin2hex(random_bytes(24));$dir=$this->getParameter('kernel.project_dir').'/var/procurement-files';
                    $name=mb_substr(basename(str_replace('\\','/',$file->getClientOriginalName())),0,180);$mime=$file->getMimeType();$file->move($dir,$key);
                    try {$db->insert('kflow_procurement_file',['procurement_id'=>$row['procurement_id'],'supplier_id'=>$row['supplier_id'],'filename'=>$name,'storage_key'=>$key,'mime'=>$mime]);} catch(\Throwable $e){@unlink($dir.'/'.$key);throw $e;}
                }
                $this->addFlash('success','Proposta recebida e lacrada. O comprador verá os valores após todos responderem.');
                return $this->redirectToRoute('kflow_supplier_quote',['token'=>$token],Response::HTTP_SEE_OTHER);
            } catch (\InvalidArgumentException $e) {$error=$e->getMessage();}
        }
        $response=$this->render('kflow/procurement/supplier_quote.html.twig',['invitation'=>$row,'state'=>$state,'bid'=>$bid,'token'=>$token,'csrfId'=>'supplier-quote-'.hash('sha256',$token),'error'=>$error]);
        $response->headers->set('Cache-Control','private, no-store');
        $response->headers->set('X-Robots-Tag','noindex, nofollow');
        return $response;
    }
}

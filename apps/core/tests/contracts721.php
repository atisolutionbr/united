<?php
declare(strict_types=1);
use App\Service\{EdocsDownload,OrderContractUnavailable,PlatformRequester};
foreach (['EdocsDownload','OrderContractUnavailable','PlatformRequester'] as $name) require __DIR__.'/../src/Service/'.$name.'.php';
foreach (['http://example.com/SDE/Download','https://usr:pass@example.com/SDE/Download','https://example.com/Download?token=1','https://scnweb01.seniorcloud.com.br:36801/SDE/Download'] as $url) {
    try { EdocsDownload::endpoint($url,'HML'); } catch (InvalidArgumentException) { continue; }
    throw new RuntimeException('URL indevida');
}
if (EdocsDownload::endpoint('https://example.com/SDE/Download?wsdl','HML')!=='https://example.com/SDE/Download') throw new RuntimeException();
foreach (['HTTP 404','Operation timed out','Could not resolve host','SSL certificate'] as $err) {
    $msg=OrderContractUnavailable::reason(new RuntimeException($err.' secret'));
    if (str_contains($msg,'secret') || str_contains($msg,'inválido')) throw new RuntimeException($msg);
}
$line=PlatformRequester::authorItems(['erp_requester_code'=>'100','cost_center'=>'200'],[[]])[0];
if ($line['application_user_code']!=='100'||$line['cost_center']!=='200') throw new RuntimeException();
echo "721 OK\n";

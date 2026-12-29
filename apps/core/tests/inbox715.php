<?php
use App\Service\ElectronicInbox;
require __DIR__.'/../src/Service/ElectronicInbox.php';
$rows=[];
for($n=1;$n<=41;$n++) $rows[]=['DATEMI'=>'23/12/2026','CGCFOR'=>'1234567890123','NUMNFC'=>$n,'CHVNEL'=>str_repeat('7',44)];
foreach ([[1,20,1],[2,20,21],[3,1,41],[999,1,41]] as [$page,$size,$id]){
 $res=ElectronicInbox::page($rows,'01.234.567/8901-23','2026-12-23',$page);
 if ($res['total']!==41 || count($res['rows'])!==$size || $res['rows'][0]['NUMNFC']!==$id) throw new Exception('page');
}
if(ElectronicInbox::page($rows,'','2026-12-24',1)['total'] || ElectronicInbox::page($rows,'999','',1)['total']) throw new Exception('filter');
echo "INBOX_715_OK\n";

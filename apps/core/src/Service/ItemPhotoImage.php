<?php
namespace App\Service;
final class ItemPhotoImage
{
 public static function prepare(string $bytes):array{
  if(strlen($bytes)>5*1024*1024||$bytes==='')throw new \InvalidArgumentException('Escolha uma foto de até 5 MB.');
  $info=@getimagesizefromstring($bytes);
  if(!$info||!in_array($info['mime'],['image/jpeg','image/png','image/webp'],true)||$info[0]*$info[1]>16_000_000)throw new \InvalidArgumentException('Use JPG, PNG ou WebP com até 16 megapixels.');
  $image=@imagecreatefromstring($bytes);if(!$image)throw new \InvalidArgumentException('Não foi possível ler esta foto.');
  try{
   $ratio=min(1,160/max($info[0],$info[1]));$w=max(1,(int)round($info[0]*$ratio));$h=max(1,(int)round($info[1]*$ratio));$thumb=imagecreatetruecolor($w,$h);
   imagefill($thumb,0,0,imagecolorallocate($thumb,255,255,255));imagecopyresampled($thumb,$image,0,0,0,0,$w,$h,$info[0],$info[1]);
   ob_start();imagejpeg($thumb,null,82);$small=ob_get_clean();imagedestroy($thumb);
   return ['mime'=>$info['mime'],'image_base64'=>base64_encode($bytes),'thumbnail_base64'=>base64_encode($small),'revision'=>hash('sha256',$bytes)];
  }finally{imagedestroy($image);}
 }
}

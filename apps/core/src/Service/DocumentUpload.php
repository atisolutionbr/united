<?php
declare(strict_types=1);
namespace App\Service;
use Symfony\Component\HttpFoundation\{Response,File\UploadedFile};

final class DocumentUpload
{
    /** The browser filename and content type are not trusted. */
    public static function read(?UploadedFile $file, bool $pdfOnly=false): ?array
    {
        if (!$file) return null;
        if (!$file->isValid() || !$file->getSize() || $file->getSize()>5242880)
            throw new \InvalidArgumentException('Selecione um arquivo válido de até 5 MB.');
        return self::bytes($file->getContent(),$pdfOnly);
    }

    public static function bytes(string $bytes,bool $pdfOnly): array
    {
        if (!$bytes || strlen($bytes)>5242880) throw new \InvalidArgumentException('Confira o tamanho do arquivo.');
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if ($mime==='application/pdf' && str_starts_with($bytes,'%PDF-') && str_contains(substr($bytes,-2048),'%%EOF')) {
            if (preg_match('~/((?:JavaScript|JS|OpenAction|Launch|EmbeddedFile|RichMedia))\b~i',$bytes))
                throw new \InvalidArgumentException('Envie um PDF estático sem ações ou anexos internos.');
        } elseif (!$pdfOnly && in_array($mime,['image/png','image/jpeg'],true) && ($size=@getimagesizefromstring($bytes)) && $size[0]*$size[1]<=24000000 && $size['mime']===$mime) {
            // Keep the original bytes for audit.
        } else throw new \InvalidArgumentException('Formato inválido. Confira o documento e o tamanho.');
        return ['mime'=>$mime,'body'=>base64_encode($bytes),'digest'=>hash('sha256',$bytes)];
    }

    public static function view(array $file, string $label, bool $download=false): Response
    {
        $body=base64_decode($file['body'],true);
        if ($body===false || !hash_equals($file['digest'],hash('sha256',$body))) throw new \RuntimeException('Arquivo corrompido.');
        $ext=match($file['mime']){'image/png'=>'png','image/jpeg'=>'jpg','application/pdf'=>'pdf'};
        return new Response($body,200,['Content-Type'=>$file['mime'],'Content-Length'=>(string)strlen($body),
            'Content-Disposition'=>($download?'attachment':'inline').'; filename="'.$label.'.'.$ext.'"',
            'X-Content-Type-Options'=>'nosniff','Cache-Control'=>'private, no-store','Content-Security-Policy'=>"default-src 'none'; frame-ancestors 'self'"]);
    }
}

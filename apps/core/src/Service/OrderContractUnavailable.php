<?php
declare(strict_types=1);
namespace App\Service;

/** Raised exclusively before __soapCall. Do not expose the URL or authentication data. */
final class OrderContractUnavailable extends \RuntimeException
{
    public static function reason(\Throwable $error): string
    {
        $text=$error->getMessage();
        $reason=match(true) {
            preg_match('/HTTP (\d{3})/i',$text,$http)===1=>'HTTP '.$http[1],
            preg_match('/timed out|timeout/i',$text)===1=>'tempo limite excedido',
            preg_match('/resolve host|getaddrinfo/i',$text)===1=>'falha de DNS',
            preg_match('/TLS|certificate|SSL/i',$text)===1=>'falha de certificado ou TLS',
            str_contains($text,'já está sendo consultado')=>'consulta do contrato em andamento',
            default=>'contrato indisponível ou inválido'
        };
        return 'OC não transmitida. Falha ao carregar WSDL/XSD do Senior ('.$reason.'). Confira a conexão e tente novamente nesta ordem.';
    }
}

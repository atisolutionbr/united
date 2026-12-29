<?php

namespace App\Service;

/**
 * SOAP transport that keeps the original hostname (and TLS SNI) while routing
 * a configured ERP hostname to a specific IP address. Equivalent to curl
 * --resolve, without placing customer network data in Docker or source code.
 */
final class ResolvedSoapClient extends \SoapClient
{
    public function __construct(
        string $wsdl,
        array $options,
        private readonly string $resolveHost,
        private readonly string $resolveIp,
        private readonly int $timeoutSeconds,
        private readonly bool $soapUiCompatibility = false,
    ) {
        parent::__construct($wsdl, $options);
    }

    public function __doRequest(string $request, string $location, string $action, int $version, bool $oneWay = false): ?string
    {
        if (!function_exists('curl_init')) throw new \SoapFault('HTTP', 'Extensão cURL indisponível para o WebService configurado.');

        $host = strtolower((string) parse_url($location, PHP_URL_HOST));
        $scheme = strtolower((string) parse_url($location, PHP_URL_SCHEME));
        $port = (int) (parse_url($location, PHP_URL_PORT) ?: ('https' === $scheme ? 443 : 80));
        $headers = SOAP_1_2 === $version
            ? ['Content-Type: application/soap+xml; charset=utf-8; action="'.$action.'"']
            : ['Content-Type: text/xml; charset=utf-8', 'SOAPAction: "'.$action.'"'];
        if ($this->soapUiCompatibility && SOAP_1_1 === $version) {
            $headers = ['Content-Type: text/xml;charset=UTF-8', 'SOAPAction: "'.$action.'"', 'Connection: Keep-Alive', 'Accept:'];
            if (!preg_match('/<[A-Za-z_][\w.-]*:Header\b/', $request)) {
                $request = preg_replace('/(<([A-Za-z_][\w.-]*):Body>)/', '<$2:Header/>$1', $request, 1);
            }
        }
        $curl = curl_init($location);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $request,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => min(15, $this->timeoutSeconds),
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_ENCODING => '',
        ]);
        if ($this->soapUiCompatibility) {
            curl_setopt_array($curl, [
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_USERAGENT => 'Apache-HttpClient/4.1.1 (java 1.5)',
                CURLOPT_ENCODING => 'gzip,deflate',
            ]);
        }
        if ($host === strtolower($this->resolveHost) && filter_var($this->resolveIp, FILTER_VALIDATE_IP)) curl_setopt($curl, CURLOPT_RESOLVE, [$host.':'.$port.':'.$this->resolveIp]);

        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if (false === $response) throw new \SoapFault('HTTP', 'Não foi possível conectar ao WebService: '.$error);
        if ($status >= 400) throw new \SoapFault('HTTP', 'O WebService respondeu HTTP '.$status.'.');

        return $oneWay ? null : $response;
    }
}

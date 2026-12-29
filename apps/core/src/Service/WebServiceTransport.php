<?php

namespace App\Service;

/** Keeps network routing in the encrypted company connection profile, never in source or Docker topology. */
final class WebServiceTransport
{
    /** @param array<string, mixed> $settings @return array{success: bool, status: int, responseTimeMs: int, message: string} */
    public function test(string $endpoint, int $timeoutSeconds, array $settings = []): array
    {
        if (!function_exists('curl_init')) return ['success' => false, 'status' => 0, 'responseTimeMs' => 0, 'message' => 'Extensão cURL indisponível no ambiente.'];
        $started = hrtime(true);
        $curl = curl_init($endpoint);
        curl_setopt_array($curl, [
            CURLOPT_NOBODY => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(15, $timeoutSeconds),
            CURLOPT_TIMEOUT => $timeoutSeconds,
        ]);
        $this->applyResolution($curl, $endpoint, $settings);
        $result = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        $elapsed = (int) round((hrtime(true) - $started) / 1_000_000);
        if (false === $result && 0 === $status) return ['success' => false, 'status' => 0, 'responseTimeMs' => $elapsed, 'message' => 'Não foi possível obter resposta do WebService'.($error ? ': '.$error : '.').''];

        return ['success' => $status > 0 && $status < 500, 'status' => $status, 'responseTimeMs' => $elapsed, 'message' => sprintf('WebService respondeu HTTP %d.', $status)];
    }

    /** @param array<string, mixed> $settings */
    public function soapClient(string $wsdl, array $options, array $settings): \SoapClient
    {
        $resolution = $this->resolution($wsdl, $settings);
        $soapUiCompatibility = !empty($settings['soapui_compatibility']);
        if (null === $resolution && !$soapUiCompatibility) return new \SoapClient($wsdl, $options);
        if (!function_exists('curl_init')) throw new \RuntimeException('Extensão cURL indisponível para resolver o host configurado.');

        $timeout = max(1, min(120, (int) ($options['connection_timeout'] ?? $settings['timeout_seconds'] ?? 20)));
        if ($soapUiCompatibility) {
            $timeout = max(1, min(120, (int) ($settings['timeout_seconds'] ?? 45)));
        }
        $document = $this->download($wsdl, $timeout, $settings);
        $temporary = tempnam(sys_get_temp_dir(), 'kflow-wsdl-');
        if (false === $temporary) throw new \RuntimeException('Não foi possível preparar o contrato WSDL para consulta.');
        $schemas = [];
        try {
            $xml = new \DOMDocument();
            if (!$xml->loadXML($document, LIBXML_NONET)) throw new \RuntimeException('Contrato WSDL inválido.');
            $xpath = new \DOMXPath($xml);
            $xpath->registerNamespace('xs', 'http://www.w3.org/2001/XMLSchema');
            foreach ($xpath->query('//xs:import[@schemaLocation]') as $import) {
                $url = $import->getAttribute('schemaLocation');
                if (parse_url($url, PHP_URL_HOST) !== parse_url($wsdl, PHP_URL_HOST) || parse_url($url, PHP_URL_SCHEME) !== parse_url($wsdl, PHP_URL_SCHEME) || parse_url($url, PHP_URL_PORT) !== parse_url($wsdl, PHP_URL_PORT)) continue;
                $schema = tempnam(sys_get_temp_dir(), 'kflow-xsd-');
                if ($schema === false) throw new \RuntimeException('Falha ao preparar o esquema SOAP.');
                $schemas[] = $schema;
                if (file_put_contents($schema, $this->download($url, $timeout, $settings)) === false) throw new \RuntimeException('Falha ao gravar o esquema SOAP.');
                $import->setAttribute('schemaLocation', $schema);
            }
            if (!$xml->save($temporary)) throw new \RuntimeException('Falha ao preparar o contrato SOAP.');
            $location = $this->soapLocation($document);
            // A resolved connection must not silently leave the configured origin:
            // some production WSDLs advertise a homologation hostname.
            if (null !== $location && null !== $resolution) $location = self::resolvedSoapLocation($wsdl, $location);
            if (null !== $location) $options['location'] = $location;

            return new ResolvedSoapClient($temporary, $options, $resolution['host'] ?? (string)parse_url($wsdl, PHP_URL_HOST), $resolution['ip'] ?? '', $timeout, $soapUiCompatibility);
        } finally {
            @unlink($temporary);
            foreach ($schemas as $schema) @unlink($schema);
        }
    }

    /** @param resource $curl @param array<string, mixed> $settings */
    private function applyResolution($curl, string $endpoint, array $settings): void
    {
        $resolution = $this->resolution($endpoint, $settings);
        if (null === $resolution) return;
        $port = (int) (parse_url($endpoint, PHP_URL_PORT) ?: ('https' === strtolower((string) parse_url($endpoint, PHP_URL_SCHEME)) ? 443 : 80));
        curl_setopt($curl, CURLOPT_RESOLVE, [$resolution['host'].':'.$port.':'.$resolution['ip']]);
    }

    /** @param array<string, mixed> $settings @return array{host: string, ip: string}|null */
    private function resolution(string $endpoint, array $settings): ?array
    {
        $ip = trim((string) ($settings['resolve_ip'] ?? ''));
        if (!filter_var($ip, FILTER_VALIDATE_IP)) return null;
        $endpointHost = strtolower((string) parse_url($endpoint, PHP_URL_HOST));
        $host = strtolower(trim((string) ($settings['resolve_host'] ?? $endpointHost)));
        if ('' === $host || $host !== $endpointHost || !preg_match('/^[a-z0-9.-]+$/i', $host)) return null;

        return ['host' => $host, 'ip' => $ip];
    }

    /** @param array<string, mixed> $settings */
    private function download(string $endpoint, int $timeoutSeconds, array $settings): string
    {
        $identity = json_encode([$endpoint, $this->resolution($endpoint, $settings)], JSON_THROW_ON_ERROR);
        return (new SoapContractCache())->read($identity, fn () => $this->downloadContract($endpoint, $timeoutSeconds, $settings));
    }

    private function downloadContract(string $endpoint, int $timeoutSeconds, array $settings): string
    {
        $curl = curl_init($endpoint);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(15, $timeoutSeconds),
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_ENCODING => '',
        ]);
        $this->applyResolution($curl, $endpoint, $settings);
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if (false === $response || $status < 200 || $status >= 300) throw new \RuntimeException('Não foi possível baixar o WSDL'.($error ? ': '.$error : ' (HTTP '.$status.').'));

        return $response;
    }

    private function soapLocation(string $wsdl): ?string
    {
        if (preg_match('/<soap(?:12)?:address[^>]+location=["\']([^"\']+)["\']/i', $wsdl, $matches)) return html_entity_decode($matches[1], ENT_QUOTES | ENT_XML1);

        return null;
    }

    public static function resolvedSoapLocation(string $wsdl, string $advertised): string
    {
        $origin = parse_url($wsdl);
        $service = parse_url($advertised);
        if (!is_array($origin) || !is_array($service) || !in_array($origin['scheme'] ?? '', ['http','https'], true)
            || empty($origin['host']) || !in_array($service['scheme'] ?? '', ['http','https'], true)
            || empty($service['host']) || isset($service['user']) || isset($service['pass'])) {
            throw new \InvalidArgumentException('Endereço SOAP inválido no contrato do WebService.');
        }
        return $origin['scheme'].'://'.$origin['host'].(isset($origin['port']) ? ':'.$origin['port'] : '')
            .($service['path'] ?? '/').(isset($service['query']) ? '?'.$service['query'] : '');
    }
}

<?php
namespace App\Service;

/** Caches public XML contracts only. Business responses and credentials are never stored. */
final class SoapContractCache
{
    public function __construct(private readonly ?string $directory = null, private readonly int $ttl = 3600, private readonly int $failureTtl = 10) {}

    public function read(string $identity, callable $download): string
    {
        $directory = $this->directory ?? dirname(__DIR__, 2).'/var/soap-contracts';
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) return $download();
        $path = $directory.'/'.hash('sha256', $identity).'.xml';
        $lock = fopen($path.'.lock', 'c');
        if (!$lock) return $download();
        try {
            // Never queue PHP workers behind a slow TLS/WSDL download.
            if (!flock($lock, LOCK_EX | LOCK_NB)) throw new \RuntimeException('O contrato SOAP já está sendo consultado. Tente novamente em alguns segundos.');
            clearstatcache(true, $path);
            if (is_file($path) && filemtime($path) > time()-$this->ttl) {
                $document = file_get_contents($path);
                if (is_string($document) && $document !== '') return $document;
            }
            $failure = $path.'.failed';
            clearstatcache(true, $failure);
            if ($this->failureTtl > 0 && is_file($failure) && filemtime($failure) > time()-$this->failureTtl) {
                throw new \RuntimeException('O servidor do contrato SOAP não respondeu recentemente. Aguarde alguns segundos para tentar novamente.');
            }
            try { $document = $download(); }
            catch (\Throwable $exception) { touch($failure); throw $exception; }
            if (is_file($failure)) unlink($failure);
            $xml = new \DOMDocument();
            $previous = libxml_use_internal_errors(true);
            try {
                if (!$xml->loadXML($document, LIBXML_NONET) || !in_array($xml->documentElement?->localName, ['definitions', 'schema', 'description'], true)) {
                    throw new \RuntimeException('O servidor não retornou um contrato XML válido.');
                }
            } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
            $temporary = tempnam($directory, 'contract-');
            if ($temporary !== false) {
                try {
                    if (file_put_contents($temporary, $document) !== false) {
                        chmod($temporary, 0600);
                        if (!rename($temporary, $path)) throw new \RuntimeException('Não foi possível atualizar o contrato SOAP.');
                    }
                } finally { if (is_file($temporary)) unlink($temporary); }
            }
            return $document;
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }
}

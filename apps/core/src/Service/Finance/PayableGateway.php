<?php

declare(strict_types=1);

namespace App\Service\Finance;

use App\Entity\ErpConnection;
use App\Service\DatabaseSchemaInspector;
use App\Service\ProcessGateway;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

final class PayableGateway
{
    public function __construct(
        private ProcessGateway $gateway,
        private LoggerInterface $logger,
        private DatabaseSchemaInspector $schema,
        private SeniorPayableService $senior,
    ) {}

    public function validate(ErpConnection $connection, array $config): array
    {
        $ctx = PayableContract::context($connection);
        if ($ctx['senior']) {
            $config = PayableContract::senior();
        }
        if (($config['method'] ?? null) !== $ctx['method'] || ($config['purpose'] ?? null) !== 'create') {
            throw new InvalidArgumentException('Peça ao KAdmin para configurar a integração financeira desta filial.');
        }
        return $this->gateway->validate($connection, $config);
    }

    /** The ERP key is supplied. Do not call lastInsertId on tables without a sequence. */
    private function insert(ErpConnection $connection, array $config, array $data): array
    {
        $settings = $connection->getSettingsForMethod('database');
        $pdo = $this->schema->open($settings);
        $quote = static function (string $name) use ($settings): string {
            return implode('.', array_map(static fn ($part) => match ($settings['driver'] ?? 'sqlserver') {
                'sqlserver' => '['.$part.']',
                'mysql', 'mariadb' => '`'.$part.'`',
                default => '"'.$part.'"',
            }, explode('.', ProcessGateway::identifier($name))));
        };
        $table = $quote($config['table']);
        $columns = $values = $where = $keys = [];
        foreach ($config['mapping'] as $key => $target) {
            $columns[] = $quote($target);
            $values[] = $data[$key];
            if (in_array($key,['company','branch','supplier','title_type','reference'],true)) {
                $where[] = $quote($target).' = ?';
                $keys[] = $data[$key];
            }
        }
        if (count($keys) !== 5) {
            throw new InvalidArgumentException('A chave do título está incompleta.');
        }
        $pdo->beginTransaction();
        try {
            $check = $pdo->prepare('SELECT COUNT(*) FROM '.$table.' WHERE '.implode(' AND ',$where));
            $check->execute($keys);
            $count = $check->fetchColumn();
            $check->closeCursor();
            if ((string) $count !== '0') {
                throw new \RuntimeException('Chave já existente no ERP.');
            }
            $sql = 'INSERT INTO '.$table.' ('.implode(',',$columns).') VALUES ('.implode(',',array_fill(0,count($values),'?')).')';
            $pdo->prepare($sql)->execute($values);
            $check->execute($keys);
            $count = $check->fetchColumn();
            $check->closeCursor();
            if ((string) $count !== '1' || !$pdo->commit()) {
                throw new \RuntimeException('O banco não confirmou uma única inclusão.');
            }
            return ['confirmed', $data['reference'], 'Gravação confirmada na tabela vinculada.'];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function checkSenior(ErpConnection $connection): void
    {
        $this->senior->check($connection);
    }

    /** Resolve the transport without inserting the title. The caller must commit the claim first. */
    public function prepare(ErpConnection $connection, array $config, array $data, string $key): \Closure
    {
        $ctx = PayableContract::context($connection);
        $config = $this->validate($connection, $config);
        if ($ctx['senior']) {
            return $this->senior->prepare($connection, $data);
        }
        return fn () => $this->sendMapped($connection, $config, $data, $key);
    }

    private function sendMapped(ErpConnection $connection, array $config, array $data, string $key): array
    {
        $response = null;
        try {
            if ($config['method'] === 'database') {
                return $this->insert($connection, $config, $data);
            }
            $this->gateway->create($connection, $config, $data, $key, static function (array $result) use (&$response): void {
                $response = $result;
            });
            $number = ProcessGateway::readPath($response, $config['number_path']);
            if ((is_string($number) || is_int($number)) && !in_array(trim((string) $number), ['', '0'], true) && mb_strlen((string) $number) <= 100) {
                return ['confirmed', trim((string) $number), 'Inclusão confirmada pelo ERP.'];
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Retorno financeiro não confirmado', ['key' => $key, 'exception_class' => $e::class]);
        }
        return PayableContract::uncertain();
    }
}

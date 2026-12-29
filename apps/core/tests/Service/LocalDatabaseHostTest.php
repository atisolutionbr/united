<?php
namespace App\Tests\Service;
use App\Service\ErpConnectionProfile;
use PHPUnit\Framework\TestCase;
final class LocalDatabaseHostTest extends TestCase {
 public function testDriverUsesConfiguredHostWithoutRuntimeRewrite(): void {
  foreach(['localhost','127.0.0.1','localhost\\sqlexpress','10.20.30.40','sql.cliente.local'] as $host) self::assertSame($host,ErpConnectionProfile::databaseHost($host));
  self::assertSame('sql.cliente.local',ErpConnectionProfile::databaseHost(' sql.cliente.local '));
 }
}

<?php

namespace Tests\Unit;

use App\Services\TrustFixSchemaSnapshot;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TrustFixSchemaSnapshotTest extends TestCase
{
    public function test_refuses_wrong_configured_database_before_querying(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('getDriverName')->willReturn('mysql');
        $db->method('getDatabaseName')->willReturn('fixture_database');
        $db->expects($this->never())->method('select');
        $this->expectException(InvalidArgumentException::class);
        (new TrustFixSchemaSnapshot())->capture($db, 'different_database');
    }

    public function test_refuses_wrong_connected_database(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('getDriverName')->willReturn('mysql');
        $db->method('getDatabaseName')->willReturn('fixture_database');
        $db->expects($this->once())->method('select')->with('SELECT DATABASE() AS active_schema', [], false)
            ->willReturn([(object) ['active_schema' => 'other_database']]);
        $this->expectException(RuntimeException::class);
        (new TrustFixSchemaSnapshot())->capture($db, 'fixture_database');
    }

    public function test_metadata_only_and_redacted_output(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('getDriverName')->willReturn('mysql');
        $db->method('getDatabaseName')->willReturn('fixture_database');
        $column = [
            'table_name' => 'fixture', 'column_name' => 'status', 'ordinal' => 1,
            'data_type' => 'enum', 'column_type' => "enum('PRIVATE_FIXTURE')",
            'nullable' => 'NO', 'default_value' => 'PRIVATE_FIXTURE', 'column_key' => '',
            'extra' => '', 'character_set' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
        ];
        $db->expects($this->exactly(5))->method('select')
            ->willReturnCallback(function ($sql, $bindings, $useReadPdo) use ($column) {
                $this->assertSame([], $bindings);
                $this->assertFalse($useReadPdo);
                if ($sql === 'SELECT DATABASE() AS active_schema') {
                    return [(object) ['active_schema' => 'fixture_database']];
                }
                $this->assertStringContainsString('INFORMATION_SCHEMA.', $sql);
                $this->assertStringContainsString('DATABASE()', $sql);
                if (str_contains($sql, 'INFORMATION_SCHEMA.TABLES')) {
                    return [(object) ['table_name'=>'fixture', 'table_type'=>'BASE TABLE',
                        'engine'=>'InnoDB', 'collation'=>'utf8mb4_unicode_ci']];
                }
                if (str_contains($sql, 'INFORMATION_SCHEMA.COLUMNS')) {
                    return [(object) $column];
                }
                $this->assertTrue(str_contains($sql, 'INFORMATION_SCHEMA.STATISTICS') ||
                    str_contains($sql, 'INFORMATION_SCHEMA.KEY_COLUMN_USAGE'));
                return [];
            });
        $result = (new TrustFixSchemaSnapshot())->capture($db, 'fixture_database');
        $encoded = json_encode($result, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('PRIVATE_FIXTURE', $encoded);
        $this->assertStringNotContainsString('fixture_database', $encoded);
        $this->assertSame('enum(values redacted)', $result['tables'][0]['columns'][0]['type']);
        $this->assertSame('redacted', $result['tables'][0]['columns'][0]['default_kind']);
    }
}

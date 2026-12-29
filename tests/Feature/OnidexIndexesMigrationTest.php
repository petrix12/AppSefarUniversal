<?php

namespace Tests\Feature;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class OnidexIndexesMigrationTest extends TestCase
{
    public function test_non_mysql_connection_does_not_inspect_or_modify_onidexes(): void
    {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')->twice()->andReturn('sqlite');
        $connection->shouldNotReceive('select');
        $connection->shouldNotReceive('statement');
        DB::shouldReceive('connection')->with('onidex')->andReturn($connection);

        $migration = require database_path('migrations/2026_07_17_180000_add_indexes_to_onidexes_table.php');
        $migration->up();
        $migration->down();
    }

    public function test_mysql_migration_only_adds_missing_indexes(): void
    {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')->once()->andReturn('mysql');
        $connection->shouldReceive('select')->once()->with('SHOW INDEX FROM `onidexes`')->andReturn([
            (object) ['Key_name' => 'PRIMARY'],
            (object) ['Key_name' => 'idx_onidexes_cedula'],
        ]);
        $connection->shouldReceive('statement')->once()->with(
            'ALTER TABLE `onidexes` ADD INDEX `idx_onidexes_apellido1` (`apellido1`), ADD INDEX `idx_onidexes_apellido2` (`apellido2`), ADD INDEX `idx_onidexes_nombre1` (`nombre1`), ADD INDEX `idx_onidexes_nombre2` (`nombre2`), ADD INDEX `idx_onidexes_nacion` (`nacion`), ADD INDEX `idx_onidexes_fec_nac` (`fec_nac`)'
        )->andReturn(true);
        DB::shouldReceive('connection')->with('onidex')->andReturn($connection);

        $migration = require database_path('migrations/2026_07_17_180000_add_indexes_to_onidexes_table.php');
        $migration->up();
    }
}

<?php

namespace Tests\Feature;

use App\Http\Controllers\TransportRecordController;
use App\Models\BrickStockLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TransportStockLogTest extends TestCase
{
    public function test_transport_logs_use_the_operator_even_when_the_worker_has_no_user_account(): void
    {
        config(['database.default' => 'stock_test', 'database.connections.stock_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
        ]]);
        DB::unprepared('
            CREATE TABLE users (id INTEGER PRIMARY KEY);
            CREATE TABLE employees (id INTEGER PRIMARY KEY, deleted_at TEXT);
            CREATE TABLE stock_types (id INTEGER PRIMARY KEY);
            INSERT INTO users VALUES (42);
            INSERT INTO employees (id) VALUES (1);
            INSERT INTO stock_types VALUES (1);
        ');
        (require database_path('migrations/2025_07_14_191120_create_brick_stock_logs_table.php'))->up();
        $this->actingAs(User::findOrFail(42));
        $controller = new class extends TransportRecordController {
            public function recordChanges(): void
            {
                $this->logStockChange(1, 'increase', 200, '2026-12-25', 8);
                $this->createStockLog(1, 1, 'decrease', 200, '2026-12-25', 8, 200, 0);
            }
        };
        $controller->recordChanges();
        $this->assertDatabaseCount('brick_stock_logs', 2);
        foreach (BrickStockLog::all() as $log) {
            $this->assertTrue($log->employee->is(auth()->user()));
            $this->assertEquals(8, $log->reference);
        }
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\MtnMomo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MomoCheckoutTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'checkout_test', 'database.connections.checkout_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => false,
        ], 'momo.environment' => 'mtnrwanda']);
        DB::unprepared('
            CREATE TABLE customers (id INTEGER PRIMARY KEY);
            CREATE TABLE stock_types (id INTEGER PRIMARY KEY, flow_stage INTEGER);
            CREATE TABLE brick_stocks (id INTEGER PRIMARY KEY, stock_type_id INTEGER, quantity INTEGER, updated_at TEXT);
            CREATE TABLE brick_stock_logs (id INTEGER PRIMARY KEY, employee_id, stock_type_id, action, quantity, stock_date, reference, remarks, created_at, updated_at);
            CREATE TABLE sale_logs (id INTEGER PRIMARY KEY, sale_id, action, details, user_id, created_at, updated_at);
            INSERT INTO customers VALUES(1);
            INSERT INTO stock_types VALUES(1,1);
            INSERT INTO brick_stocks VALUES(1,1,20,NULL);
        ');
        foreach (['2025_07_25_125641_create_sales_table', '2025_07_26_094945_create_sale_payments_table', '2026_12_25_000001_create_momo_checkouts'] as $file) {
            (require database_path("migrations/$file.php"))->up();
        }
        $this->withoutMiddleware()->actingAs((new User)->forceFill(['id' => 1]));
    }

    public function test_pesapal_verifies_notifications_and_keeps_test_payments_isolated(): void
    {
        (require database_path('migrations/2026_12_25_000002_create_card_checkouts.php'))->up();
        config(['pesapal.gateway' => 'pesapal', 'pesapal.mode' => 'test',
            'pesapal.test.key' => 'demo', 'pesapal.test.secret' => 'demo',
            'pesapal.ipn_id' => (string) \Illuminate\Support\Str::uuid(),
            'pesapal.ipn_url' => 'https://example.org/payments/pesapal/ipn']);
        $this->post(route('sales.store'), [
            'customer_id' => 1, 'quantity' => 5, 'unit_price' => '30', 'payment_method' => 'card',
        ])->assertRedirect();
        $id = DB::table('card_checkouts')->value('id');
        $url = route('card.process', $id);
        $tracking = (string) \Illuminate\Support\Str::uuid();
        $link = 'https://cybqa.pesapal.com/pesapaliframe/';
        $payment = ['status_code' => 1, 'payment_method' => 'MasterCard', 'merchant_reference' => $id,
            'currency' => 'RWF', 'amount' => 150];
        Http::preventStrayRequests();
        Http::fake([
            '*/Auth/RequestToken' => Http::response(['token' => 'fake']),
            '*/Transactions/SubmitOrderRequest' => Http::response(['order_tracking_id' => $tracking,
                'merchant_reference' => $id, 'redirect_url' => $link]),
            '*/Transactions/GetTransactionStatus*' => Http::sequence()
                ->push(['status_code' => 0])->push($payment)->push($payment),
        ]);
        $this->post($url, ['action' => 'pay', 'email' => 'payer@example.com'])->assertRedirect($link);
        Http::assertSent(fn ($request) => ($request->data()['notification_id'] ?? null) === config('pesapal.ipn_id'));
        $ipn = '/payments/pesapal/ipn?'.http_build_query(['OrderTrackingId' => $tracking,
            'OrderMerchantReference' => $id, 'OrderNotificationType' => 'IPNCHANGE']);
        $this->getJson($ipn)->assertOk();
        $this->assertDatabaseHas('card_checkouts', ['status' => 'pending']);
        $this->getJson($ipn)->assertOk();
        $this->assertDatabaseHas('card_checkouts', ['status' => 'verified']);
        $this->post($url, ['action' => 'verify'])->assertRedirect();
        $this->assertDatabaseHas('card_checkouts', ['status' => 'simulated']);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseHas('brick_stocks', ['quantity' => 20]);
    }

    public function test_card_verification_ignores_browser_status_and_is_idempotent(): void
    {
        (require database_path('migrations/2026_12_25_000002_create_card_checkouts.php'))->up();
        \Illuminate\Support\Facades\URL::forceScheme('https');
        config(['pesapal.gateway' => 'flutterwave']);
        foreach (['test', 'live'] as $mode) {
            config(['flutterwave.mode' => $mode, 'flutterwave.secret' => $mode === 'test' ? 'FLWSECK_TEST-fake' : 'FLWSECK-fake']);
            $this->post(route('sales.store'), [
                'customer_id' => 1, 'quantity' => 5, 'unit_price' => '30', 'payment_method' => 'card',
            ])->assertRedirect();
            $id = DB::table('card_checkouts')->where('mode', $mode)->value('id');
            $url = route('card.process', $id);
            $link = 'https://checkout.flutterwave.com/v3/hosted/pay/example';
            $payment = ['id' => 123, 'tx_ref' => $id, 'amount' => 150, 'currency' => 'RWF',
                'payment_type' => 'card', 'status' => 'successful'];
            \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory());
            \Illuminate\Support\Facades\Http::fakeSequence()
                ->push(['status' => 'success', 'data' => ['link' => $link]])
                ->push(['status' => 'success', 'data' => ['amount' => 1] + $payment])
                ->push(['status' => 'success', 'data' => $payment]);
            $this->post($url, ['action' => 'pay', 'email' => 'payer@example.com'])->assertRedirect($link);
            $this->post($url, ['action' => 'verify', 'status' => 'successful'])->assertRedirect();
            $this->assertDatabaseCount('sales', 0);
            $this->post($url, ['action' => 'verify'])->assertRedirect();
            $this->post($url, ['action' => 'verify'])->assertRedirect();
            $this->assertDatabaseCount('sales', $mode === 'test' ? 0 : 1);
            $this->assertDatabaseHas('card_checkouts', ['id' => $id, 'transaction_id' => $mode.'-123']);
            $this->assertDatabaseHas('brick_stocks', ['quantity' => $mode === 'test' ? 20 : 15]);
        }
        $this->assertDatabaseCount('sale_payments', 1);
    }

    public function test_sale_is_recorded_once_after_confirmation(): void
    {
        $this->mock(MtnMomo::class, function ($mock) {
            $mock->shouldReceive('ready')->andReturnTrue();
            $mock->shouldReceive('collect')->once()->andReturnTrue();
            $mock->shouldReceive('status')->twice()->andReturn(null, ['status' => 'confirmed', 'transaction_id' => 'tx1']);
        });
        $this->post(route('sales.store'), [
            'customer_id' => 1, 'quantity' => 5, 'unit_price' => '30', 'payment_method' => 'mobile',
        ])->assertRedirect();
        $id = DB::table('momo_checkouts')->value('id');
        $url = route('momo.process', $id);
        $this->post($url, ['phone' => '0781234567'])->assertRedirect();
        $this->post($url)->assertRedirect();
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseHas('brick_stocks', ['quantity' => 20]);
        $this->post($url)->assertRedirect();
        $this->post($url)->assertRedirect();
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseHas('sale_payments', ['reference' => 'tx1', 'amount' => 150]);
        $this->assertDatabaseHas('brick_stocks', ['quantity' => 15]);
        $this->get($url)->assertRedirect(route('sales.receipt', 1));
    }
}


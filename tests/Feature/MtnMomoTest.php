<?php

namespace Tests\Feature;

use App\Services\MtnMomo;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MtnMomoTest extends TestCase
{
    public function test_collection_requires_verified_payment_and_isolates_sandbox(): void
    {
        Http::preventStrayRequests();
        foreach (['sandbox' => 'EUR', 'mtnrwanda' => 'RWF'] as $environment => $currency) {
            config(['momo.user' => 'test', 'momo.key' => 'secret', 'momo.subscription' => 'sub', 'momo.environment' => $environment]);
            $api = new MtnMomo();
            $order = (object) ['environment' => $environment, 'id' => 'ref', 'phone' => '250781234567', 'amount' => 100];
            $payment = [
                'status' => 'SUCCESSFUL', 'externalId' => 'ref', 'amount' => '100.00', 'currency' => $currency,
                'payer' => ['partyId' => $order->phone], 'financialTransactionId' => '123',
            ];
            $host = $environment === 'sandbox' ? 'sandbox.momodeveloper.mtn.com' : 'proxy.momoapi.mtn.com';
            Http::fake([
                $host.'/collection/token/' => Http::response(['access_token' => 'token']),
                $host.'/collection/v1_0/requesttopay' => Http::response([], 202),
                $host.'/collection/v1_0/requesttopay/ref' => Http::sequence()
                    ->push(['status' => 'PENDING'])->push(['status' => 'FAILED'])
                    ->push($payment)->push(['amount' => '99'] + $payment),
            ]);
            $this->assertTrue($api->ready($order));
            $this->assertTrue($api->collect($order, $order->phone));
            Http::assertSent(fn ($request) => $request->hasHeader('X-Reference-Id', 'ref')
                && $request->hasHeader('X-Target-Environment', $environment) && $request['currency'] === $currency);
            $this->assertNull($api->status($order));
            $this->assertSame('failed', $api->status($order)['status']);
            $this->assertSame($environment === 'sandbox' ? 'simulated' : 'confirmed', $api->status($order)['status']);
            try {
                $api->status($order);
                $this->fail('Accepted incorrect payment amount');
            } catch (\RuntimeException $exception) {
                $this->assertSame('MTN payment mismatch', $exception->getMessage());
            }
        }
    }
}

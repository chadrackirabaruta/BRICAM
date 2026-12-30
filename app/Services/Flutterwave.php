<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class Flutterwave
{
    public function ready(object $order): bool
    {
        $key = (string) config('flutterwave.secret');
        return $order->mode === config('flutterwave.mode') && match ($order->mode) {
            'test' => str_starts_with($key, 'FLWSECK_TEST-'),
            'live' => str_starts_with($key, 'FLWSECK-') && request()->secure(),
            default => false,
        };
    }

    private function client()
    {
        return Http::baseUrl('https://api.flutterwave.com/v3/')
            ->acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(20)
            ->withToken(config('flutterwave.secret'));
    }

    public function checkout(object $order, string $email): string
    {
        $response = $this->client()->post('payments', [
            'tx_ref' => $order->id,
            'amount' => (int) $order->amount,
            'currency' => 'RWF',
            'payment_options' => 'card',
            'redirect_url' => route('card.show', $order->id),
            'customer' => ['email' => $email],
            'customizations' => ['title' => 'BRICAM brick sale'],
        ]);
        $link = $response->json('data.link');
        if (!$response->successful() || $response->json('status') !== 'success'
            || !is_string($link) || !str_starts_with($link, 'https://checkout.flutterwave.com/')) {
            throw new RuntimeException('Invalid checkout link');
        }
        return $link;
    }

    public function verifiedTransaction(object $order): ?string
    {
        $response = $this->client()->get('transactions/verify_by_reference', ['tx_ref' => $order->id]);
        $data = $response->json('data');
        if (!$response->successful() || $response->json('status') !== 'success'
            || ($data['status'] ?? null) !== 'successful') {
            return null;
        }
        if (($data['tx_ref'] ?? null) !== $order->id || ($data['currency'] ?? null) !== 'RWF'
            || ($data['payment_type'] ?? null) !== 'card' || empty($data['id'])
            || !preg_match('/^'.(int) $order->amount.'(?:\.0+)?$/D', (string) ($data['amount'] ?? ''))) {
            throw new RuntimeException('Payment does not match this checkout');
        }
        return $order->mode.'-'.$data['id'];
    }
}

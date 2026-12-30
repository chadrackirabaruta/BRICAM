<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class Pesapal
{
    public function ready(object $order): bool
    {
        $mode = config('pesapal.mode');
        return in_array($mode, ['test', 'live'], true) && $order->mode === 'pesapal-'.$mode
            && config("pesapal.$mode.key") && config("pesapal.$mode.secret")
            && ($order->status !== 'draft' || str_starts_with((string) config('pesapal.ipn_url'), 'https://'))
            && ($mode === 'test' || request()->secure());
    }

    private function client()
    {
        $mode = config('pesapal.mode');
        $base = match ($mode) {
            'test' => 'https://cybqa.pesapal.com/pesapalv3/api/',
            'live' => 'https://pay.pesapal.com/v3/api/',
        };
        $http = Http::baseUrl($base)->acceptJson()->withoutRedirecting()->connectTimeout(6)->timeout(20);
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
            $http->withOptions(['curl' => [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA]]);
        }
        $token = (clone $http)->post('Auth/RequestToken', [
            'consumer_key' => config("pesapal.$mode.key"),
            'consumer_secret' => config("pesapal.$mode.secret"),
        ])->throw()->json('token');
        if (!$token) {
            throw new RuntimeException('Pesapal authentication failed');
        }
        return $http->withToken($token);
    }

    public function checkout(object $order, string $email): array
    {
        $client = $this->client();
        $url = config('pesapal.ipn_url');
        $mode = config('pesapal.mode');
        $key = 'pesapal-ipn-'.hash('sha256', $mode.config("pesapal.$mode.key").$url);
        $ipn = config('pesapal.ipn_id') ?: Cache::rememberForever($key, function () use ($client, $url) {
            $id = $client->post('URLSetup/RegisterIPN', [
                'url' => $url, 'ipn_notification_type' => 'GET',
            ])->throw()->json('ipn_id');
            if (!Str::isUuid($id)) {
                throw new RuntimeException('IPN registration failed');
            }
            return $id;
        });
        if (!Str::isUuid($ipn)) {
            throw new RuntimeException('Invalid Pesapal notification ID');
        }
        $data = $client->post('Transactions/SubmitOrderRequest', [
            'id' => $order->id, 'amount' => (int) $order->amount, 'currency' => 'RWF',
            'description' => 'BRICAM brick sale', 'notification_id' => $ipn,
            'callback_url' => route('card.show', $order->id),
            'billing_address' => ['email_address' => $email, 'country_code' => 'RW'],
        ])->throw()->json();
        $host = $mode === 'test' ? 'cybqa.pesapal.com' : 'pay.pesapal.com';
        if (($data['merchant_reference'] ?? '') !== $order->id
            || !Str::isUuid($data['order_tracking_id'] ?? '')
            || !str_starts_with($data['redirect_url'] ?? '', "https://$host/")) {
            throw new RuntimeException('Invalid Pesapal order');
        }
        return ['link' => $data['redirect_url'], 'transaction_id' => $data['order_tracking_id']];
    }

    public function verifiedTransaction(object $order): ?string
    {
        $data = $this->client()->get('Transactions/GetTransactionStatus', [
            'orderTrackingId' => $order->transaction_id,
        ])->throw()->json();
        if ((string) ($data['status_code'] ?? '') !== '1') {
            return null;
        }
        if (($data['merchant_reference'] ?? '') !== $order->id || ($data['currency'] ?? '') !== 'RWF'
            || !in_array(strtolower(str_replace(' ', '', $data['payment_method'] ?? '')), ['visa', 'mastercard'], true)
            || !preg_match('/^'.(int) $order->amount.'(?:\.0+)?$/D', (string) ($data['amount'] ?? ''))) {
            throw new RuntimeException('Payment mismatch');
        }
        return $order->transaction_id;
    }
}

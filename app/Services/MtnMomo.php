<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class MtnMomo
{
    public function ready(object $order): bool
    {
        return in_array($order->environment, ['sandbox', 'mtnrwanda'], true)
            && config('momo.environment') === $order->environment
            && config('momo.user') && config('momo.key') && config('momo.subscription');
    }

    private function client(object $order)
    {
        $host = $order->environment === 'sandbox'
            ? 'https://sandbox.momodeveloper.mtn.com'
            : 'https://proxy.momoapi.mtn.com';
        $client = Http::baseUrl($host.'/collection')->withoutRedirecting()->connectTimeout(5)->timeout(15)
            ->withHeaders(['Ocp-Apim-Subscription-Key' => config('momo.subscription')]);
        $token = (clone $client)->withBasicAuth(config('momo.user'), config('momo.key'))
            ->withBody('', 'application/json')->post('token/')->throw()->json('access_token');
        if (!$token) {
            throw new RuntimeException('MTN authentication failed');
        }

        return $client->withToken($token)->withHeaders(['X-Target-Environment' => $order->environment]);
    }

    public function collect(object $order, string $phone): bool
    {
        try {
            $client = $this->client($order);
        } catch (\Throwable) {
            // No collection request was sent if authentication failed.
            return false;
        }
        $response = $client->withHeaders(['X-Reference-Id' => $order->id])
            ->post('v1_0/requesttopay', [
                'amount' => (string) $order->amount,
                'currency' => $order->environment === 'sandbox' ? 'EUR' : 'RWF',
                'externalId' => $order->id,
                'payer' => ['partyIdType' => 'MSISDN', 'partyId' => $phone],
                'payerMessage' => 'BRICAM brick sale',
                'payeeNote' => 'BRICAM brick sale',
            ]);
        if (in_array($response->status(), [400, 401, 403, 422])) {
            return false;
        }
        if ($response->status() !== 202) {
            throw new RuntimeException('Unconfirmed request');
        }
        return true;
    }

    public function status(object $order): ?array
    {
        $data = $this->client($order)->get('v1_0/requesttopay/'.$order->id)->throw()->json();
        if (($data['status'] ?? '') === 'FAILED') {
            return ['status' => 'failed'];
        }
        if (($data['status'] ?? '') !== 'SUCCESSFUL') {
            return null;
        }
        $test = $order->environment === 'sandbox';
        if (($data['externalId'] ?? null) !== $order->id
            || ($data['currency'] ?? null) !== ($test ? 'EUR' : 'RWF')
            || !preg_match('/^'.$order->amount.'(?:\.0+)?$/D', $data['amount'] ?? '')
            || ($data['payer']['partyId'] ?? null) !== $order->phone
            || empty($data['financialTransactionId'])) {
            throw new RuntimeException('MTN payment mismatch');
        }

        return [
            'status' => $test ? 'simulated' : 'confirmed',
            'transaction_id' => ($test ? 'test-' : '').$data['financialTransactionId'],
        ];
    }
}

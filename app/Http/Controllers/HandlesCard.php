<?php

namespace App\Http\Controllers;

use App\Models\BrickStock;
use App\Models\Customer;
use App\Models\StockType;
use App\Services\Flutterwave;
use App\Services\Pesapal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait HandlesCard
{
    private function startCard(array $data, StockType $type)
    {
        $amount = $data['quantity'] * $data['unit_price'];
        if (!preg_match('/^\d+(?:\.0{1,2})?$/D', $data['unit_price']) || $amount < 1 || $amount > 99999999) {
            throw ValidationException::withMessages(['unit_price' => 'Enter a positive whole RWF price and a total below 100 million RWF.']);
        }
        $id = (string) Str::uuid();
        DB::table('card_checkouts')->insert([
            'id' => $id, 'user_id' => auth()->id(), 'stock_type_id' => $type->id,
            'details' => json_encode($data, JSON_THROW_ON_ERROR), 'amount' => $amount,
            'mode' => config('pesapal.gateway') === 'flutterwave'
                ? config('flutterwave.mode') : 'pesapal-'.config('pesapal.mode'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return redirect()->route('card.show', $id);
    }

    private function cardQuery(string $id)
    {
        return DB::table('card_checkouts')->where('id', $id)->where('user_id', auth()->id());
    }

    private function cardGateway(object $order): Flutterwave|Pesapal
    {
        return app(str_starts_with($order->mode, 'pesapal-') ? Pesapal::class : Flutterwave::class);
    }

    public function pesapalNotification(Request $request, Pesapal $gateway)
    {
        $input = $request->validate([
            'OrderMerchantReference' => 'required|uuid',
            'OrderTrackingId' => 'required|uuid',
            'OrderNotificationType' => 'required|string|max:64',
        ]);
        $order = DB::table('card_checkouts')->where('id', $input['OrderMerchantReference'])
            ->where('transaction_id', $input['OrderTrackingId'])->firstOrFail();
        abort_unless($gateway->ready($order), 409);
        if ($order->status === 'pending' && $gateway->verifiedTransaction($order)) {
            // Only the authenticated cashier can finish a sale.
            DB::table('card_checkouts')->where('id', $order->id)->where('status', 'pending')
                ->update(['status' => 'verified', 'link' => null, 'updated_at' => now()]);
        }
        return response()->json([
            'orderNotificationType' => $input['OrderNotificationType'],
            'orderTrackingId' => $order->transaction_id,
            'orderMerchantReference' => $order->id, 'status' => 200,
        ]);
    }

    public function card(string $id)
    {
        $order = $this->cardQuery($id)->firstOrFail();
        if ($order->sale_id) {
            return redirect()->route('sales.receipt', $order->sale_id);
        }
        $details = json_decode($order->details, true);
        $customer = Customer::findOrFail($details['customer_id']);
        $ready = $this->cardGateway($order)->ready($order);
        return view('Sales.card', compact('order', 'details', 'customer', 'ready'));
    }

    public function processCard(Request $request, string $id)
    {
        $order = $this->cardQuery($id)->firstOrFail();
        $gateway = $this->cardGateway($order);
        $back = redirect()->route('card.show', $id);
        if (!$gateway->ready($order) || $order->sale_id || $order->status === 'simulated') {
            return $back;
        }
        $details = json_decode($order->details, true);
        if ($request->input('action') === 'pay' && $order->status === 'draft') {
            $request->validate(['email' => 'required|email|max:254']);
            if (!BrickStock::where('stock_type_id', $order->stock_type_id)->where('quantity', '>=', $details['quantity'])->exists()) {
                return $back->withErrors(['quantity' => 'Insufficient stock. No payment requested.']);
            }
            if (!$this->cardQuery($id)->where('status', 'draft')->update(['status' => 'creating', 'updated_at' => now()])) {
                return $back;
            }
            try {
                $checkout = $gateway->checkout($order, $request->input('email'));
                $fields = is_array($checkout) ? $checkout : ['link' => $checkout];
            } catch (\Throwable) {
                $this->cardQuery($id)->update(['status' => 'draft']);
                return $back->withErrors(['payment' => 'Could not open checkout. Check gateway credentials and notification URL.']);
            }
            $this->cardQuery($id)->update($fields + ['status' => 'pending', 'updated_at' => now()]);
            return redirect()->away($fields['link']);
        }
        if ($request->input('action') !== 'verify' || !in_array($order->status, ['pending', 'verified'])) {
            return $back;
        }

        // Ignore the browser's status and transaction ID. Verify our own reference.
        try {
            $transaction = $gateway->verifiedTransaction($order);
        } catch (\Throwable) {
            return $back->withErrors(['payment' => 'Verification error. Check this reference with the provider before charging again.']);
        }
        if (!$transaction) {
            return $back->withErrors(['payment' => 'Payment unconfirmed. If you paid, check again before retrying checkout.']);
        }
        try {
            DB::transaction(function () use ($id, $transaction, $details) {
                $order = $this->cardQuery($id)->lockForUpdate()->firstOrFail();
                if (!in_array($order->status, ['pending', 'verified'])) {
                    return;
                }
                $changes = ['transaction_id' => $transaction, 'link' => null, 'updated_at' => now()];
                if (!in_array($order->mode, ['live', 'pesapal-live'], true)) {
                    $this->cardQuery($id)->update($changes + ['status' => 'simulated']);
                    return;
                }
                $type = StockType::findOrFail($order->stock_type_id);
                $this->checkStockAvailability($type, $details['quantity']);
                $sale = $this->createSaleRecord($details, $type);
                $this->updateStock($type, $details['quantity'], $sale->id, $order->user_id);
                DB::table('sale_payments')->insert([
                    'sale_id' => $sale->id, 'recorded_by' => $order->user_id,
                    'amount' => $order->amount, 'payment_method' => 'card',
                    'payment_date' => now(), 'reference' => $transaction,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $this->cardQuery($id)->update($changes + ['status' => 'completed', 'sale_id' => $sale->id]);
            });
        } catch (\Throwable $e) {
            report($e);
            return $back->withErrors(['payment' => 'Payment verified but recording failed. Check inventory and reconcile the reference. Do not charge again.']);
        }
        return $back;
    }
}

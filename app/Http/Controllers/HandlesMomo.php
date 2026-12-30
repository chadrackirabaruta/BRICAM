<?php

namespace App\Http\Controllers;

use App\Models\BrickStock;
use App\Models\Customer;
use App\Models\StockType;
use App\Services\MtnMomo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait HandlesMomo
{
    private function startMomo(array $data, StockType $type)
    {
        $amount = $data['quantity'] * $data['unit_price'];
        if (!preg_match('/^\d+(?:\.0{1,2})?$/', $data['unit_price']) || $amount < 1 || $amount > 99999999) {
            throw ValidationException::withMessages(['unit_price' => 'Use a positive whole RWF unit price and a total below 100 million RWF.']);
        }

        $id = (string) Str::uuid();
        DB::table('momo_checkouts')->insert([
            'id' => $id, 'user_id' => auth()->id(), 'stock_type_id' => $type->id,
            'details' => json_encode($data, JSON_THROW_ON_ERROR), 'amount' => $amount,
            'environment' => config('momo.environment'), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return redirect()->route('momo.show', $id);
    }

    private function checkoutQuery(string $id)
    {
        return DB::table('momo_checkouts')->where('id', $id)->where('user_id', auth()->id());
    }

    public function momo(string $id, MtnMomo $api)
    {
        $order = $this->checkoutQuery($id)->firstOrFail();
        if ($order->sale_id) {
            return redirect()->route('sales.receipt', $order->sale_id);
        }
        $details = json_decode($order->details, true);
        $customer = Customer::findOrFail($details['customer_id']);
        $ready = $api->ready($order);

        return view('Sales.momo', compact('order', 'details', 'customer', 'ready'));
    }

    public function processMomo(Request $request, string $id, MtnMomo $api)
    {
        $order = $this->checkoutQuery($id)->firstOrFail();
        $return = redirect()->route('momo.show', $id);
        if (!$api->ready($order) || !in_array($order->status, ['draft', 'pending', 'confirmed'])) {
            return $return;
        }

        $details = json_decode($order->details, true);
        if ($order->status === 'draft') {
            $pattern = $order->environment === 'sandbox' ? '/^\d{8,15}$/' : '/^(?:0|\+?250)7\d{8}$/';
            $request->validate(['phone' => ['required', 'string', 'regex:'.$pattern]]);
            $phone = $order->environment === 'sandbox' ? $request->phone : '250'.substr($request->phone, -9);
            if (!BrickStock::where('stock_type_id', $order->stock_type_id)->where('quantity', '>=', $details['quantity'])->exists()) {
                return $return->withErrors(['quantity' => 'Insufficient stock. No payment requested.']);
            }

            // Claim before sending. A timeout could mean MTN already accepted the request.
            if (!$this->checkoutQuery($id)->where('status', 'draft')->update([
                'phone' => $phone, 'status' => 'pending', 'updated_at' => now(),
            ])) {
                return $return;
            }
            try {
                $accepted = $api->collect($order, $phone);
                if (!$accepted) {
                    $this->checkoutQuery($id)->where('status', 'pending')->update(['status' => 'failed']);
                }
            } catch (\Throwable) {
                return $return->withErrors(['payment' => 'Request unconfirmed. Check status before taking another payment.']);
            }
            return $return;
        }

        if ($order->status === 'pending') {
            try {
                $result = $api->status($order);
            } catch (\Throwable) {
                return $return->withErrors(['payment' => 'Unable to verify payment. Retry the status check or reconcile the reference with MTN.']);
            }
            if ($result === null) {
                return $return;
            }
            $this->checkoutQuery($id)->where('status', 'pending')->update($result + ['updated_at' => now()]);
        }

        try {
            DB::transaction(function () use ($id, $details) {
                $order = $this->checkoutQuery($id)->lockForUpdate()->firstOrFail();
                if ($order->status !== 'confirmed' || $order->environment !== 'mtnrwanda') {
                    return;
                }
                $type = StockType::findOrFail($order->stock_type_id);
                $this->checkStockAvailability($type, $details['quantity']);
                $sale = $this->createSaleRecord($details, $type);
                $this->updateStock($type, $details['quantity'], $sale->id, $order->user_id);
                DB::table('sale_payments')->insert([
                    'sale_id' => $sale->id, 'amount' => $order->amount, 'payment_method' => 'mobile',
                    'payment_date' => now(), 'reference' => $order->transaction_id,
                    'recorded_by' => $order->user_id, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $this->checkoutQuery($id)->update(['status' => 'completed', 'sale_id' => $sale->id, 'updated_at' => now()]);
            });
        } catch (\Throwable $e) {
            report($e);
            return $return->withErrors(['payment' => 'Payment received. Check inventory and retry saving the sale. Do not charge again.']);
        }

        return $return;
    }
}

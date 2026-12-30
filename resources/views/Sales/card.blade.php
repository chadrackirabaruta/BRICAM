@include('theme.head')
@include('theme.header')
@include('theme.sidebar')
<main id="main" class="main">
    <section class="mx-auto py-4" style="max-width:560px">
        <div class="card shadow-sm overflow-hidden">
            <div class="bg-primary text-white px-4 py-3">
                <h1 class="h4 mb-0"><i class="bi bi-credit-card me-2"></i> Visa / Mastercard</h1>
            </div>
            <div class="card-body p-4">
                <span class="text-muted">Amount due</span>
                <div class="fs-2 fw-bold">{{ number_format($order->amount) }} RWF</div>
                <p>{{ $customer->name }} · {{ number_format($details['quantity']) }} bricks × {{ number_format($details['unit_price']) }} RWF</p>
                @php($provider = str_starts_with($order->mode, 'pesapal-') ? 'Pesapal' : 'Flutterwave')
                @if(str_ends_with($order->mode, 'test'))
                    <div class="alert alert-info">Test mode. Use {{ $provider }} test cards only. No sale or stock changes.</div>
                @endif
                @if($errors->any())
                    <div class="alert alert-danger">{{ $errors->first() }}</div>
                @endif
                @if($order->status === 'simulated')
                    <div class="alert alert-success">Test card payment verified. Reference {{ $order->transaction_id }}</div>
                @elseif(!$ready)
                    <p class="alert alert-warning">
                        @if($provider === 'Pesapal')
                            Configure the Pesapal credentials and a public HTTPS notification URL ending in /payments/pesapal/ipn.
                        @else
                            Configure the Flutterwave secret key.
                        @endif
                        Live checkout requires HTTPS.
                    </p>
                @elseif($order->status === 'draft')
                    <form method="POST" action="{{ route('card.process', $order->id) }}">
                        @csrf
                        <label for="email" class="form-label fw-bold">Customer email</label>
                        <input type="email" class="form-control" id="email" name="email" value="{{ old('email', $customer->email) }}" required>
                        <p class="form-text">Choose Visa or Mastercard on {{ $provider }}. Other payment methods cannot complete this sale.</p>
                        <button class="btn btn-primary w-100" name="action" value="pay">Continue to {{ $provider }}</button>
                    </form>
                @elseif(in_array($order->status, ['pending', 'verified']))
                    <p>Check the payment before issuing a receipt. Keep this page link until verification is complete.</p>
                    <form method="POST" action="{{ route('card.process', $order->id) }}">
                        @csrf
                        <button class="btn btn-primary w-100" name="action" value="verify">Verify payment</button>
                    </form>
                    @if($order->link && !$errors->any() && !request()->hasAny(['status', 'OrderTrackingId']))
                        <a class="btn btn-link mt-2" href="{{ $order->link }}">Resume unpaid checkout</a>
                    @endif
                @else
                    <p>Preparing checkout. Refresh this page in a moment.</p>
                @endif
                <p class="text-muted small text-break mt-4">Reference {{ $order->id }}</p>
                @if(in_array($order->status, ['draft', 'simulated']))
                    <a href="{{ route('sales.create') }}">Back to new sale</a>
                @endif
            </div>
        </div>
    </section>
</main>
@include('theme.footer')

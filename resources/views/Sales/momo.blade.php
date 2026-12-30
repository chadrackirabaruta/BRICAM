@include('theme.head')
@include('theme.header')
@include('theme.sidebar')
<main id="main" class="main">
    <section class="mx-auto py-4" style="max-width:560px">
        <div class="card overflow-hidden shadow-sm">
            <div class="px-4 py-3 bg-warning text-dark">
                <h1 class="h4 mb-0 fw-bold"><i class="bi bi-phone"></i> MTN Mobile Money</h1>
            </div>
            <div class="card-body p-4">
                <div class="text-muted">Amount due</div>
                <div class="fs-2 fw-bold text-dark">{{ number_format($order->amount) }} RWF</div>
                <p>{{ $customer->name }} · {{ number_format($details['quantity']) }} bricks × {{ number_format($details['unit_price']) }} RWF</p>
                @if($order->environment === 'sandbox')
                    <div class="alert alert-info">Sandbox only. MTN simulates {{ number_format($order->amount) }} EUR. No money, sale or stock changes.</div>
                @endif
                @if($errors->any())
                    <div class="alert alert-danger">{{ $errors->first() }}</div>
                @endif
                @if($order->status === 'failed')
                    <p class="alert alert-danger">Payment failed. No sale recorded.</p>
                @elseif($order->status === 'simulated')
                    <p class="alert alert-success">Sandbox payment verified.</p>
                @else
                    @unless($ready)
                        <p class="alert alert-warning">MTN Collections is not configured for this checkout. Contact your administrator.</p>
                    @endunless
                    <form method="POST" action="{{ route('momo.process', $order->id) }}">
                        @csrf
                        @if($order->status === 'draft')
                            <label class="form-label fw-bold" for="phone">MTN wallet number</label>
                            <input class="form-control form-control-lg" id="phone" type="tel" name="phone" required
                                value="{{ old('phone', $order->environment === 'sandbox' ? '' : $customer->phone) }}"
                                placeholder="{{ $order->environment === 'sandbox' ? 'Sandbox test number' : '0781234567' }}">
                            <p class="form-text">The customer approves the request on their phone. Never enter a PIN here.</p>
                        @elseif($order->status === 'pending')
                            <p>Awaiting confirmation for <strong>{{ $order->phone }}</strong>. After approval, check the status here. Save this page link if you need to return later.</p>
                        @else
                            <p>Payment verified. Finish recording the sale without requesting another payment.</p>
                        @endif
                        <button class="btn btn-primary w-100 py-2" @disabled(!$ready)>
                            {{ match ($order->status) { 'draft' => 'Request payment', 'pending' => 'Check payment status', default => 'Finish sale' } }}
                        </button>
                    </form>
                @endif
                <div class="small text-muted text-break mt-4">Reference {{ $order->id }}</div>
                @if($order->transaction_id)
                    <div class="small text-muted">MTN transaction {{ $order->transaction_id }}</div>
                @endif
                @if(in_array($order->status, ['draft', 'failed', 'simulated']))
                    <a class="d-inline-block mt-3" href="{{ route('sales.create') }}">Back to new sale</a>
                @endif
            </div>
        </div>
    </section>
</main>
@include('theme.footer')

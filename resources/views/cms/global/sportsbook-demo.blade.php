@extends('cms.global.index')

@section('pageContent')
<section class="globalSurfacePage">
    <div class="container py-4">
        <header class="mb-4">
            <h1>Sportsbook <small class="badge bg-primary">Synthetic fixtures</small></h1>
            <p>These fixtures use published local test odds. Bets use your account balance and stay pending unless an operator rejects or cancels them.</p>
            <nav aria-label="Sportsbook">
                @if($user)
                    <a href="{{ route('cms.front.sportsbook.history') }}">My sportsbook bets</a>
                    <a href="{{ route('cms.wallet.index') }}">Wallet</a>
                @endif
            </nav>
        </header>
        @if($balance !== null)
            <p>Available balance <strong data-sportsbook-balance>{{ $balance }}</strong> {{ $currency }}</p>
        @endif
        @if($ready)
            @if($errors->any())
                <p role="alert">{{ $errors->first() }}</p>
            @endif
            <form action="{{ route('cms.api.betting.acceptances.store') }}" method="post" data-sportsbook-demo-form>
                @csrf
                <input type="hidden" name="request_key" value="{{ $requestKey }}">
                <input type="hidden" name="currency" value="{{ $currency }}">
        @elseif($user)
            <p role="status">{{ $unavailable }}</p>
        @else
            <p>Sign in to place a bet. You can preview the fixtures as a guest.</p>
        @endif
        <div class="row g-3">
            @foreach($events as $event)
                <article class="col-12 col-lg-4" data-demo-event="{{ $event['event_id'] }}">
                    <div class="p-3 border rounded">
                        <p>{{ $event['sport_label'] }} · {{ $event['league_label'] }} · Pre-match</p>
                        <h2 class="h5">{{ $event['canonical_name'] }}</h2>
                        <time datetime="{{ $event['starts_at'] }}">{{ \Illuminate\Support\Carbon::parse($event['starts_at'])->utc()->format('d M H:i') }} UTC</time>
                        @foreach($event['quote']['markets'] as $market)
                            <fieldset class="mt-3">
                                <legend class="h6">{{ $market['display_name'] }}</legend>
                                @foreach($market['selections'] as $selection)
                                    @if($ready)
                                        <label class="d-flex align-items-start gap-2 py-1">
                                            <input class="mt-1" type="radio" name="fixture_selection" required
                                                value="{{ $quoteSource->token($user, $event, $market, $selection) }}"
                                                data-demo-price="{{ $selection['decimal_price'] }}">
                                            <span>{{ $selection['display_name'] }} <strong>{{ $selection['decimal_price'] }}</strong></span>
                                        </label>
                                    @else
                                        <div>{{ $selection['display_name'] }} <strong>{{ $selection['decimal_price'] }}</strong></div>
                                    @endif
                                @endforeach
                            </fieldset>
                        @endforeach
                    </div>
                </article>
            @endforeach
        </div>
        @if($ready)
            <fieldset class="mt-4">
                <legend class="h5">Single bet</legend>
                <label for="sportsbook-demo-stake">Stake ({{ $currency }})</label>
                <input id="sportsbook-demo-stake" class="form-control mb-2" type="number" name="stake_amount" required inputmode="decimal"
                    min="0.01" step="0.01" value="{{ old('stake_amount') }}">
                <p>Potential total return <output data-demo-return aria-live="polite">—</output></p>
                <button class="btn btn-primary" type="submit">Place bet</button>
            </fieldset>
            </form>
            <script src="{{ asset('assets/cms/js/sportsbook-demo.js') }}" defer></script>
        @endif
    </div>
</section>
@endsection

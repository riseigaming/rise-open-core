@extends('cms.global.index')
@push('head')<link rel="stylesheet" href="{{ asset('cms-assets/themes/global/catalog.css') }}">@endpush
@section('pageContent')
<section class="globalSurfacePage catalogPage"><div class="container py-4">

@include('cms.global.partials.journey.breadcrumb',['crumbs'=>[__('journey.catalog')=>route('cms.games.index',$filters),$game->name=>null]])
<a data-catalog-return href="{{ route('cms.games.index',$filters) }}">{{ __('journey.back') }}</a><article class="catalogDetail" data-game-id="{{ $game->id }}"><img src="{{ (\App\Support\CmsThemeResolver::activePhysicalNamespace() === 'emerald' ? \App\Support\EmeraldGameCover::url($game) : null) ?? $game->imageUrl() }}" alt=""><div><small><a href="{{ route('cms.games.index',['provider'=>$game->provider_id]) }}">{{ $game->provider->name }}</a> · <a href="{{ route('cms.games.index',['type'=>$game->game_type]) }}">{{ __('journey.types.'.$game->game_type) }}</a></small><h1>{{ $game->name }}</h1><p>{{ $game->description }}</p>@unless(isset($emeraldWalletStatus) && in_array($game->launchState(), ['demo', 'available'], true))
<p role="status">{{ __($game->launchState() === 'demo' ? 'catalog.guest_preview' : 'catalog.'.$game->launchState()) }}</p>
@endunless
@if($game->launchState()==='chess')
<a class="globalPrimaryAction" data-launch-chess href="{{ route('cms.front.providers.chess') }}">{{ auth('cms')->check() ? 'ChessBet · canonical wallet' : 'ChessBet · guest' }}</a>
<a href="{{ route('cms.wallet.index') }}">Wallet / transactions</a>
@elseif($game->launchState()==='external')
@if(app(\App\Services\ExternalGames\ExternalGameDemoService::class)->available($game))<form method="post" action="{{ route('cms.games.launch',$game->slug) }}">@csrf<input type="hidden" name="playType" value="demo"><button data-launch-demo>Demo</button></form>@else<p>Demo unavailable for this game.</p>@endif
@php($externalCapability=app(\App\Services\ExternalGames\ExternalGameDiscoveryReadService::class)->realCapability($game,auth('cms')->user()))
@if($externalCapability['available'])<form method="post" action="{{ route('cms.games.launch',$game->slug) }}">@csrf<input type="hidden" name="playType" value="real"><button data-launch-real>Real wallet</button></form>@else<p role="status">{{ $externalCapability['reason'] }}</p>@endif
@elseif(in_array($game->launchState(),['demo','available']))
@if(!isset($emeraldWalletStatus) && app(\App\Services\InternalGames\InternalGameDemoModeService::class)->isInternalDemoSupported($game))
    <form method="post" action="{{ route('cms.games.launch',$game->slug) }}">@csrf<input type="hidden" name="playType" value="demo"><button class="globalPrimaryAction" data-launch-demo>{{ __('catalog.' . (auth('cms')->check() ? 'demo_wallet' : 'guest_preview')) }}</button></form>
@endif
@if(isset($emeraldWalletStatus))
    <div class="emeraldGameWallet" data-game-wallet-state="{{ $emeraldWalletStatus->state }}">
        <div>
            <strong>{{ __('emerald.wallet_states.'.$emeraldWalletStatus->state) }}</strong>
            @if($emeraldWalletStatus->balance !== null)<span dir="ltr">{{ $emeraldWalletStatus->balance }}</span>@endif
        </div>
        @if(auth('cms')->user()->role !== 'customer')
            <small>{{ __('emerald.game_wallet.member_only') }}</small>
        @elseif($emeraldWalletStatus->state !== 'available')
            <small>{{ __('emerald.game_wallet.'.$emeraldWalletStatus->state) }}</small>
        @endif
        <a href="{{ route('cms.wallet.index') }}">{{ __('emerald.open_wallet') }}</a>
    </div>
    @if(auth('cms')->user()->role === 'customer' && in_array($emeraldWalletStatus->state, ['available', 'empty'], true))
        <form method="post" action="{{ route('cms.games.launch',$game->slug) }}">@csrf<input type="hidden" name="playType" value="real"><button class="globalPrimaryAction" data-launch-real>{{ __('emerald.open_game') }}</button></form>
    @endif
@elseif(auth('cms')->check())
    <form method="post" action="{{ route('cms.games.launch',$game->slug) }}">@csrf<input type="hidden" name="playType" value="real"><button class="globalPrimaryAction" data-launch-real>Real wallet · local synthetic funds</button></form>
    <a href="{{ route('cms.wallet.index') }}">Wallet / transactions</a>
@endif
@else<form method="post" action="{{ route('cms.games.launch',$game->slug) }}">@csrf<button class="globalPrimaryAction">{{ __('catalog.launch') }}</button></form>@endif</div></article><nav class="journeyRelated"><a href="{{ route('cms.front.learnGuide','catalog-discovery') }}">{{ __('journey.guides.catalog-discovery.title') }}</a></nav></div></section>
@endsection

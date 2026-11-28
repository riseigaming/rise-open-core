<?php

namespace App\Http\Controllers\Cms\Front;

use App\Betting\Demo\SportsbookDemoOffers;
use App\Http\Controllers\Controller;
use App\Betting\Support\SportsbookAccountBalance;
use Illuminate\Support\Str;
use RuntimeException;

final class SportsbookDemoController extends Controller
{
    public function __construct(
        private readonly SportsbookDemoOffers $offers,
        private readonly SportsbookAccountBalance $balances,
    ) {
    }

    public function index()
    {
        abort_unless($this->offers->available(), 404);
        $user = auth('cms')->user();
        $balance = $currency = $unavailable = null;
        $ready = false;

        if ($user) {
            try {
                [$balance, $currency] = $this->balances->forUser($user);
            } catch (RuntimeException) {
                $unavailable = 'Your active account wallet is unavailable for Sportsbook.';
            }
            if ($balance !== null) {
                try {
                    $this->offers->assertWritable();
                    $ready = true;
                } catch (RuntimeException) {
                    $unavailable = 'Local Sportsbook acceptance is currently unavailable.';
                }
            }
        }

        return response()->view('cms.global.sportsbook-demo', [
            'events' => $this->offers->events(), 'quoteSource' => $this->offers, 'user' => $user,
            'ready' => $ready, 'balance' => $balance, 'currency' => $currency, 'unavailable' => $unavailable,
            'requestKey' => (string) Str::uuid(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function wallet()
    {
        try {
            [$balance, $currency] = $this->balances->forUser(auth('cms')->user());
        } catch (RuntimeException) {
            return response()->json(['code' => 'SPORTSBOOK_WALLET_UNAVAILABLE'], 422);
        }

        return response()->json([
            'balance' => (float) $balance, 'balanceExact' => $balance,
            'formattedBalance' => $balance, 'currency' => $currency,
        ])->header('Cache-Control', 'private, no-store');
    }
}

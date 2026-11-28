<?php

namespace Tests\Feature\Betting;

use App\Betting\AdapterVps\AdapterVpsConfigReader;
use App\Betting\Demo\SportsbookDemoOffers;
use App\Models\BettingAcceptance;
use App\Models\CmsUser;
use App\Models\CmsUserTransaction;
use App\Models\WalletLedgerEntry;
use App\Services\Wallet\AssetWalletService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\BlackjackFixture;
use Tests\TestCase;

final class SportsbookDemoTest extends TestCase
{
    use DatabaseTransactions, BlackjackFixture;

    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setupBlackjack('0');
        config([
            'betting.sportsbook_local_parity.enabled' => true,
            'betting.sportsbook_local_parity.read_source' => 'adapter_live',
            'betting.sportsbook_local_parity.write_target' => 'local',
            'betting.sportsbook_local_parity.finance_enabled' => true,
        ]);
        $this->configPath = storage_path('framework/fixture-adapter-'.Str::uuid().'.json');
        $this->app->instance(AdapterVpsConfigReader::class, new AdapterVpsConfigReader($this->configPath));
    }

    protected function tearDown(): void
    {
        if (isset($this->configPath) && is_file($this->configPath)) {
            unlink($this->configPath);
        }
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function login(string $username = 'bj_owner', string $password = 'Blackjack-Local-927!'): void
    {
        $this->postJson('/cms/login', ['email' => $username, 'password' => $password], [
            'X-Requested-With' => 'XMLHttpRequest',
        ])->assertJsonPath('status', 200);
        $this->withCookie(config('session.cookie'), session()->getId());
    }

    private function logout(): void
    {
        $this->get('/cms/logout')->assertRedirect();
        auth('cms')->forgetUser();
    }

    private function asOperator(): void
    {
        $admin = json_decode(file_get_contents(getenv('TEST_ADMIN_CREDENTIALS_FILE')), true, flags: JSON_THROW_ON_ERROR);
        $this->login($admin['username'], $admin['password']);
    }

    private function payload(string $stake = '10.00'): array
    {
        $offers = app(SportsbookDemoOffers::class);
        $event = array_values($offers->events())[0];
        $market = $event['quote']['markets'][0];
        return [
            'fixture_selection' => $offers->token($this->player, $event, $market, $market['selections'][0]),
            'request_key' => (string) Str::uuid(), 'stake_amount' => $stake, 'currency' => 'TRY',
        ];
    }

    public function test_feedless_guest_and_unfunded_member_preview_without_bootstrap_balance(): void
    {
        $before = $this->financeHash();
        $this->get('/cms/sportsbook')->assertOk()->assertSee('Synthetic fixtures')->assertSee('Basketball')->assertSee('Tennis')
            ->assertSee('Total goals 2.5')->assertSee('Point spread')->assertDontSee('data-sportsbook-balance', false);
        $this->getJson('/cms/api/betting/offers')->assertOk()->assertJsonCount(3, 'data.events')
            ->assertJsonCount(3, 'data.shell_events')->assertJsonPath('meta.provider_state', 'synthetic');
        $this->postJson(route('cms.api.betting.acceptances.store'), $this->payload())->assertRedirect();
        $this->login();
        $this->get('/cms/sportsbook')->assertOk()->assertSee('>0.00</strong> TRY', false);
        $this->postJson(route('cms.api.betting.acceptances.store'), $this->payload())->assertConflict()
            ->assertJsonPath('error.code', 'INSUFFICIENT_BALANCE');
        $this->assertSame($before, $this->financeHash());
        $this->assertFalse(Schema::hasTable('sportsbook_demo_coupons'));
        $this->assertFalse(app('router')->has('cms.api.betting.demo.store'));
        $this->assertFalse(app('router')->has('cms.admin.sportsbook.demo'));
    }

    public function test_promo_and_panel_credit_fund_the_standard_pending_coupon_and_ledger_once(): void
    {
        $this->asOperator();
        $this->postJson(route('cms.admin.promotionCodes.store'), [
            'promo_code' => 'FIXTURE-ACCEPTANCE', 'currency' => 'TRY', 'promo_amount' => '600.00',
            'promo_count' => 1, 'status' => 'active',
        ])->assertJsonPath('status', 200);
        $this->logout();
        $this->login();
        $this->postJson(route('cms.promotionCode.redeem'), ['promoCode' => 'FIXTURE-ACCEPTANCE'])->assertJsonPath('status', 200);
        $this->get('/cms/sportsbook')->assertOk()->assertSee('>600.00</strong> TRY', false);
        $this->logout();
        $this->asOperator();
        $this->postJson(route('cms.admin.transactions.manualOverride.store'), [
            'operation_id' => 'fixture-standard-credit', 'customer_id' => $this->player->id,
            'wallet_account_id' => $this->wallet->id, 'currency' => 'TRY', 'economic_action' => 'manual_credit',
            'external_resolution' => 'manual_operator_decision', 'amount' => '400.00',
            'reason' => 'Sportsbook acceptance fixture funding', 'evidence_reference' => 'local-qa', 'confirm_override' => '1',
        ])->assertOk();
        $this->logout();
        $this->login();
        $this->get('/cms/sportsbook')->assertOk()->assertSee('>1000.00</strong> TRY', false);
        $this->getJson('/cms/sportsbook/wallet')->assertJsonPath('balanceExact', '1000.00');

        $payload = $this->payload();
        $url = route('cms.api.betting.acceptances.store');
        $result = $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.acceptance.status', 'pending');
        $ref = $result->json('data.acceptance.acceptance_ref');
        $this->postJson($url, array_diff_key($payload, ['request_key' => true]), ['Idempotency-Key' => $payload['request_key']])
            ->assertOk()->assertJsonPath('data.acceptance.acceptance_ref', $ref);
        $this->postJson($url, array_replace($payload, ['stake_amount' => '10.01']))->assertConflict()
            ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

        $this->assertSame('990.00000000', $this->wallet->fresh()->available_balance);
        $coupon = BettingAcceptance::where('acceptance_ref', $ref)->sole();
        $this->assertSame(SportsbookDemoOffers::SOURCE, $coupon->acceptance_source);
        $this->assertSame('packaged_fixtures', $coupon->connector_key);
        $this->assertNull($coupon->settlement);
        $debit = CmsUserTransaction::where('ref_transaction_id', $ref)->where('event_type', 'sportsbook_acceptance')->sole();
        $entry = WalletLedgerEntry::where('idempotency_key', 'sportsbook_acceptance:'.$ref)->sole();
        $this->assertSame($this->wallet->id, $debit->source_wallet_account_id);
        $this->assertSame($debit->transactionId, $entry->source_reference);
        $this->assertSame('debit', $entry->direction);
        $this->assertSame('10.00000000', $entry->amount);
        $this->assertSame('1000.00000000', $entry->balance_before);
        $this->assertSame('990.00000000', $entry->balance_after);
        $this->get('/cms/sportsbook/history')->assertOk()->assertSee($ref)->assertSee('pending');
        $this->get('/cms/sportsbook/history?mode=demo')->assertOk()->assertSee($ref)->assertDontSee('My demo bets');
    }

    public function test_fixture_balance_and_acceptance_follow_the_selected_existing_wallet(): void
    {
        $this->credit('50.00');
        $usd = DB::transaction(fn () => app(AssetWalletService::class)->ensurePrimaryBalanceWallet($this->player, 'USD', true));
        $this->credit('20.00', 'fixture-usd-credit', $usd);
        $this->login();
        $this->postJson(route('cms.wallet.switch'), ['wallet_account_id' => $usd->id])->assertOk()->assertJsonPath('status', 200);
        $this->get('/cms/sportsbook')->assertOk()->assertSee('>20.00</strong> USD', false);
        $this->getJson('/cms/sportsbook/wallet')->assertOk()->assertJsonPath('currency', 'USD')->assertJsonPath('balanceExact', '20.00');
        $this->postJson(route('cms.api.betting.acceptances.store'), array_replace($this->payload(), ['currency' => 'USD']))
            ->assertOk()->assertJsonPath('data.acceptance.currency', 'USD');
        $this->assertSame('10.00000000', $usd->fresh()->available_balance);
        $this->assertSame('50.00000000', $this->wallet->fresh()->available_balance);
    }

    public function test_usd_profile_try_wallet_and_cross_tab_currency_change(): void
    {
        $this->player->forceFill(['currency' => 'USD'])->save();
        $usd = DB::transaction(fn () => app(AssetWalletService::class)->ensurePrimaryBalanceWallet($this->player, 'USD', true));
        $this->credit('50.00', 'try-opening');
        $this->credit('20.00', 'usd-opening', $usd);
        $this->login();
        $switch = route('cms.wallet.switch');
        $url = route('cms.api.betting.acceptances.store');
        $this->postJson($switch, ['wallet_account_id' => $this->wallet->id])->assertJsonPath('status', 200);
        $this->get('/cms/sportsbook')->assertOk()->assertSee('>50.00</strong> TRY', false);
        $payload = $this->payload();
        $this->postJson($switch, ['wallet_account_id' => $usd->id])->assertJsonPath('status', 200);
        $before = $this->financeHash();
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonPath('error.code', 'SPORTSBOOK_CURRENCY_MISMATCH');
        $this->assertSame($before, $this->financeHash());
        $this->getJson('/cms/sportsbook/wallet?mode=B')->assertJsonPath('currency', 'USD')->assertJsonPath('balanceExact', '20.00');
        $usdPayload = array_replace($payload, ['currency' => 'USD']);
        $this->postJson($url, $usdPayload)->assertOk();
        $after = $this->financeHash();
        $this->postJson($url, $payload)->assertConflict();
        $this->assertSame($after, $this->financeHash());
        $this->assertSame('50.00000000', $this->wallet->fresh()->available_balance);
        $this->assertSame('10.00000000', $usd->fresh()->available_balance);
    }

    public function test_inactive_preference_disables_submission_without_charging_default(): void
    {
        $usd = DB::transaction(fn () => app(AssetWalletService::class)->ensurePrimaryBalanceWallet($this->player, 'USD', true));
        $this->credit('50.00');
        $this->login();
        $this->postJson(route('cms.wallet.switch'), ['wallet_account_id' => $usd->id])->assertJsonPath('status', 200);
        $usd->forceFill(['status' => 'inactive'])->save();
        $before = $this->financeHash();
        $this->get('/cms/sportsbook')->assertOk()->assertDontSee('data-sportsbook-demo-form', false);
        $this->getJson('/cms/sportsbook/wallet')->assertUnprocessable();
        $this->postJson(route('cms.api.betting.acceptances.store'), $this->payload())->assertUnprocessable();
        $this->assertSame($before, $this->financeHash());
    }

    public function test_family_wallet_owner_and_authenticated_member_history(): void
    {
        $child = new CmsUser;
        $child->forceFill(['username' => 'sb_currency_child', 'parent_id' => $this->player->id,
            'currency' => 'USD', 'role' => 'customer', 'status' => 'normal'])->save();
        $usd = DB::transaction(fn () => app(AssetWalletService::class)->ensurePrimaryBalanceWallet($this->player, 'USD', true));
        $this->credit('40.00', 'child-usd', $usd);
        $this->login();
        $this->postJson(route('cms.wallet.switch'), ['wallet_account_id' => $usd->id])->assertJsonPath('status', 200);
        $payload = array_replace($this->payload(), ['currency' => 'USD']);
        $ref = $this->postJson(route('cms.api.betting.acceptances.store'), $payload)->assertOk()->json('data.acceptance.acceptance_ref');
        $acceptance = BettingAcceptance::where('acceptance_ref', $ref)->sole();
        $this->assertEquals($child->id, $acceptance->cms_user_id);
        $this->assertEquals($this->player->id, $acceptance->root_user_id);
        $this->assertEquals($usd->id, $acceptance->context['wallet_account_id']);
        $this->get('/cms/sportsbook/history')->assertOk()->assertSee($ref);
        $legacy = $acceptance->context;
        unset($legacy['request_actor_id']);
        $acceptance->update(['context' => $legacy]);
        $this->get('/cms/sportsbook/history')->assertOk()->assertSee($ref);
        $before = $this->financeHash();
        $this->postJson(route('cms.api.betting.acceptances.store'), $payload + ['wallet_account_id' => $this->wallet->id])
            ->assertUnprocessable()->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->assertSame($before, $this->financeHash());
    }

    public function test_offline_snapshot_keeps_source_time_and_reports_missing_time(): void
    {
        $controller = app(\App\Http\Controllers\Cms\Front\RiseSportsbookController::class);
        $original = storage_path();
        $temporary = sys_get_temp_dir().'/rise-snapshot-'.Str::uuid();
        mkdir($temporary.'/app/private', 0700, true);
        $this->app->useStoragePath($temporary);
        try {
            foreach (['2025-01-02T03:04:05Z', null] as $timestamp) {
                file_put_contents(storage_path('app/private/sportsbook-snapshot.json'), json_encode(['events' => [], 'generated_at' => $timestamp]));
                $meta = $controller->offers(\Illuminate\Http\Request::create('/cms/api/betting/offers?mode=A'))->getData(true)['meta'];
                $this->assertSame('snapshot', $meta['provider_state']);
                $this->assertSame($timestamp, $meta['generated_at']);
                $this->assertNotEmpty($meta['retrieved_at']);
            }
        } finally {
            $this->app->useStoragePath($original);
            \Illuminate\Support\Facades\File::deleteDirectory($temporary);
        }
    }

    public function test_another_user_cannot_spend_a_foreign_selection_or_see_its_coupon(): void
    {
        $this->credit('100.00');
        $this->login();
        $url = route('cms.api.betting.acceptances.store');
        $payload = $this->payload();
        $ref = $this->postJson($url, $payload)->assertOk()->json('data.acceptance.acceptance_ref');
        $other = new CmsUser;
        $other->forceFill(['username' => 'fixture-other', 'email' => 'fixture-other@example.invalid', 'role' => 'customer',
            'status' => 'normal', 'currency' => 'TRY', 'country_id' => $this->player->country_id,
            'user_type_id' => $this->player->user_type_id, 'password' => Hash::make('Blackjack-Local-927!')])->save();
        $this->logout();
        $this->login($other->username);
        $this->postJson($url, ['wallet_account_id' => $this->wallet->id])->assertUnprocessable()->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->postJson($url, $payload)->assertForbidden()->assertJsonPath('error.code', 'SPORTSBOOK_FIXTURE_OWNER');
        $this->get('/cms/sportsbook/history')->assertOk()->assertDontSee($ref);
    }

    public function test_standard_review_rejects_or_cancels_and_refunds_each_debit_once(): void
    {
        $this->credit('100.00');
        $this->login();
        foreach (['reject' => 'rejected', 'cancel' => 'cancelled'] as $decision => $state) {
            $payload = $this->payload();
            $acceptance = $this->postJson(route('cms.api.betting.acceptances.store'), $payload)->assertOk()->json('data.acceptance');
            $url = route('cms.admin.sportsbook.review', $acceptance['acceptance_id']);
            $review = ['decision' => $decision, 'reason' => 'Synthetic operator decision'];
            $this->postJson($url, $review)->assertForbidden();
            $this->logout();
            $this->asOperator();
            $this->postJson($url, array_replace($review, ['decision' => 'accept']))->assertConflict();
            $this->postJson($url, $review)->assertOk();
            $this->postJson($url, $review)->assertConflict();
            $this->get(route('cms.admin.betting.acceptances.show', $acceptance['acceptance_id']))->assertOk()->assertSee($acceptance['acceptance_ref']);
            $this->assertSame('100.00000000', $this->wallet->fresh()->available_balance);
            $coupon = BettingAcceptance::findOrFail($acceptance['acceptance_id']);
            $this->assertSame($state, $coupon->status);
            $this->assertNull($coupon->settlement);
            $debit = CmsUserTransaction::where('ref_transaction_id', $coupon->acceptance_ref)->sole();
            $refund = CmsUserTransaction::where('ref_transaction_id', $debit->transactionId)->where('event_type', 'sportsbook_acceptance_refund')->sole();
            $ledger = WalletLedgerEntry::where('idempotency_key', 'sportsbook_acceptance_refund:'.$coupon->acceptance_ref)->sole();
            $this->assertSame($refund->transactionId, $ledger->source_reference);
            $this->assertSame('credit', $ledger->direction);
            $this->logout();
            $this->login();
            $this->postJson(route('cms.api.betting.acceptances.store'), $payload)->assertOk()->assertJsonPath('data.acceptance.status', $state);
        }
    }

    public function test_fixture_change_stale_price_unsupported_wallet_and_currency_mismatch_are_non_financial(): void
    {
        $this->credit('100.00');
        $this->login();
        $before = $this->financeHash();
        $url = route('cms.api.betting.acceptances.store');
        $payload = $this->payload();
        $this->postJson($url, array_replace($payload, ['currency' => 'USD']))->assertUnprocessable()
            ->assertJsonPath('error.code', 'SPORTSBOOK_CURRENCY_MISMATCH');
        $this->postJson($url, $payload + ['accepted_price' => '9.99'])->assertConflict()->assertJsonPath('error.code', 'STALE_PRICE');
        $this->postJson($url, $payload + ['accepted_price' => '1e100000'])->assertUnprocessable()->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->postJson($url, array_replace($payload, ['fixture_selection' => $payload['fixture_selection'].'tampered']))
            ->assertUnprocessable()->assertJsonPath('error.code', 'SPORTSBOOK_FIXTURE_INVALID');
        $fixture = json_decode(file_get_contents(resource_path('fixtures/sportsbook-demo-v1.json')), true, flags: JSON_THROW_ON_ERROR);
        $selection = array_key_first($fixture['events'][0]['markets'][0]['selections']);
        $fixture['events'][0]['markets'][0]['selections'][$selection] = '9.99';
        $changed = $this->configPath.'.fixture';
        file_put_contents($changed, json_encode($fixture, JSON_THROW_ON_ERROR));
        $this->app->instance(SportsbookDemoOffers::class, new SportsbookDemoOffers($changed));
        try {
            $this->postJson($url, $payload)->assertConflict()->assertJsonPath('error.code', 'SPORTSBOOK_FIXTURE_CHANGED');
        } finally {
            $this->app->forgetInstance(SportsbookDemoOffers::class);
            unlink($changed);
        }
        config(['product_wallets.products.sportsbook.supported_assets' => ['EUR']]);
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonPath('error.code', 'UNSUPPORTED_ACTIVE_WALLET');
        $this->assertSame($before, $this->financeHash());
        $this->assertSame(0, BettingAcceptance::where('cms_user_id', $this->player->id)->count());
    }

    public function test_configured_feed_failure_production_and_missing_finance_permission_fail_closed(): void
    {
        $this->login();
        $payload = $this->payload();
        $before = $this->financeHash();
        $url = route('cms.api.betting.acceptances.store');
        config(['betting.sportsbook_local_parity.finance_enabled' => false]);
        $this->get('/cms/sportsbook')->assertOk()->assertDontSee('data-sportsbook-demo-form', false);
        $this->postJson($url, $payload)->assertStatus(503)->assertJsonPath('error.code', 'SPORTSBOOK_FIXTURE_WRITES_CLOSED');
        config(['betting.sportsbook_local_parity.finance_enabled' => true]);
        file_put_contents($this->configPath, json_encode(['enabled' => true, 'mode' => 'owned_unit_contract',
            'base_url' => 'http://127.0.0.1:18973', 'auth_token' => 'unit-owned-token', 'allow_public_prematch' => true]));
        $event = array_values(app(SportsbookDemoOffers::class)->events())[0];
        $event['offline_demo'] = false;
        $event['canonical_name'] = 'Owned adapter contract event';
        $healthy = true;
        Http::fake(['http://127.0.0.1:18973/*' => static function () use (&$healthy, $event) {
            return $healthy ? Http::response(['events' => [$event]]) : Http::response([], 503);
        }]);
        $this->getJson('/cms/api/betting/offers')->assertOk()->assertJsonPath('meta.read_source', 'adapter_vps')
            ->assertJsonPath('data.events.0.canonical_name', 'Owned adapter contract event');
        $healthy = false;
        $this->get('/cms/sportsbook')->assertStatus(503)->assertSee('Sportsbook feed unavailable')->assertDontSee('Synthetic fixtures');
        $this->get('/cms/sportsbook?mode=demo')->assertNotFound();
        $this->postJson($url, $payload)->assertStatus(503)->assertJsonPath('error.code', 'SPORTSBOOK_FIXTURE_WRITES_CLOSED');
        unlink($this->configPath);
        $this->app->detectEnvironment(static fn () => 'production');
        try {
            $this->get('/cms/sportsbook?mode=demo')->assertNotFound();
            $this->postJson($url, $payload, ['X-CSRF-TOKEN' => session()->token()])->assertServerError();
        } finally {
            $this->app->detectEnvironment(static fn () => 'testing');
        }
        $this->assertSame($before, $this->financeHash());
    }

    public function test_closed_finance_gate_and_expired_offer_leave_canonical_rows_untouched(): void
    {
        $this->credit('100.00');
        $this->login();
        $before = $this->financeHash();
        $url = route('cms.api.betting.acceptances.store');
        $payload = $this->payload();
        DB::table('finance_reset_controls')->where('id', 1)->update(['writes_closed' => true]);
        $this->postJson($url, $payload)->assertServerError();
        DB::table('finance_reset_controls')->where('id', 1)->update(['writes_closed' => false]);
        $this->logout();
        Carbon::setTestNow(now()->addDays(2));
        $this->login();
        $this->postJson($url, $payload)->assertConflict()->assertJsonPath('error.code', 'EVENT_CUTOFF_REACHED');
        $this->assertSame($before, $this->financeHash());
        $this->assertSame(0, BettingAcceptance::where('cms_user_id', $this->player->id)->count());
    }
}

<?php

namespace App\Betting\Demo;

use App\Betting\AdapterVps\AdapterVpsConfigReader;
use App\Betting\Exceptions\AdapterVpsAcceptanceException;
use App\Betting\Exceptions\EventCutoffReachedException;
use App\Betting\Support\SportsbookLocalParityService;
use App\Models\CmsUser;
use App\Services\Finance\PrelaunchFinanceWriteGate;
use App\Support\DatabaseSafety;
use App\Support\LocalDatabaseInstanceIdentity;
use App\Support\LocalEgress;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;

final class SportsbookDemoOffers
{
    public const SOURCE = 'sportsbook_synthetic';
    public const REFERENCE_PREFIX = 'sportsbook-fixture:';

    public function __construct(private readonly ?string $fixturePath = null)
    {
    }

    public function available(): bool
    {
        if (!app()->environment(['local', 'testing']) || !LocalEgress::shouldBlock()) {
            return false;
        }

        $parity = app(SportsbookLocalParityService::class);
        $adapterPath = app(AdapterVpsConfigReader::class)->path();

        return (!$parity->enabled() || $parity->readSource() === 'adapter_live')
            && !file_exists($adapterPath) && !is_link($adapterPath);
    }

    public function assertWritable(): void
    {
        if (!$this->available() || !app(SportsbookLocalParityService::class)->financeSandboxEnabled()) {
            throw new AdapterVpsAcceptanceException('SPORTSBOOK_FIXTURE_WRITES_CLOSED', 'Local Sportsbook acceptance is unavailable.', 503);
        }

        app(PrelaunchFinanceWriteGate::class)->assertWritable();
        $identity = app(LocalDatabaseInstanceIdentity::class)->violation(
            app(DatabaseSafety::class)->summary('sportsbook-synthetic'), base_path()
        );
        if ($identity !== null) {
            throw new AdapterVpsAcceptanceException('SPORTSBOOK_FIXTURE_WRITES_CLOSED', 'Local Sportsbook acceptance requires an enrolled database.', 503);
        }
    }

    public function events(): array
    {
        $path = $this->fixturePath ?? resource_path('fixtures/sportsbook-demo-v1.json');
        $raw = is_readable($path) ? @file_get_contents($path) : false;
        $fixture = is_string($raw) ? json_decode($raw, true) : null;
        abort_unless(is_array($fixture) && ($fixture['version'] ?? null) === 'sportsbook-demo-v1'
            && !empty($fixture['events']) && is_array($fixture['events']), 503, 'Sportsbook demo fixtures are unavailable.');

        $now = now('UTC');
        // A deterministic daily rotation keeps identities stable across restarts.
        $anchor = $now->copy()->startOfDay();
        $events = [];
        foreach ($fixture['events'] as $event) {
            abort_unless(is_array($event) && is_int($event['id'] ?? null) && $event['id'] > 0
                && is_int($event['offset_minutes'] ?? null) && $event['offset_minutes'] > 60
                && is_array($event['markets'] ?? null) && $event['markets'] !== [], 503, 'Sportsbook demo fixtures are invalid.');
            foreach (['sport', 'league', 'home', 'away'] as $field) {
                abort_unless(is_string($event[$field] ?? null) && trim($event[$field]) !== '', 503, 'Sportsbook demo fixtures are invalid.');
            }
            $starts = $anchor->copy()->addMinutes($event['offset_minutes']);
            if ($starts->lte($now->copy()->addSeconds(max(600, (int) config('betting.acceptance.cutoff_seconds_before_start', 900))))) {
                $starts->addDay();
            }
            $eventId = $starts->format('Ymd') * 100 + $event['id'];
            abort_if(isset($events['demo:'.$eventId]), 503, 'Duplicate Sportsbook demo event.');
            $markets = [];
            foreach ($event['markets'] as $market) {
                abort_unless(is_array($market) && is_string($market['key'] ?? null)
                    && is_string($market['label'] ?? null) && is_array($market['selections'] ?? null)
                    && $market['selections'] !== [] && !isset($markets[$market['key']]), 503, 'Sportsbook demo market is invalid.');
                $selections = [];
                foreach ($market['selections'] as $index => $price) {
                    abort_unless(is_string($index) && is_string($price)
                        && preg_match('/\A[1-9]\d?\.\d{2}\z/', $price) && (float) $price > 1, 503, 'Sportsbook demo selection is invalid.');
                    $number = count($selections);
                    $code = $market['key'] === 'match_result' ? (['home', 'draw', 'away'][$number] ?? (string) $number)
                        : (str_starts_with($market['key'], 'total_') ? (['over', 'under'][$number] ?? (string) $number) : (string) $number);
                    $selections[] = [
                        'key' => (string) $number, 'outcome_code' => $code, 'quote_selection_id' => null,
                        'display_name' => $index, 'decimal_price' => $price, 'offer_status' => 'open',
                        'acceptance_mode' => 'offline_demo',
                    ];
                }
                $total = str_starts_with($market['key'], 'total_');
                $type = $total ? ($event['sport'] === 'Football' ? 'total_goals' : 'total_points') : $market['key'];
                $markets[$market['key']] = [
                    'market_type' => $type, 'specifier_key' => $market['key'],
                    'display_name' => $market['label'], 'status' => 'open', 'selections' => $selections,
                    'line' => $market['line'] ?? null,
                ];
            }
            $events['demo:'.$eventId] = [
                'event_id' => $eventId, 'event_key' => 'demo:'.$eventId, 'canonical_name' => $event['home'].' vs '.$event['away'],
                'participant_home' => $event['home'], 'participant_away' => $event['away'],
                'sport_label' => $event['sport'], 'league_label' => $event['league'], 'competition_label' => $event['league'],
                'sport_code' => $event['sport'] === 'Football' ? 'soccer' : strtolower($event['sport']),
                'phase_key' => 'pre-match', 'lifecycle_status' => 'scheduled', 'trading_status' => 'open',
                'starts_at' => $starts->toIso8601String(), 'offline_demo' => true,
                'quote' => ['is_tradeable' => false, 'markets' => array_values($markets)],
            ];
        }
        return $events;
    }

    public function token(CmsUser $user, array $event, array $market, array $selection): string
    {
        return Crypt::encryptString(json_encode([
            'purpose' => self::SOURCE,
            'user' => (int) $user->id,
            'quote' => $this->quote($event, $market, $selection),
        ], JSON_THROW_ON_ERROR));
    }

    public function resolveToken(string $token, int $userId): array
    {
        try {
            $signed = json_decode(Crypt::decryptString($token), true, 12, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            $signed = null;
        }
        if (($signed['purpose'] ?? null) !== self::SOURCE || !is_array($signed['quote'] ?? null)) {
            throw new AdapterVpsAcceptanceException('SPORTSBOOK_FIXTURE_INVALID', 'Select a current Sportsbook offer.', 422);
        }
        if (($signed['user'] ?? null) !== $userId) {
            throw new AdapterVpsAcceptanceException('SPORTSBOOK_FIXTURE_OWNER', 'This selection belongs to another account.', 403);
        }

        return $signed['quote'];
    }

    public function verifiedQuote(array $quoted): array
    {
        $cutoff = max(0, (int) config('betting.acceptance.cutoff_seconds_before_start', 900));
        $start = Carbon::parse($quoted['event']['starts_at']);
        if (now()->greaterThanOrEqualTo($start->copy()->subSeconds($cutoff))) {
            throw new EventCutoffReachedException($start, $cutoff);
        }

        $event = $this->events()[$quoted['event']['event_id']] ?? null;
        foreach ($event['quote']['markets'] ?? [] as $market) {
            foreach ($market['selections'] as $selection) {
                if ($this->quote($event, $market, $selection) === $quoted) {
                    return $quoted + ['status' => 'open', 'trading_state' => 'open', 'offer_status' => 'open', 'verified_at' => now()->toIso8601String()];
                }
            }
        }

        throw new AdapterVpsAcceptanceException('SPORTSBOOK_FIXTURE_CHANGED', 'The Sportsbook offer changed. Select the current odds and try again.', 409);
    }

    private function quote(array $event, array $market, array $selection): array
    {
        $quote = [
            'event' => [
                'event_id' => $event['event_key'], 'canonical_name' => $event['canonical_name'],
                'sport_code' => $event['sport_code'], 'starts_at' => $event['starts_at'],
            ],
            'market' => [
                'market_type' => $market['market_type'], 'specifier_key' => $market['specifier_key'],
                'title' => $market['display_name'], 'line' => $market['line'],
            ],
            'selection' => [
                'display_name' => $selection['display_name'], 'outcome_code' => $selection['outcome_code'],
                'decimal_price' => $selection['decimal_price'],
            ],
            'source' => ['provider_key' => self::SOURCE, 'connector_key' => 'packaged_fixtures'],
            'settlement_identity' => [
                'source_event_key' => $event['event_key'], 'market_type' => $market['market_type'],
                'market_key' => $market['specifier_key'], 'selection_key' => $selection['key'],
            ],
        ];
        $digest = hash('sha256', json_encode($quote, JSON_THROW_ON_ERROR));

        return $quote + [
            'quote_ref' => self::REFERENCE_PREFIX.$digest,
            'quote_version_ref' => self::REFERENCE_PREFIX.$event['event_key'],
            'quote_payload_digest' => $digest,
            'verification_id' => self::REFERENCE_PREFIX.$digest,
        ];
    }
}

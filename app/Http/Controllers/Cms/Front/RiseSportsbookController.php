<?php
namespace App\Http\Controllers\Cms\Front;
use App\Http\Controllers\Controller;
use App\Betting\AdapterVps\AdapterVpsClient;
use App\Betting\Demo\SportsbookDemoOffers;
use App\Betting\Support\{SportsbookShellPresentation,PublicSelectionTokenService};
use App\Models\BettingAcceptance;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
class RiseSportsbookController extends Controller {
 private function mode(Request $r):string {$r->validate(['mode'=>'nullable|string|in:A,B,C']);$m=strtoupper((string)$r->query('mode','B'));abort_unless(in_array($m,['A','B','C'],true),422);return $m;}
 private function payload(string $mode):array {
  if ($mode === 'A') {
      abort_unless(app()->environment(['local','testing']),404);
      $path = storage_path('app/private/sportsbook-snapshot.json');
      $raw = is_readable($path) ? @file_get_contents($path) : false;
      $data = is_string($raw) ? json_decode($raw, true) : null;
      abort_unless(is_array($data['events'] ?? null), 503, 'The read-only Sportsbook snapshot is unavailable.');
      foreach ($data['events'] as &$event) {
          abort_unless(is_array($event) && isset($event['event_id'], $event['sport_code'])
              && is_array($event['quote']['markets'] ?? null), 503, 'The read-only Sportsbook snapshot is invalid.');
          $event['offline_demo'] = true;
      }
      return $data;
  }
  $read=app(AdapterVpsClient::class)->currentOffers(2500);abort_unless(($read['status']??'')==='ok',503,'Sportsbook feed unavailable.');return (array)($read['body']??[]);
 }
 private function events(Request $r, ?array $source = null):array {
  $events=$this->usesPlayableDemo($r) ? array_values(app(SportsbookDemoOffers::class)->events())
      : (array)data_get($source ?? $this->payload($this->mode($r)),'events',[]);
  if($r->filled('event_ids')) {$ids=explode(',',(string)$r->query('event_ids'));$events=array_values(array_filter($events,fn($e)=>in_array((string)$e['event_id'],$ids,true)));}
  foreach($events as &$e)foreach($e['quote']['markets'] as &$m)foreach($m['selections'] as &$s){$s['selection_token']=!empty($e['offline_demo'])?null:app(PublicSelectionTokenService::class)->issueForAdapterSelection($e,$m,$s);if(!empty($e['offline_demo']))$s['acceptance_mode']='offline_demo';}
  return $events;
 }
 private function usesPlayableDemo(Request $request): bool
 {
     $available = app(SportsbookDemoOffers::class)->available();
     if ($request->query('mode') === 'demo') {
         abort_unless($available, 404);
         return true;
     }

     return !$request->query->has('mode') && $available;
 }

 public function index(Request $r){
  try {
      if ($this->usesPlayableDemo($r)) return app(SportsbookDemoController::class)->index();
      $mode = $this->mode($r);
      if ($mode === 'C') {
          abort_unless(app(\App\Betting\Support\SportsbookLocalParityService::class)->financeSandboxEnabled(), 503, 'The local sportsbook sandbox is unavailable.');
          try {
              app(\App\Services\Finance\PrelaunchFinanceWriteGate::class)->assertWritable();
          } catch (\RuntimeException) {
              abort(503, 'Local Sportsbook acceptance is currently unavailable.');
          }
      }
      $source = $this->payload($mode);
      $raw = (array) ($source['events'] ?? []);
  } catch (HttpExceptionInterface $error) {
      if ($error->getStatusCode() !== 503) throw $error;
      return response()->view('cms.global.sportsbook-unavailable', ['message' => $error->getMessage()], 503);
  }
  $board = app(SportsbookShellPresentation::class)->board($raw);
  $u = auth('cms')->user();
  try {
      [$balance, $currency] = $u ? app(\App\Betting\Support\SportsbookAccountBalance::class)->forUser($u) : ['0.00', null];
  } catch (\RuntimeException) {
      return response()->view('cms.global.sportsbook-unavailable', ['message' => 'Your active account wallet is unavailable for Sportsbook.'], 503);
  }
  $viewer = ['id' => $u?->id, 'authenticated' => (bool) $u, 'balance' => $balance,
      'currency' => $currency, 'formatted_balance' => $balance, 'wallet_snapshot_url' => url('/cms/sportsbook/wallet'),
      'finance_report_url' => url('/cms/wallet'), 'deposit_url' => url('/cms/wallet')];
  return view('cms.global.sportsbook',array_merge($board,compact('mode','viewer'),['offlineDemo'=>['active'=>$mode==='A','generated_at'=>$source['generated_at'] ?? null,'available'=>is_readable(storage_path('app/private/sportsbook-snapshot.json'))],'recentAcceptances'=>app(SportsbookShellPresentation::class)->recentAcceptances($u),'hasOffers'=>count($raw)>0,'tabItems'=>[['key'=>'pre-match','label'=>'Pre-match','count'=>count($raw),'active'=>true],['key'=>'in-game','label'=>'Live','count'=>0,'active'=>false]],'financeReadOnly'=>$mode!=='C','livePolling'=>['enabled'=>false,'offers_index_url'=>url('/cms/api/betting/offers?mode='.$mode)],'initialPayloadDeferred'=>false]));
 }
 public function offers(Request $r){
  $demo = $this->usesPlayableDemo($r);
  $r->validate(['sport_group_key'=>'nullable|string|max:40','phase_key'=>'nullable|string|max:40','league_filter_key'=>'nullable|string|max:191','event_ids'=>'nullable|string|max:1000','search'=>'nullable|string|max:120']);
  $source = $demo ? null : $this->payload($this->mode($r));
  $snapshot = !$demo && $this->mode($r) === 'A';
  $events=$this->events($r, $source);$presentation=app(SportsbookShellPresentation::class);$board=$presentation->board($events);$rows=collect($board['rows']);
  if($r->filled('sport_group_key')&&!in_array($r->query('sport_group_key'),['all','upcoming'],true))$rows=$rows->where('sport_group_key',$r->query('sport_group_key'));
  if($r->filled('phase_key'))$rows=$rows->where('phase_key',$r->query('phase_key'));
  if($r->filled('league_filter_key'))$rows=$rows->where('league_filter_key',$r->query('league_filter_key'));
  if($r->filled('search'))$rows=$rows->filter(fn($row)=>str_contains(mb_strtolower($row['event_name'].' '.$row['league_title']),mb_strtolower($r->query('search'))));
  if($r->query('time_priority')==='next')$rows=$rows->sortBy('starts_at_timestamp');
  $ids=$rows->pluck('event_id')->all();$events=array_values(array_filter($events,fn($e)=>in_array($e['event_id'],$ids,true)));
  foreach($events as &$e)foreach($e['quote']['markets'] as &$m)foreach($m['selections'] as &$selection)unset($selection['quote_ref']);
  $count=$rows->count();return response()->json(['success'=>true,'data'=>['events'=>$events,'shell_events'=>$rows->values()->all()],'error'=>null,'meta'=>['offline_demo'=>['active'=>$snapshot,'generated_at'=>$snapshot ? ($source['generated_at'] ?? null) : null,'available'=>is_readable(storage_path('app/private/sportsbook-snapshot.json'))],'read_source'=>$demo ? 'sportsbook-demo-v1' : ($this->mode($r)==='A'?'snapshot':'adapter_vps'), 'generated_at'=>$demo ? now()->toIso8601String() : ($source['generated_at'] ?? null), 'retrieved_at'=>now()->toIso8601String(),'returned_count'=>$count,'visible_total'=>$count,'visible_total_authoritative'=>true,'has_more'=>false,'contract_state'=>'hydrated','provider_state'=>$demo ? 'synthetic' : ($snapshot ? 'snapshot' : 'healthy'),'surface'=>'full','summary'=>$board['offerSummary'],'counts'=>$presentation->liveOfferCountsPayload($board['offerSummary'],$rows),'pagination'=>['mode'=>'cursor','returned_count'=>$count,'visible_total'=>$count,'has_more'=>false,'next_cursor'=>null]]]);
 }
 public function event(Request $r,string $id){$r->query->set('event_ids',$id);return $this->offers($r);}
 public function catalog(Request $r){$r->validate(['sport_group_key'=>'nullable|string|max:40']);$board=app(SportsbookShellPresentation::class)->board($this->events($r));$data=app(SportsbookShellPresentation::class)->catalogTreePayload($board['offerSummary'],(string)$r->query('sport_group_key',''));return response()->json(['success'=>true,'data'=>$data,'error'=>null]);}
 public function wallet(){
  return app(SportsbookDemoController::class)->wallet();
 }
 public function history(){ $user=auth('cms')->id();return view('cms.global.sportsbook-history',['coupons'=>BettingAcceptance::forMember($user)->with('settlement')->latest('id')->paginate(30),'readModel'=>app(\App\Betting\Acceptance\BettingAcceptanceSnapshotReadModel::class)]);}
}

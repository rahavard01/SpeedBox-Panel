<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserBotSetting;
use App\Services\Growth\Campaigns;
use App\Services\Growth\FriendContest;
use App\Services\Growth\ReferralRewards;
use App\Services\Growth\WheelRules;
use App\Services\Growth\FirstPurchase;
use App\Services\UserBot\UserBotOffers;
use Illuminate\Support\Facades\Schema;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class GrowthController extends Controller
{
    private function bot(Request $request,bool $lock=false): UserBotSetting
    {
        $owner=UserBotSettingsController::resolveOwner($request);
        $q=UserBotSetting::where('owner_type',$owner['type'])->where('owner_id',$owner['id']);
        $bot=($lock?$q->lockForUpdate():$q)->first();
        $preview=Campaigns::preview($bot);
        if ($lock) {
            abort_if($request->boolean('preview')!==$preview,409,'وضعیت ربات تغییر کرده است. صفحه را تازه کنید.');
        }
        if ($preview) {
            // Zero is reserved for test campaigns. No Telegram setting is ever created.
            return (new UserBotSetting)->forceFill(['id'=>0,'owner_type'=>$owner['type'],'owner_id'=>$owner['id']]);
        }
        abort_unless($bot?->campaignsAvailable(),403,'ابتدا ربات تلگرام کاربران را فعال کنید.');
        return $bot;
    }

    private function date(?int $timestamp): ?string
    {
        return $timestamp?CarbonImmutable::createFromTimestamp($timestamp,'Asia/Tehran')->format('Y-m-d H:i'):null;
    }

    private function timestamp(string $date): int
    {
        return CarbonImmutable::createFromFormat('!Y-m-d H:i',str_replace('T',' ',$date),'Asia/Tehran')->timestamp;
    }

    private const METRICS = "count(*) invites, count(trial_id) trials, sum(trial_used) bytes,
                sum(case when state in ('pending','ready','claimed','lapsed') then 1 else 0 end) buyers,
                sum(case when state='claimed' then 1 else 0 end) rewards,
                sum(case when state='pending' then 1 else 0 end) pending,
                sum(partner_spent) partner_spent, sum(sponsor_spent) sponsor_spent, sum(granted) granted,
                sum(dns_days) dns_days, sum(spent) spent";

    public function report(Request $request)
    {
        $bot = $this->bot($request);
        abort_unless($bot->owner_type === 'admin', 403);
        return $this->summary($request, $bot);
    }

    public function partnerReport(Request $request)
    {
        $bot = $this->bot($request);
        abort_unless($bot->owner_type === 'partner', 403);
        return $this->summary($request, $bot);
    }

    private function summary(Request $request, UserBotSetting $bot): array
    {
        $admin = $bot->owner_type === 'admin';
        $preview = !$bot->exists;
        abort_if($request->boolean('preview') !== $preview, 409, 'وضعیت ربات تغییر کرده است. صفحه را تازه کنید.');
        $range = $request->validate([
            'scope' => $admin ? 'sometimes|in:all,direct,partners' : 'sometimes|in:mine',
            'kind' => 'sometimes|in:all,friends,contest,reward,wheel,first_purchase',
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from',
        ]);
        $scope = $range['scope'] ?? 'all';
        $kind = $range['kind'] ?? 'all';
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $range['from'], 'Asia/Tehran');
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $range['to'], 'Asia/Tehran')->addDay();
        $from = $start->setTimezone(date_default_timezone_get())->toDateTimeString();
        $until = $end->setTimezone(date_default_timezone_get())->toDateTimeString();
        $inRange = fn ($query, $column) => $query->where($column, '>=', $from)->where($column, '<', $until);

        // Scope every source, including gifts issued by a historical shared campaign.
        $scoped = function ($table) use ($bot, $admin, $scope, $preview) {
            $query = DB::table($table)->where('setting_id', $preview ? '=' : '>', 0);
            if (!$admin) {
                return $query->where(['owner_id' => $bot->owner_id, 'setting_id' => $bot->id]);
            }
            if ($scope !== 'all') {
                $query->whereIn('owner_id', DB::table('panel_users')->select('id')
                    ->where('role', $scope === 'direct' ? '=' : '<>', 1));
            }
            return $query;
        };
        $campaigns = $scoped('growth_campaigns');
        $created = $inRange(clone $campaigns, 'created_at')->whereNull('rules->removed_at');
        if (in_array($kind, ['wheel','first_purchase'], true)) {
            $created->where('rules->kind', $kind);
        } elseif ($kind === 'contest') {
            $created->where('rules->kind','contest')->where(fn ($q) => $q->whereNull('rules->mode')->orWhere('rules->mode','competition'));
        } elseif ($kind === 'reward') {
            $created->where('rules->mode','reward');
        } elseif ($kind === 'friends') {
            $created->where(fn ($q) => $q->whereNull('rules->kind')->orWhere('rules->kind', 'friends'));
        }
        $activity = $created->select('id as campaign_id');
        $stats = [];
        if (in_array($kind, ['all','friends'])) {
            // Retain the gift report's original link-issuance date and eventual outcomes.
            $links = $inRange($scoped('growth_gifts')->whereNull('referral_entry_id'), 'created_at');
            $cost = $admin ? 'case when partner_spent+sponsor_spent>0 then partner_spent+sponsor_spent else spent end' : 'partner_spent';
            $stats = (array) (clone $links)->selectRaw(self::METRICS.", sum($cost) as total_cost")->first();
            if (!$admin) {
                unset($stats['spent'], $stats['sponsor_spent']);
            }
            $activity->union($links->select('campaign_id'));
        }
        if (in_array($kind, ['all','reward'])) {
            $ids = (clone $campaigns)->where('rules->mode','reward')->select('id');
            $entries = $scoped('growth_contest_entries')->whereIn('campaign_id', $ids);
            $started = $inRange(clone $entries, 'created_at');
            $success = $inRange(clone $entries, 'verified_at');
            $due = (clone $entries)->whereNotNull('reward_due')->where('joined_at','>=',$start->timestamp)->where('joined_at','<',$end->timestamp);
            $credits = $scoped('growth_gifts')->whereNotNull('referral_entry_id');
            $paid = $inRange((clone $credits)->where('state','claimed'), 'referral_paid_at');
            $billed = (clone $credits)->where('release_at','>=',$start->timestamp)->where('release_at','<',$end->timestamp);
            $stats['ref_senders'] = (clone $started)->distinct()->count('sender');
            $stats['ref_verified'] = (clone $success)->count();
            $stats['ref_waiting'] = (clone $due)->count();
            $cost = $admin ? 'spent' : 'partner_spent';
            $stats['ref_cost'] = (clone $billed)->sum($cost);
            $stats += (array)(clone $paid)->selectRaw('count(*) ref_paid, sum(granted) ref_gb, sum(dns_days) ref_days')->first();
            foreach ([$started,$success,$due,$paid,$billed] as $source) $activity->union($source->select('campaign_id'));
        }
        if (in_array($kind, ['all','contest'])) {
            $contests = (clone $campaigns)->where('rules->kind', 'contest')
                ->where(fn ($q) => $q->whereNull('rules->mode')->orWhere('rules->mode','competition'));
            $entries = $scoped('growth_contest_entries')->whereIn('campaign_id', (clone $contests)->select('id'));
            $stats['contest_entries'] = $inRange(clone $entries, 'created_at')->count();
            $activity->union((clone $entries)->where(function ($q) use ($inRange) {
                $inRange($q, 'created_at')->orWhere(fn ($v) => $inRange($v, 'verified_at'));
            })->select('campaign_id'));

            // Count each sender once when they cross this contest's threshold, even
            // when some of the successful invitations predate the selected interval.
            $scores = $entries->where('verified_at', '<', $until)
                ->groupBy('campaign_id', 'sender')
                ->selectRaw('campaign_id, count(*) as score, sum(case when verified_at >= ? then 1 else 0 end) as recent', [$from])
                ->havingRaw('max(verified_at) >= ?', [$from]);
            $thresholds = (clone $contests)->select('id', 'rules->threshold as minimum');
            $totals = DB::query()->fromSub($scores, 's')->joinSub($thresholds, 'c', 'c.id', '=', 's.campaign_id')
                ->selectRaw('sum(recent) as verified,
                    sum(case when score >= minimum + 0 and score - recent < minimum + 0 then 1 else 0 end) as qualified')->first();
            $stats['verified'] = $totals->verified;
            $stats['qualified'] = $totals->qualified;

            // Final confirmation and actual delivery can happen on different days.
            $finalized = (clone $contests)->where('rules->finalized_at', '>=', $start->timestamp)
                ->where('rules->finalized_at', '<', $end->timestamp);
            $winners = DB::table('growth_contest_prizes')->whereIn('campaign_id', (clone $finalized)->select('id'))
                ->selectRaw('count(*) as winners, count(*) - count(delivered_at) as outstanding')->first();
            $delivered = $inRange(DB::table('growth_contest_prizes'), 'delivered_at')
                ->whereIn('campaign_id', $contests->select('id'));
            $paid = (clone $delivered)->selectRaw('count(*) as delivered, sum(amount) as delivered_amount')->first();
            $stats += (array) $winners + (array) $paid;
            $activity->union($finalized->select('id as campaign_id'))->union($delivered->select('campaign_id'));
        }
        if (in_array($kind, ['all','first_purchase'], true) && FirstPurchase::ready()) {
            $sales = FirstPurchase::report(FirstPurchase::orders(clone $campaigns), $from, $until);
            foreach (['first_sales','first_pending','first_gross','first_discount','first_net'] as $metric) {
                $stats[$metric] = array_sum(array_column($sales, $metric));
            }
            if ($sales) $activity->union((clone $campaigns)->whereIntegerInRaw('id', array_keys($sales))->select('id as campaign_id'));
        }
        $prizes = [];
        if (in_array($kind,['all','wheel']) && Schema::hasTable(WheelRules::TABLE)) {
            $spins=$inRange($scoped(WheelRules::TABLE),'created_at');
            $stats+=WheelRules::report(clone $spins);
            $prizes=$stats['wheel_prizes']??[];
            unset($stats['wheel_prizes']);
            $activity->union($spins->select('campaign_id'));
        }
        $stats['campaigns'] = DB::query()->fromSub($activity, 'activity')->count();
        return ['stats' => array_map('intval', $stats) + ($prizes ? ['wheel_prizes'=>$prizes] : [])];
    }

    private function canRemove(object $campaign,bool $hasInvites): bool
    {
        if ($hasInvites && !ReferralRewards::enabled(Campaigns::rules($campaign)) && FriendContest::isContest(Campaigns::rules($campaign))) return isset(Campaigns::rules($campaign)['finalized_at']);
        return !$hasInvites || !$campaign->active || time()>=$campaign->ends;
    }

    public function remove(Request $request,int $id)
    {
        $d=$request->validate(['revision'=>'required|integer']);
        DB::transaction(function()use($request,$d,$id){
            // Serialize with issuance so a concurrent first invitation cannot be lost.
            Campaigns::costs(true);
            $bot=$this->bot($request,true);
            $q=Campaigns::owned($bot)->where(['id'=>$id,'revision'=>$d['revision']]);
            $c=$q->lockForUpdate()->first();
            abort_unless($c && !isset(Campaigns::rules($c)['removed_at']),409,'رویداد در دسترس نیست یا تغییر کرده است.');
            $contest = FriendContest::isContest(Campaigns::rules($c));
            $wheel=(Campaigns::rules($c)['kind']??'')==='wheel';
            $first = (Campaigns::rules($c)['kind'] ?? '') === 'first_purchase';
            $hasInvites = $first ? DB::table('user_bot_orders')->where('first_campaign_id', $id)->exists()
                : DB::table($wheel ? WheelRules::TABLE : ($contest ? 'growth_contest_entries' : 'growth_gifts'))->where('campaign_id', $id)->exists();
            if ($contest) {
                abort_if(DB::table('growth_contest_prizes')->where('campaign_id', $id)->whereNull('delivered_at')->exists(),
                    422, 'ابتدا تحویل جایزه‌های باقی‌مانده را ثبت کنید');
            }
            abort_if($contest && !ReferralRewards::enabled(Campaigns::rules($c)) && $hasInvites && !isset(Campaigns::rules($c)['finalized_at']),422,'ابتدا نتیجه نهایی مسابقه را تأیید کنید.');
            abort_unless($this->canRemove($c,$hasInvites),422,$first?'ابتدا رویداد را متوقف کنید.':'رویداد دعوت فعال دارد. ابتدا رویداد را متوقف کنید یا تا پایان آن صبر کنید.');
            if (!$hasInvites) {
                $q->delete();
                return;
            }
            // Keep the campaign identity for outstanding links, rewards and historical reports.
            $rules=Campaigns::rules($c);
            if (ReferralRewards::enabled($rules) && $c->active) $rules['periods'][array_key_last($rules['periods'])][1]=time();
            $rules['removed_at']=time();
            $q->update(['active'=>false,'rules'=>json_encode($rules),'updated_at'=>now(),'revision'=>DB::raw('revision+1')]);
        },3);
        return ['ok'=>true];
    }

    public function index(Request $request)
    {
        $bot=$this->bot($request);
        $admin=$bot->owner_type==='admin';
        $preview=!$bot->exists;
        $costs=Campaigns::costs(false,$preview);
        $outstanding = DB::table('growth_contest_prizes as p')
            ->join('growth_campaigns as c', 'c.id', '=', 'p.campaign_id')
            ->where(['c.owner_id' => $bot->owner_id, 'c.setting_id' => $bot->id])
            ->whereNull('p.delivered_at')->distinct()->pluck('p.campaign_id')->flip();
        $contests = DB::table('growth_contest_entries')
            ->when($preview, fn ($q) => $q->whereRaw('1=0'))
            ->when(!$admin, fn ($q) => $q->where(['owner_id' => $bot->owner_id, 'setting_id' => $bot->id]))
            ->selectRaw('campaign_id, count(*) as invites, count(verified_at) as verified, count(distinct sender) as participants, sum(case when joined_at is not null and reward_due is not null then 1 else 0 end) as waiting')
            ->groupBy('campaign_id')->get()->keyBy('campaign_id');
        $stats=DB::table('growth_gifts')->when($preview,fn($q)=>$q->whereRaw('1=0'))->when(!$admin,fn($q)=>$q->where('setting_id',$bot->id)->where('owner_id',$bot->owner_id))
            ->selectRaw('campaign_id, '.self::METRICS)
            ->groupBy('campaign_id')->get()->keyBy('campaign_id');
        $wheelStats=Schema::hasTable(WheelRules::TABLE) ? WheelRules::report(DB::table(WheelRules::TABLE)
            ->when($preview,fn($q)=>$q->whereRaw('1=0'))
            ->when(!$admin,fn($q)=>$q->where(['setting_id'=>$bot->id,'owner_id'=>$bot->owner_id])),true) : [];
        $list=DB::table('growth_campaigns as c')->leftJoin('panel_users as u','u.id','=','c.owner_id')
            ->when($preview,fn($q)=>$q->where('c.setting_id',0),
                fn($q)=>$q->where(fn($real)=>$real->whereNull('c.setting_id')->orWhere('c.setting_id','>',0)))
            ->when(!$admin,fn($q)=>$q->where(fn($sub)=>$sub->where(['c.setting_id'=>$bot->id,'c.owner_id'=>$bot->owner_id])
                ->orWhere(fn($old)=>$old->whereNull('c.setting_id')->whereIn('c.id',$stats->keys()))))
            ->orderByDesc('c.id')->get(['c.*','u.name as seller','u.code','u.role']);
        $firstIds = $list->filter(fn ($c) => (Campaigns::rules($c)['kind'] ?? '') === 'first_purchase')->pluck('id');
        $firstStats = $used = [];
        if ($firstIds->isNotEmpty() && FirstPurchase::ready()) {
            $orders = FirstPurchase::orders(DB::table('growth_campaigns')->whereIntegerInRaw('id', $firstIds));
            $firstStats = FirstPurchase::report(clone $orders);
            $used = $orders->distinct()->pluck('first_campaign_id')->flip()->all();
        }
        $items=[];
        foreach ($list as $c) {
            $r=Campaigns::rules($c);
            if (isset($r['removed_at'])) continue;
            $contest = FriendContest::isContest($r);
            $wheel=($r['kind']??'')==='wheel';
            $first=($r['kind']??'')==='first_purchase';
            if (!$first && !$wheel && !$contest) $r=Campaigns::giftRules($r,$costs);
            $s = ($contest ? $contests : $stats)->get($c->id);
            $own=$c->setting_id==$bot->id && $c->owner_id==$bot->owner_id;
            $direct=(int)$c->role===1;
            $legacy=$c->setting_id===null;
            $report=array_intersect_key((array)$s,array_flip(['invites','trials','buyers','pending','rewards','bytes','partner_spent','granted','sponsor_spent','dns_days']));
            if ($admin) $report['spent']=$s->spent??0;
            if ($contest) {
                $report = ['invites' => $s->invites ?? 0, 'verified' => $s->verified ?? 0, 'participants' => $s->participants ?? 0];
            }
            if (ReferralRewards::enabled($r)) {
                $paid = $stats->get($c->id);
                $report += ['ref_senders'=>$s->participants??0, 'ref_verified'=>$s->verified??0, 'ref_waiting'=>$s->waiting??0,
                    'ref_paid'=>$paid->rewards??0, 'ref_gb'=>$paid->granted??0, 'ref_days'=>$paid->dns_days??0,
                    'ref_cost'=>$admin ? ($paid->spent??0) : ($paid->partner_spent??0)];
            }
            if ($legacy && ($r['service']??'')==='smartdns') {
                $report['dns_days']=($s->dns_days??0)+($s->granted??0);
                $report['granted']=0;
            }
            // Old live campaigns require explicit reactivation before lifting a spending cap.
            $review=!$preview && !$legacy && isset($r['budget']);
            unset($r['budget'],$r['count']);
            $active=(bool)$c->active && !$review;
            if ($wheel) $report=$wheelStats[$c->id]??[];
            if ($first) $report=$firstStats[$c->id]??[];
            $played=($report['wheel_spins']??0)>0;
            $ordered=$first && isset($used[$c->id]);
            $items[]=['id'=>$c->id,'title'=>$c->title,'active'=>$active,'revision'=>$c->revision,
                'scope'=>$legacy?'archive':($direct?'direct':'partners'),'review'=>$review,
                'own'=>$own,'legacy'=>$legacy,'can_remove'=>$own && !$outstanding->has($c->id) && $this->canRemove($c,$ordered || $played || ($s->invites??0)>0),
                'panel_code'=>$admin && !$direct && !$legacy ? $c->code : null,
                'seller'=>$legacy?'رویداد مشترک':($direct?'ادمین':(trim((string)$c->seller)?:($c->code?:'نماینده'))),
                'starts_at'=>$this->date($c->starts),'ends_at'=>$this->date($c->ends),
                'status'=>$legacy?'بایگانی':(time()>=$c->ends?'پایان یافته':(!$active?'متوقف':(time()<$c->starts?'زمان‌بندی شده':'در حال برگزاری'))),
                'kind'=>$r['kind'] ?? 'friends', 'mode'=>$r['mode']??'competition', 'criterion'=>$r['criterion']??null, 'ended'=>time()>=$c->ends,
                'discount_percent'=>$first ? $r['percent'] : null,
                'locked'=>$ordered || $played || $contest && (($s->invites ?? 0)>0 || isset($r['finalized_at'])),
                'rules'=>$own?array_diff_key($r, array_flip(['channel','periods'])):[],'stats'=>$report];
        }
        $public=array_intersect_key($costs,array_flip(Campaigns::CONDITIONS));
        return ['items'=>$items,'admin'=>$admin,'preview'=>$preview,'version'=>$costs['version'],'rates'=>$public,
            'first_catalog'=>app(UserBotOffers::class)->catalog($bot)->values()->all(),
            'wheel_catalog'=>array_values(WheelRules::catalog($bot)), 'join_enabled'=>(bool) FriendContest::channel($bot), 'prices'=>Campaigns::estimates($bot),'ready'=>Campaigns::available($bot)]
            +($admin?['costs'=>$costs]:[]);
    }

    public function costs(Request $request)
    {
        abort_unless($this->bot($request)->owner_type==='admin',403);
        $rules=['version'=>'required|integer',
            'minimum'=>'required|integer|min:0|max:10000',
            'link_hours'=>'required|integer|min:1|max:720'];
        $d=$request->validate($rules);
        $new=array_map('intval',array_intersect_key($d,array_flip(Campaigns::CONDITIONS)));
        DB::transaction(function()use($request,$d,$new){
            $preview=$request->boolean('preview');
            $old=Campaigns::costs(true,$preview);
            abort_unless($this->bot($request,true)->owner_type==='admin',403);
            abort_unless($old['version']==$d['version'],409,'تنظیمات تغییر کرده است. صفحه را تازه کنید.');
            $new['version']=$old['version']+1;
            DB::table('growth_settings')->updateOrInsert(['id'=>$preview?Campaigns::PREVIEW_SETTINGS:1],['costs'=>json_encode($new)]);
        },3);
        return ['ok'=>true];
    }

    private function wheelSlots(UserBotSetting $bot,array $slots): array
    {
        abort_unless(Schema::hasTable(WheelRules::TABLE),422,'ابتدا به‌روزرسانی پایگاه داده را انجام دهید');
        try {
            return WheelRules::resolve($bot,$slots);
        } catch (\DomainException $e) {
            abort(422,$e->getMessage());
        }
    }

    public function save(Request $request)
    {
        $contest = $request->input('kind') === 'contest';
        $schema = ['id'=>'nullable|integer','revision'=>'nullable|integer','kind'=>'required|in:friends,contest,wheel,first_purchase',
            'starts_at'=>'required|date_format:Y-m-d H:i','ends_at'=>'required|date_format:Y-m-d H:i|after:starts_at'];
        if ($request->input('kind')==='first_purchase') {
            $d = $request->validate($schema + ['percent'=>'required|integer|between:1,99',
                'tariff_scope'=>'required|in:all,single,selected','plan_keys'=>'present|array|list',
                'plan_keys.*'=>'required|string|distinct|max:80']);
            $r = ['kind'=>'first_purchase','percent'=>(int)$d['percent'],'tariff_scope'=>$d['tariff_scope'],
                'plan_keys'=>$d['tariff_scope']==='all' ? [] : $d['plan_keys']];
            abort_unless($this->timestamp($d['ends_at']) > time(),422,'زمان پایان رویداد گذشته است');
        } elseif ($request->input('kind')==='wheel') {
            $d=$request->validate($schema+['slots'=>'required|array|list|min:3|max:12',
                'slots.*'=>'array','slots.*.type'=>'required|in:traffic,account,empty','slots.*.chance'=>'required|numeric|gt:0|max:100',
                'slots.*.amount'=>'nullable|integer','slots.*.unit'=>'nullable|in:mb,gb','slots.*.gb'=>'nullable|integer','slots.*.tariff'=>'nullable|integer','slots.*.service'=>'nullable|string']);
            $r=['kind'=>'wheel'];
        } elseif ($contest && $request->input('mode') === 'reward') {
            $d = $request->validate($schema + ['criterion'=>'required|in:join,purchase',
                'reward'=>'required|integer|min:1|max:100', 'dns_reward'=>'required|integer|min:1|max:100']);
            $r = ['kind'=>'contest', 'mode'=>'reward', 'criterion'=>$d['criterion'], 'reward'=>(int)$d['reward'],
                'dns_reward'=>(int)$d['dns_reward'], 'periods'=>[]];
        } elseif ($contest) {
            $schema['mode']='sometimes|in:competition';
            $d = $request->validate($schema + [
                'criterion' => 'required|in:join,purchase',
                'threshold' => 'required|integer|min:1|max:10000000',
                'prizes' => 'required|array|size:3|list',
                'prizes.*' => 'required|integer|min:1|max:999999999999',
            ]);
            $r = ['kind'=>'contest', 'criterion'=>$d['criterion'], 'threshold'=>(int)$d['threshold'],
                'prizes'=>array_map('intval', $d['prizes']), 'periods'=>[]];
        } else {
            $ranges=['mb'=>10240,'hours'=>168,'reward'=>100,'dns_reward'=>100];
            foreach ($ranges as $key=>$max) $schema[$key]="required|integer|min:1|max:$max";
            $schema['link_hours']='sometimes|required|integer|min:1|max:720';
            $schema['minimum']='sometimes|required|integer|min:0|max:10000';
            $ranges+=array_flip(Campaigns::CONDITIONS);
            $d=$request->validate($schema);
            $r=array_map('intval',array_intersect_key($d,$ranges))+['kind'=>'friends','event_conditions'=>true];
        }
        $data=['title'=>match ($d['kind']) {
            'first_purchase'=>FirstPurchase::TITLE,'wheel'=>WheelRules::TITLE,
            'contest'=>FriendContest::TITLE,default=>'هدیه به دوستان',
        },'active'=>false,'rules'=>json_encode($r),'updated_at'=>now(),
            'starts'=>$this->timestamp($d['starts_at']),'ends'=>$this->timestamp($d['ends_at'])];
        DB::transaction(function()use($request,$d,$data){
            $defaults=Campaigns::costs(true,$request->boolean('preview'));
            $bot=$this->bot($request,true);
            if ($d['kind']==='first_purchase') {
                FirstPurchase::validate($bot, json_decode($data['rules'], true));
            }
            if ($d['kind']==='wheel') {
                $data['rules']=json_encode(['kind'=>'wheel','slots'=>$this->wheelSlots($bot,$d['slots'])],JSON_THROW_ON_ERROR);
            }
            $id=$d['id']??null;
            $q=Campaigns::owned($bot);
            if (!$id) {
                if ($d['kind']==='friends') {
                    $data['rules']=json_encode(Campaigns::giftRules(json_decode($data['rules'],true),$defaults));
                }
                DB::table('growth_campaigns')->insert($data+['setting_id'=>$bot->id,'owner_id'=>$bot->owner_id,'created_at'=>now()]);
                return;
            }
            $current=$q->where('id',$id)->where('revision',$d['revision']??0)->lockForUpdate()->first();
            abort_unless($current && !isset(Campaigns::rules($current)['removed_at']),409,'رویداد در دسترس نیست یا تغییر کرده است.');
            abort_if($current->ends<=time(),422,'زمان پایان رویداد گذشته است.');
            $rules = Campaigns::rules($current);
            if ($d['kind']==='friends') {
                $rules=Campaigns::giftRules($rules,$defaults);
                $updated=json_decode($data['rules'], true);
                $data['rules']=json_encode($updated+array_intersect_key($rules,array_flip(Campaigns::CONDITIONS)));
            }
            abort_unless(($rules['kind'] ?? 'friends') === $d['kind'], 422, 'نوع رویداد قابل تغییر نیست');
            abort_if($d['kind']==='first_purchase' && DB::table('user_bot_orders')->where('first_campaign_id',$id)->exists(),
                422,'پس از ثبت اولین سفارش امکان تغییر شرایط رویداد وجود ندارد');
            abort_if($d['kind']==='wheel' && DB::table(WheelRules::TABLE)->where('campaign_id',$id)->exists(),
                422,'پس از اولین چرخش امکان تغییر جوایز وجود ندارد');
            if (FriendContest::isContest($rules)) {
                abort_if(isset($rules['finalized_at']) || DB::table('growth_contest_entries')->where('campaign_id', $id)->exists(),
                    422, 'پس از اولین دعوت، شرایط رویداد قابل تغییر نیست');
                if (ReferralRewards::enabled($rules) || ($d['mode']??null)==='reward') {
                    DB::table('growth_contest_links')->where('campaign_id',$id)->delete();
                }
            }
            $q->update($data+['revision'=>DB::raw('revision+1')]);
        },3);
        return ['ok'=>true];
    }

    public function toggle(Request $request,int $id)
    {
        $d=$request->validate(['active'=>'required|boolean','revision'=>'required|integer','version'=>'required|integer']);
        // Keep the Telegram checks outside the campaign lock.
        $channel = null;
        if ($d['active']) {
            $bot = $this->bot($request);
            $candidate = Campaigns::owned($bot)->find($id);
            if ($candidate && $bot->exists && (Campaigns::rules($candidate)['criterion'] ?? '') === 'join') {
                $channel = FriendContest::channel($bot);
                abort_unless($channel, 422, 'ابتدا عضویت اجباری در کانال را در تنظیمات ربات فعال کنید');
                $check = app(UserBotSettingsController::class)->checkBotIsAdminInChannel($bot->bot_token, $channel);
                abort_unless($check['ok'], 422, $check['message']);
            }
        }
        DB::transaction(function()use($request,$d,$id,$channel){
            $costs=Campaigns::costs(true,$request->boolean('preview'));
            $bot=$this->bot($request,true);
            $q=Campaigns::owned($bot)->where(['id'=>$id,'revision'=>$d['revision']]);
            $c=$q->lockForUpdate()->first();
            abort_unless($c && !isset(Campaigns::rules($c)['removed_at']),409,'رویداد در دسترس نیست یا تغییر کرده است.');
            $rules=Campaigns::rules($c);
            $contest = FriendContest::isContest($rules);
            abort_if($c->ends<=time(),422,'زمان پایان رویداد گذشته است.');
            abort_if(isset($rules['finalized_at']), 422, 'نتایج این مسابقه ثبت شده است');
            if ($d['active']) {
                abort_unless($costs['version']==$d['version'],409,'شرایط رویداد تغییر کرده است، صفحه را تازه کنید');
                $wheel=($rules['kind']??'')==='wheel';
                abort_unless(!$bot->exists || ($wheel ? $bot->is_enabled : Campaigns::available($bot)),422,$wheel?'ابتدا ربات را فعال کنید':'ربات باید فعال باشد و امکان فروش به کاربر جدید داشته باشد.');
                if (($rules['kind']??'')==='first_purchase') {
                    FirstPurchase::validate($bot, $rules);
                    abort_if(Campaigns::owned($bot)->where('id','!=',$id)->where('active',true)->where('rules->kind','first_purchase')
                        ->where('starts','<',$c->ends)->where('ends','>',$c->starts)->exists(),
                        422,'در این بازه تخفیف اولین خرید دیگری برای این ربات فعال است');
                } elseif ($wheel) {
                    abort_if(Campaigns::owned($bot)->where('id','!=',$id)->where('active',true)->where('rules->kind','wheel')
                        ->where('starts','<',$c->ends)->where('ends','>',$c->starts)->exists(),
                        422,'برای این ربات در بازه انتخابی گردونه دیگری فعال است');
                    $rules['slots']=$this->wheelSlots($bot,$rules['slots']);
                    abort_unless(isset(Campaigns::estimates($bot)['traffic']),422,'تعرفه ترافیکی فعال پیدا نشد');
                } elseif ($contest) {
                    abort_if(Campaigns::owned($bot)->where('id', '!=', $id)->where('active', true)
                        ->where('rules->kind', 'contest')->where('starts', '<', $c->ends)->where('ends', '>', $c->starts)->exists(),
                        422, 'در این بازه رویداد معرفی به دوستان دیگری برای همین ربات فعال است');
                    if ($bot->exists) {
                        if (ReferralRewards::enabled($rules)) {
                            abort_unless(Campaigns::estimates($bot),422,'تعرفه فعال و قابل محاسبه در پنل پیدا نشد.');
                        } else abort_if(blank($bot->support_username), 422, 'ابتدا نام کاربری پشتیبانی را در تنظیمات ربات ثبت کنید');
                        if ($rules['criterion'] === 'join') {
                            abort_unless($channel && $channel === FriendContest::channel($bot)
                                && (($rules['channel'] ?? $channel) === $channel
                                    || !DB::table('growth_contest_entries')->where('campaign_id', $id)->exists()), 422, 'کانال عضویت اجباری تغییر کرده است');
                            $rules['channel'] = $channel;
                        }
                    }
                    if (!$c->active) {
                        $rules['periods'][] = [max(time(), $c->starts), null];
                    }
                } elseif ($bot->exists) {
                    abort_unless(Campaigns::estimates($bot),422,'تعرفه فعال و قابل محاسبه در پنل پیدا نشد.');
                }
            }
            if ($contest && $c->active && !$d['active']) {
                $rules['periods'][array_key_last($rules['periods'])][1] = time();
            }
            unset($rules['budget']);
            $q->update(['rules'=>json_encode($rules),'active'=>(bool)$d['active'],'revision'=>DB::raw('revision+1'),'updated_at'=>now()]);
        },3);
        return ['ok'=>true];
    }

    public function results(Request $request, int $id)
    {
        $bot = $this->bot($request);
        return DB::transaction(function () use ($bot, $id) {
            $query = DB::table('growth_campaigns')->where('rules->kind', 'contest')
                ->where('setting_id', $bot->exists ? '>' : '=', 0);
            if ($bot->owner_type !== 'admin') {
                $query->where(['setting_id' => $bot->id, 'owner_id' => $bot->owner_id]);
            }
            $campaign = $query->lockForUpdate()->find($id);
            abort_unless($campaign && !isset(Campaigns::rules($campaign)['removed_at']), 404);
            $rules = Campaigns::rules($campaign);
            abort_if(ReferralRewards::enabled($rules), 422, 'رویداد پاداشی رتبه‌بندی ندارد.');
            $own = $campaign->setting_id == $bot->id && $campaign->owner_id == $bot->owner_id;
            if (time() >= $campaign->ends) {
                FriendContest::syncSales($campaign);
            }
            $leaders = FriendContest::leaders($campaign);
            $digest = hash('sha256', json_encode($leaders));
            // Resolve display names only after computing the immutable ranking digest.
            if ($own && $leaders) {
                $names = DB::table('user_bot_sessions')->where('setting_id', $campaign->setting_id)
                    ->whereIn('telegram_chat_id', array_map('strval', array_column($leaders, 'sender')))
                    ->whereColumn('telegram_chat_id', 'telegram_user_id')->pluck('telegram_username', 'telegram_chat_id');
                $leaders = array_map(function ($leader) use ($names) {
                    $row = (array) $leader;
                    $name = ltrim(trim((string) $names->get($row['sender'])), '@');
                    $row['username'] = preg_match('/^[a-zA-Z0-9_]{1,32}$/D', $name) ? $name : null;
                    return $row;
                }, $leaders);
            } elseif (!$own) {
                $leaders = array_map(fn ($row) => array_diff_key((array)$row, ['sender' => true]), $leaders);
            }
            $entries = DB::table('growth_contest_entries')->where('campaign_id', $id);
            return [
                'criterion' => $rules['criterion'], 'threshold' => $rules['threshold'], 'prizes' => $rules['prizes'],
                'ended' => time() >= $campaign->ends, 'finalized' => isset($rules['finalized_at']),
                'revision' => $campaign->revision, 'digest' => $digest, 'leaders' => $leaders,
                'verified' => (clone $entries)->whereNotNull('verified_at')->count(),
                'invites' => $entries->count(),
            ];
        }, 3);
    }

    public function decide(Request $request, int $id)
    {
        $data = $request->validate([
            'action' => 'required|in:finalize,deliver', 'revision' => 'required|integer',
            'digest' => 'required_if:action,finalize|string|size:64',
            'place' => 'required_if:action,deliver|integer|between:1,3',
        ]);
        return DB::transaction(function () use ($request, $data, $id) {
            $bot = $this->bot($request, true);
            $campaign = Campaigns::owned($bot)->where('rules->kind', 'contest')->lockForUpdate()->find($id);
            abort_unless($campaign && $campaign->ends <= time(), 422, 'مسابقه هنوز به پایان نرسیده است');
            $rules = Campaigns::rules($campaign);
            abort_if(ReferralRewards::enabled($rules), 422, 'رویداد پاداشی رتبه‌بندی ندارد.');
            abort_if(isset($rules['removed_at']) || $data['revision'] != $campaign->revision, 409, 'نتایج را دوباره باز کنید');
            if ($data['action'] === 'deliver') {
                abort_unless(isset($rules['finalized_at']), 422, 'ابتدا نتیجه نهایی را تأیید کنید');
                $prize = DB::table('growth_contest_prizes')->where(['campaign_id' => $id, 'place' => $data['place']])->first();
                abort_unless($prize, 404);
                if (DB::table('growth_contest_prizes')->where('id', $prize->id)->whereNull('delivered_at')->update(['delivered_at'=>now()])) {
                    \App\Services\Growth\ContestNotices::delivered($campaign->id,$prize->sender);
                }
            } elseif (!isset($rules['finalized_at'])) {
                FriendContest::syncSales($campaign);
                $leaders = FriendContest::leaders($campaign);
                abort_unless(hash_equals(hash('sha256', json_encode($leaders)), $data['digest']), 409, 'رتبه‌ها تغییر کرده‌اند، نتایج را دوباره بررسی کنید');
                if ($leaders) {
                    abort_unless($bot->is_enabled && filled($bot->support_username), 422,
                        'برای ارسال نتیجه به برندگان، ربات را فعال و نام کاربری پشتیبانی را ثبت کنید');
                }
                foreach ($leaders as $leader) {
                    DB::table('growth_contest_prizes')->insert(['campaign_id' => $id] + $leader);
                }
                \App\Services\Growth\ContestNotices::snapshot($campaign);
                $rules['finalized_at'] = time();
                DB::table('growth_campaigns')->where('id', $id)->update([
                    'rules' => json_encode($rules), 'active' => false, 'revision' => $campaign->revision + 1, 'updated_at' => now(),
                ]);
            }
            return ['ok' => true];
        }, 3);
    }
}

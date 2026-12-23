<?php

namespace App\Services\Growth;

use App\Models\{UserBotSetting,UserBotSession,UserBotOrder};
use App\Services\{PanelAccountOwnership,SubscriptionReservationService};
use App\Services\UserBot\UserBotTelegram;
use Illuminate\Support\Facades\{DB,Schema,Log};

final class GiftSettlement
{
    public function purchased(int $setting,int $session): void
    {
        if (!Schema::hasTable('growth_gifts')) return;
        $id=DB::table('growth_gifts')->where(['setting_id'=>$setting,'recipient'=>$session,'state'=>'trial'])->value('id');
        if ($id) DB::transaction(fn()=> $this->check($id,true),3);
    }

    // Reconcile committed orders, regardless of the payment/approval channel.
    public function run(): void
    {
        if (!Schema::hasTable('growth_gifts')) return;
        if (Schema::hasColumn('growth_contest_entries', 'reward_due')) {
            ReferralRewards::run();
        }
        foreach (DB::table('growth_gifts')->where('next_check','<=',time())->where('state','!=','claimed')->orderBy('next_check')->limit(120)->pluck('id') as $id) {
            try {
                DB::transaction(fn()=> $this->check($id),3);
            } catch (\Throwable $e) {
                DB::table('growth_gifts')->where('id',$id)->where('next_check','<=',time())->update(['next_check'=>time()+300]);
                Log::warning('growth.check',['id'=>$id,'type'=>$e::class]);
            }
        }
        // Never contact Telegram inside a wallet or checkout transaction.
        $notices=DB::table('growth_gifts')->whereNull('notified')
            ->where(fn($q)=>$q->where('state','ready')->orWhere(fn($q)=>$q->where('state','claimed')->where('next_check','<=',time())))
            ->where(fn($q)=>$q->whereNull('claim_by')->orWhere('claim_by','>',time()))
            ->orderBy('updated_at')->limit(6)->get();
        foreach ($notices as $g) $this->notify($g);
    }

    private function sender(object $g): ?array
    {
        $bot=UserBotSetting::where('owner_id',$g->owner_id)->where('is_enabled',1)->find($g->setting_id);
        $s=UserBotSession::where('setting_id',$g->setting_id)->find($g->sender);
        if (!$bot || !$s || $s->telegram_user_id!=$s->telegram_chat_id || !$s->telegram_user_id ||
            Gifts::key($s)!==$g->sender_key) return null;
        return [$bot,$s];
    }

    public function notify(object $g,?UserBotTelegram $api=null): void
    {
        if (!in_array($g->state,['claimed','ready'],true)) return;
        $notice=DB::table('growth_gifts')->where('id',$g->id)->where('state',$g->state);
        $stamp=time();
        if (!(clone $notice)->whereNull('notified')->update(['notified'=>$stamp]+($g->state==='claimed'?['next_check'=>null]:[]))) return;
        try {
            $sender=$this->sender($g);
            if (!$sender) throw new \RuntimeException('Inactive sender');
            [$bot,$s]=$sender;
            [$message,$rows]=GiftBot::notification($g);
            ($api??new UserBotTelegram($bot->bot_token))->sendMessage($s->telegram_chat_id,$message,$rows ? GiftBot::buttons($rows) : null);
        } catch (\Throwable $e) {
            (clone $notice)->where('notified',$stamp)->update(['notified'=>null,'updated_at'=>now()]+($g->state==='claimed'?['next_check'=>time()+300]:[]));
            Log::warning('growth.notice',['id'=>$g->id,'type'=>$e::class]);
        }
    }

    private function update(object $g,array $values): void
    {
        DB::table('growth_gifts')->where('id',$g->id)->update($values+['updated_at'=>now()]);
    }

    private function finish(object $g,string $state,int $spent,array $extra=[]): void
    {
        $snap=json_decode($g->snapshot,true);
        [$share,$sponsor]=Campaigns::charges($snap,$state);
        Gifts::wallet($g->owner_id,$g->id,$g->partner_cost-$share);
        $this->update($g,$extra+['state'=>$state,'spent'=>$spent,'reserved'=>empty($snap['pay_as_used'])?$spent:0,'sponsored'=>$sponsor,'sponsor_spent'=>$sponsor,'partner_cost'=>$share,'partner_spent'=>$share,'next_check'=>null]);
    }

    private function first(object $g): ?UserBotOrder
    {
        $session=UserBotSession::where('setting_id',$g->setting_id)->find($g->recipient);
        if (!$session || !$session->telegram_user_id || $session->telegram_user_id!=$session->telegram_chat_id
            || $g->recipient_key!==Gifts::key($session)) return null;
        return UserBotOrder::where(['setting_id'=>$g->setting_id,'session_id'=>$g->recipient])
            ->where('order_type','!=','store')->whereNotNull('payment_confirmed_at')->where('amount','>',0)->where('status','done')
            ->orderBy('payment_confirmed_at')->orderBy('id')->first();
    }

    // A completed but ineligible purchase is distinct from an invalidated invitation.
    private function rejection(object $g,?UserBotOrder $o): ?string
    {
        if (!$o || $o->setting_id!=$g->setting_id || $o->session_id!=$g->recipient
            || $o->id<=$g->not_before_order || ($g->deadline!==null && $o->created_at->timestamp>$g->deadline)
            || !empty($o->payload['refunded']) || !empty($o->payload['reservation_cancelled'])) return 'void';
        if (!UserBotSetting::where('owner_id',$g->owner_id)->whereKey($g->setting_id)->exists()) return 'void';
        $owner=DB::table('panel_users')->find($g->owner_id);
        if (!$owner || $owner->banned) return 'void';
        $renew=$o->order_type==='renew_account' && $o->target_user_id==$g->trial_id
            && !empty(json_decode($g->snapshot,true)['referral_v2']);
        if ($o->order_type==='buy_traffic' || ($o->order_type==='renew_account' && !$renew)) return 'excluded';
        if (!$renew && ($o->order_type!=='buy_account' || !empty($o->payload['reserved']))) return 'void';
        $buyer=DB::table('v2_user')->find($o->target_user_id);
        if (!$buyer || $buyer->banned || !PanelAccountOwnership::unambiguous($buyer->email,$owner)) return 'void';
        return $o->offer_id ? 'excluded' : null;
    }

    private function check(int $id,bool $purchase=false): void
    {
        $g=DB::table('growth_gifts')->lockForUpdate()->find($id);
        if (!$g || $g->state==='claimed' || ($purchase ? $g->state!=='trial' : (!$g->next_check || $g->next_check>time()))) return;
        $snap=json_decode($g->snapshot,true);
        $r=$snap['rules'];
        $a=$snap['amounts'];
        if (!empty($g->referral_entry_id)) {
            if (!ReferralRewards::valid($g)) {
                DB::table('growth_contest_entries')->where(['id'=>$g->referral_entry_id,'campaign_id'=>$g->campaign_id,
                    'setting_id'=>$g->setting_id,'owner_id'=>$g->owner_id])->update(['verified_at'=>null]);
                $this->finish($g,'void',0);
            } elseif ($g->state==='ready') {
                $this->route($g);
            } else {
                $this->allocate($g,$snap);
            }
            return;
        }
        if ($g->state==='issued') {
            if ($g->expires<=time()) $this->finish($g,'expired',0);
            return;
        }
        $trial=DB::table('v2_user')->find($g->trial_id);
        if ($trial && $trial->account_plan_key==='test' && $trial->created_at==$g->activated && $r['service']!=='smartdns') {
            $this->update($g,['trial_used'=>max($g->trial_used,min($r['mb']*1048576,$trial->u+$trial->d))]);
        }
        if ($g->state==='ready' && $g->claim_by!==null && time()>=$g->claim_by) {
            $this->finish($g,'lapsed',$a['max']-$a['reward']);
            return;
        }
        $order=$this->first($g);
        if ($g->state==='trial' && !$order) {
            if ($g->deadline===null) {
                // Infrequent recovery for missed post-commit events on open-ended referrals.
                $this->update($g,['next_check'=>time()+($g->activated+86400>time()?3600:86400)]);
                return;
            }
            // Preserve the original payment window of a purchase started in time.
            $open=DB::table('user_bot_orders')->where(['setting_id'=>$g->setting_id,'session_id'=>$g->recipient])->where('order_type','!=','store')->where('id','>',$g->not_before_order)
                ->where('created_at','<=',date('Y-m-d H:i:s',$g->deadline))
                ->whereNotIn('status',['done','expired','cancelled','failed','invalid','rejected'])->exists();
            if (time()>$g->deadline && (!$open || time()>$g->deadline+7*86400)) $this->finish($g,'closed',$a['trial']);
            else $this->update($g,['next_check'=>time()+300]);
            return;
        }
        $rejection=$g->order_id && $g->order_id!=$order?->id ? 'void' : $this->rejection($g,$order);
        if ($rejection!==null) {
            $this->finish($g,$rejection,$a['trial'],['revenue'=>0,'commission'=>0,'base_cost'=>0]);
            return;
        }
        if ($g->state==='ready') {
            if (!empty($snap['referral_v2'])) $this->route($g);
            else $this->update($g,['next_check'=>min($g->claim_by,time()+1800)]);
            return;
        }
        if ($g->state==='trial') {
            // A cancellable renewal becomes final when the purchased plan activates.
            if ($order->order_type==='renew_account' && !empty($order->payload['reserved'])) {
                $state=DB::table('speedbox_subscription_reservations')->where('bot_order_id',$order->id)
                    ->where('user_id',$g->trial_id)->value('state');
                if ($state==='reserved' || $state==='activating') {
                    $this->update($g,['next_check'=>time()+300]);
                    return;
                }
                if ($state!=='activated') {
                    $this->finish($g,'void',$a['trial']);
                    return;
                }
            }
            $u=DB::table('v2_user')->find($order->target_user_id);
            if ($order->order_type==='renew_account') {
                // Use the purchased quota, excluding any previous balance carried over.
                $paid=$order->payload['subscription_purchase_snapshot']['update']??null;
                if ($paid) $u=(object)array_replace((array)$u,$paid);
            }
            $plan=collect($snap['plans'])->first(fn($p)=>$p['group_id']==$u->account_tariff_group_id
                && $p['plan_key']===$u->account_plan_key && $p['plan_id']==$u->plan_id && ($p['service_type']??'v2ray')===($u->service_type??'v2ray'));
            $owner=DB::table('panel_users')->find($g->owner_id);
            $direct=(int)$owner->role===1;
            $tx=DB::table('panel_transactions')->where('panel_user_id',$owner->id)->where('status','success')
                ->find($order->payload['transaction_id']??0);
            $income=$direct?(int)$order->amount:(int)($tx->amount??0);
            $size=$u->account_plan_key==='volume_gig'?(int)$order->traffic_gb:$u->transfer_enable/Campaigns::GB;
            $financials=GiftPurchase::assess($g,$owner,$income,$size,$u->service_type??'v2ray');
            if (!$plan || !$financials) {
                $this->finish($g,'excluded',$a['trial']);
                return;
            }
            if (!empty($snap['pay_as_used'])) {
                $this->allocate($g,$snap,$financials+['order_id'=>$order->id,'release_at'=>time()]);
                return;
            }
            $release=max($order->approved_at?->timestamp??time(),$order->payment_confirmed_at->timestamp)+86400*$r['hold'];
            $this->update($g,$financials+['state'=>'pending','order_id'=>$order->id,
                'partner_spent'=>Campaigns::charges($snap,'pending')[0],'sponsor_spent'=>Campaigns::charges($snap,'pending')[1],
                'spent'=>$a['max']-$a['reward'],'release_at'=>$release,'next_check'=>min(time()+1800,$release)]);
            return;
        }
        if ($g->state==='pending' && time()>=$g->release_at) {
            if (!empty($snap['pay_as_used'])) {
                $this->allocate($g,$snap);
                return;
            }
            $this->update($g,['state'=>'ready','claim_by'=>time()+30*86400,'next_check'=>time()+3600]);
        } else $this->update($g,['next_check'=>time()+1800]);
    }

    // Called with the invitation locked. Only the incremental reward is due.
    private function allocate(object $g,array $snap,array $extra=[]): void
    {
        [$share,$sponsor]=Campaigns::charges($snap,'ready');
        $due=$share-$g->partner_cost;
        if ($due>0) {
            $owner=DB::table('panel_users')->lockForUpdate()->find($g->owner_id);
            if (!$owner || $owner->credit<$due) {
                $this->update($g,$extra+['state'=>'pending','next_check'=>time()+300]);
                return;
            }
        }
        if ($due>=0) Gifts::wallet($g->owner_id,$g->id,-$due,'gift_reward',Gifts::grantMeta($snap['rules']));
        if (!empty($g->referral_entry_id)) $extra['release_at']=time();
        $new=!empty($snap['referral_v2']);
        $this->update($g,$extra+['state'=>'ready','claim_by'=>$new?null:time()+30*86400,'next_check'=>time()+3600,'notified'=>null,
            'spent'=>$snap['amounts']['max'],'partner_cost'=>$share,'partner_spent'=>$share,
            'sponsored'=>$sponsor,'sponsor_spent'=>$sponsor]);
        if ($new) $this->route(DB::table('growth_gifts')->find($g->id));
    }

    /** @return array{0:\Illuminate\Support\Collection,1:?string} Eligible accounts and the reason for waiting. */
    public static function destinations(UserBotSetting $bot,UserBotSession $s,?string $service): array
    {
        $reservations=app(SubscriptionReservationService::class);
        $blocked=[];
        $targets=Gifts::owned($bot,$s,$service,$service===null)->filter(function($entry)use($reservations,&$blocked){
            $u=$entry->user;
            try {
                $reservations->assertAvailable($u);
            } catch (\DomainException) {
                $blocked[$reservations->current($u->id)?'reservation':'order']=true;
                return false;
            }
            if (($u->service_type??'v2ray')!=='smartdns' && $reservations->periodic($u) && ($u->next_reset_at??0)<=time()+86400) {
                $blocked['reset']=true;
                return false;
            }
            return true;
        });
        if ($targets->isNotEmpty()) return [$targets,null];
        return [$targets,count($blocked)>1?'temporary':(array_key_first($blocked)??'account')];
    }

    private function route(object $g): void
    {
        $sender=$this->sender($g);
        $r=json_decode($g->snapshot,true)['rules'];
        [$targets,$reason]=$sender?self::destinations($sender[0],$sender[1],$r['service']):[collect(),'account'];
        if ($targets->count()===1) {
            $this->claim($sender[0],$sender[1],$g->id,$targets->keys()->first());
            return;
        }
        // Keep the entitlement open. Re-notify only when the available action changes.
        $snap=json_decode($g->snapshot,true);
        $waiting=$targets->isEmpty();
        $change=['next_check'=>time()+($waiting?900:21600)];
        $changed=($snap['awaiting_account']??null)!==$waiting;
        if ($changed || ($snap['waiting_reason']??null)!==$reason) {
            $snap['awaiting_account']=$waiting;
            $snap['waiting_reason']=$reason;
            $change['snapshot']=json_encode($snap,JSON_THROW_ON_ERROR);
            if ($changed) $change['notified']=null;
        }
        $this->update($g,$change);
    }

    public function claim(UserBotSetting $bot,UserBotSession $s,int $id,int $account): object
    {
        return DB::transaction(function()use($bot,$s,$id,$account){
            $g=Gifts::history($s)->where('owner_id',$bot->owner_id)->lockForUpdate()->find($id);
            Campaigns::require($g && $g->setting_id==$bot->id && $g->sender_key===Gifts::key($s)
                && $g->state==='ready' && ($g->claim_by===null || $g->claim_by>time()),'این پاداش قابل دریافت نیست.');
            if (!empty($g->referral_entry_id)) {
                Campaigns::require(ReferralRewards::valid($g));
            } else {
                $order=UserBotOrder::lockForUpdate()->find($g->order_id);
                Campaigns::require($order && $order->status==='done' && $order->payment_confirmed_at && $order->amount>0 && $this->rejection($g,$order)===null && $this->first($g)?->id===$order->id);
            }
            $r=json_decode($g->snapshot,true)['rules'];
            $u=DB::table('v2_user')->lockForUpdate()->find($account);
            Campaigns::require($u && Gifts::owned($bot,$s,$r['service'])->has($account),'لطفاً یکی از اکانت‌های فعال خود را برای این سرویس انتخاب کنید.');
            $reservations=app(SubscriptionReservationService::class);
            $reservations->assertAvailable($u);
            Campaigns::require(!$reservations->current($account),'ابتدا منتظر فعال شدن رزرو بمانید.');
            if ($r['service']==='smartdns') {
                $change=['expired_at'=>$u->expired_at+86400*$r['reward']];
            } else {
                Campaigns::require(!$reservations->periodic($u) || ($u->next_reset_at??0)>time()+86400,
                    'در ۲۴ ساعت پایانی چرخه مصرف، پاداش را بعد از بازنشانی دریافت کنید.');
                $change=['transfer_enable'=>$u->transfer_enable+$r['reward']*Campaigns::GB];
            }
            DB::table('v2_user')->where('id',$account)->update($change+['updated_at'=>time()]);
            Gifts::delivered($g,$account,$r);
            $this->finish($g,'claimed',$g->reserved?:$g->spent,(!empty($g->referral_entry_id) ? ['referral_paid_at'=>now()] : []) + ['notified'=>null,'next_check'=>time(),'claimed_on'=>$account,'granted'=>$r['service']==='smartdns'?0:$r['reward'],'dns_days'=>$r['service']==='smartdns'?$r['reward']:0]);
            return DB::table('growth_gifts')->find($id);
        },3);
    }
}

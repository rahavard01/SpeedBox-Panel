<?php

namespace App\Services\Store;

use App\Models\{SupportTicket, SupportTicketMessage};
use App\Services\SupportTicketTelegramNotifier;
use Illuminate\Support\Facades\DB;

final class SupportDelivery
{
    const WAITING = ['ready','sent','failed'];

    public static function resellerSupply(object $o): bool
    {
        return $o->kind==='support' && $o->setting_id && $o->debit;
    }

    public static function onHold(object $order): bool
    {
        return $order->kind==='support' && in_array($order->supply_state,['requested','not_supplied'],true);
    }

    public static function pending(int $user, bool $admin): int
    {
        return DB::table('store_orders')->where('kind','support')
            ->whereIn('state',self::WAITING)->whereNotNull('paid_at')->whereNull('delivered_at')
            ->where(function ($q) use ($admin,$user) {
                $q->where(fn($bot)=>$bot->whereNotNull('setting_id')->where('owner_id',$user)->where('debit',!$admin));
                if ($admin) {
                    $q->orWhereNull('setting_id')->orWhere('supply_state','requested');
                } else {
                    $q->where(fn($s)=>$s->whereNull('supply_state')->orWhere('supply_state','supplied'));
                }
            })
            ->count();
    }

    public static function manages(object $order, object $user): bool
    {
        $admin=(int)$user->role===1;
        if (!$order->setting_id) return $admin;
        return (int)$order->owner_id===(int)$user->id && (bool)$order->debit===!$admin;
    }

    // The caller holds the order lock (or has just inserted the order).
    public static function ticket(object $order): int
    {
        if ($order->ticket_id) return $order->ticket_id;
        do {
            $number=random_int(10000,99999);
        } while (SupportTicket::where('ticket_number',$number)->exists());
        $code=$order->order_code ?: 'SB-'.$order->id;
        $ticket=SupportTicket::create([
            'user_id'=>$order->owner_id,'ticket_number'=>$number,
            'subject'=>"دریافت {$order->title} - {$code}",
            'priority'=>'normal','status'=>'open','last_message_at'=>now(),
        ]);
        SupportTicketMessage::create([
            'ticket_id'=>$ticket->id,'sender_id'=>$order->owner_id,'sender_role'=>'user',
            'message'=>"درخواست دریافت محصول خریداری‌شده\nمحصول: {$order->title}\nشماره سفارش: {$code}\nتعداد: {$order->quantity}",
            'is_read_by_user'=>true,'is_read_by_admin'=>false,
        ]);
        DB::table('store_orders')->where('id',$order->id)->update(['ticket_id'=>$ticket->id]);
        DB::afterCommit(fn()=>app(SupportTicketTelegramNotifier::class)->notifyAdminsNewTicket($ticket));
        return $ticket->id;
    }

    public static function handle(int $id, object $user, string $action): array
    {
        return DB::transaction(function () use ($id,$user,$action) {
            $o=DB::table('store_orders')->lockForUpdate()->find($id);
            $admin=(int)$user->role===1;
            abort_unless($o && $o->kind==='support' && ($admin || $o->owner_id==$user->id),404);
            $decision=in_array($action,['supplied','not_supplied'],true);
            if ($decision) {
                abort_unless($admin && self::resellerSupply($o) && $o->owner_id!=$user->id,403);
            } else {
                abort_unless(self::manages($o,$user),403);
                if ($action!=='deliver') abort_unless(!$admin && self::resellerSupply($o),403);
            }
            Store::check($o->paid_at && !$o->delivered_at && in_array($o->state,self::WAITING,true),
                'این سفارش در انتظار تحویل نیست.');
            // This transition shares the order lock with delivery and wallet refunds.
            if ($action==='request_cancel') {
                Store::check($o->supply_state===null,'وضعیت تأمین این سفارش تغییر کرده است.');
                DB::table('store_orders')->where('id',$id)->update([
                    'supply_state'=>'requested','supply_request_at'=>now(),'updated_at'=>now(),
                ]);
                return ['ok'=>true];
            }
            if ($decision) {
                Store::check($o->supply_state==='requested' ||
                    ($action==='supplied' && $o->supply_state===null && $o->ticket_id),
                    'درخواست قابل بررسی نیست.');
                DB::table('store_orders')->where('id',$id)->update([
                    'supply_state'=>$action,'supply_decided_by'=>$user->id,
                    'supply_decision_at'=>now(),'updated_at'=>now(),
                ]);
                return ['ok'=>true];
            }
            Store::check(!self::onHold($o),
                'برای این سفارش درخواست لغو تأمین ثبت شده است.');
            if ($action==='ticket') {
                Store::check(!$o->supply_state,'تأمین این سفارش قبلاً ثبت شده است.');
                return ['ticket_id'=>self::ticket($o)];
            }
            abort_unless($action==='deliver',422);
            Store::set($id,'opened',[
                'delivered_by'=>$user->id,'delivery_actor'=>($admin?'ادمین':'نماینده').' '.($user->code ?: $user->id),
                'delivered_at'=>now(),
            ]);
            return ['notify'=>(bool)$o->setting_id];
        },3);
    }
}

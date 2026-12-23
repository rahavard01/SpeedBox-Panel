<?php

namespace App\Services\Store;

use App\Models\{UserBotOrder, UserBotSetting};
use Illuminate\Support\Facades\{Crypt, DB};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class Store
{
    // An unlimited listing can supply the maximum quantity in one checkout.
    public const MAX_QUANTITY = 50;
    const OPEN = ['ready','sent','failed','requested','opened'];
    const RESERVED = ['pending','checkout','receipt','review'];

    public static function check($condition, string $message): void
    {
        if (!$condition) throw ValidationException::withMessages(['store' => $message]);
    }

    public static function botId(UserBotSetting $bot): string
    {
        return explode(':', (string) $bot->bot_token, 2)[0];
    }

    public static function history(UserBotSetting $bot, string $chat)
    {
        return DB::table('store_orders')->where(['setting_id'=>$bot->id,'bot_id'=>self::botId($bot),
            'owner_id'=>$bot->owner_id,'chat'=>$chat]);
    }

    public static function catalog(bool $partner, ?UserBotSetting $bot = null, bool $listing = false, ?int $viewer = null, bool $forSale = false)
    {
        $q = DB::table('store_models as m')->join('store_products as p','p.id','=','m.product_id')
            ->select('p.id as product_id','p.category','p.title','p.kind','p.description','p.position',
                'p.capacity','p.threshold','p.active','p.partners','p.revision','m.id','m.cost')
            ->whereNull('p.deleted_at')
            ->selectRaw("case when p.kind='support' then coalesce(p.capacity,".self::MAX_QUANTITY.")
                else (select count(*) from store_units su where su.model_id=m.id and su.order_id is null and su.blocked=0) end as stock");
        if (!$partner || $listing) $q->addSelect('p.instructions');
        if ($partner || $listing) {
            $q->where('p.active',1)->where('m.active',1);
            if ($partner) {
                $owner = $bot?->owner_id ?? $viewer;
                $sale = $forSale || $bot !== null;
                $flag = $sale ? 'p.sale_partners' : 'p.partners';
                $table = $sale ? 'store_product_sale_access' : 'store_product_access';
                $q->where(fn($access)=>$access->where($flag,1)
                    ->orWhereExists(fn($ids)=>$ids->from($table)
                        ->whereColumn('product_id','p.id')->where('partner_id',$owner)));
            }
        }
        if ($bot) {
            $q->leftJoin('store_prices as s',fn($j)=>$j->on('s.model_id','=','m.id')->where('s.setting_id',$bot->id))
                ->addSelect('s.price','s.description as custom','s.enabled','s.cost as quoted');
            if ($listing) $q->where('s.enabled',1)->where('s.price','>',0)->whereColumn('s.cost','m.cost');
        }
        return $q->orderBy('p.position')->orderBy('p.id')->orderBy('m.id');
    }

    // Direct purchases use panel permissions, independent of customer bot listings.
    public static function directCatalog(object $user)
    {
        return self::catalog((int)$user->role !== 1, null, false, $user->id)
            ->where('p.active',1)->where('m.active',1);
    }

    public static function listing(UserBotSetting $bot)
    {
        if (!$bot->is_enabled || !DB::table('store_channels')->where(['setting_id'=>$bot->id,
            'bot_id'=>self::botId($bot)])->exists()) return collect();
        return self::catalog($bot->owner_type !== 'admin',$bot,true)
            ->when(blank($bot->support_username),fn($q)=>$q->where('p.kind','!=','support'))->get();
    }

    public static function available(int $id)
    {
        return DB::table('store_units')->where('model_id',$id)->whereNull('order_id')->where('blocked',false);
    }

    private static function allocate(object $o): bool
    {
        if ($o->kind==='support') {
            if (!$o->capacity_reserved) return true;
            return DB::table('store_products')->where('id',self::productId($o))
                ->where('capacity','>=',$o->quantity)->decrement('capacity',$o->quantity)===1;
        }
        $ids = self::available($o->model_id)->orderBy('id')->limit($o->quantity)->lockForUpdate()->pluck('id');
        if ($ids->count() !== (int)$o->quantity) return false;
        DB::table('store_units')->whereIn('id',$ids)->update(['order_id'=>$o->id]);
        return true;
    }

    private static function productId(object $o): int
    {
        return DB::table('store_models')->where('id',$o->model_id)->value('product_id');
    }

    private static function release(object $o): void
    {
        if ($o->capacity_reserved) {
            DB::table('store_products')->where('id',self::productId($o))->whereNotNull('capacity')
                ->increment('capacity',$o->quantity);
        } elseif ($o->kind!=='support') {
            DB::table('store_units')->where('order_id',$o->id)->update(['order_id'=>null]);
        }
    }

    private static function wallet(object $o, bool $refund = false, ?object $actor = null, bool $viaTelegram = false): bool
    {
        if (!$o->debit && $o->setting_id) return true;
        $personalAdmin = !$o->debit && !$o->setting_id;
        self::check(!$personalAdmin || $o->cost==0,'مبلغ سفارش نامعتبر است.');
        $u = DB::table('panel_users')->lockForUpdate()->find($o->owner_id);
        if (!$u || (!$refund && ($u->banned || (!$personalAdmin && $u->credit < $o->cost)))) return false;
        $after = (int)$u->credit + ($refund ? $o->cost : -$o->cost);
        $type = $refund ? 'store_refund' : ($o->setting_id ? 'store_bot' : 'store_purchase');
        DB::table('panel_transactions')->insert([
            'panel_user_id'=>$u->id,'type'=>$type,'direction'=>$refund?'credit':'debit','status'=>'success',
            'amount'=>$o->cost,'balance_before'=>$u->credit,'balance_after'=>$after,'quantity'=>$o->quantity,'currency'=>'IRT',
            'performed_by_role'=>$refund?((int)$actor->role===1?'admin':'user'):(($viaTelegram || $o->setting_id)?'telegram_bot':($personalAdmin?'admin':'user')),
            'performed_by_id'=>$refund ? $actor->id : ($o->setting_id ? null : $o->owner_id),
            'reference_type'=>'store_order','reference_id'=>$o->id,'idempotency_key'=>"{$type}:{$o->id}",
            'meta'=>json_encode(['source'=>$viaTelegram?'partner_bot':($o->setting_id?'user_bot':'panel'),'store_order'=>$o->id,'product'=>$o->title,'user_bot_order_code'=>$o->order_code,'payment_method'=>$o->payment_method],JSON_UNESCAPED_UNICODE),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        if (!$personalAdmin) DB::table('panel_users')->where('id',$u->id)->update(['credit'=>$after,'updated_at'=>now()]);
        return true;
    }

    public static function set(int $id, string $state, array $extra=[]): void
    {
        DB::table('store_orders')->where('id',$id)->update(['state'=>$state,'updated_at'=>now()]+$extra);
    }

    public static function reserve(int $owner, int $model, int $qty, int $cost, string $key,
        ?string $note=null, ?UserBotSetting $bot=null, ?string $chat=null, ?UserBotOrder $payment=null, bool $viaTelegram=false): object
    {
        if (!$bot) self::expire();
        return DB::transaction(function () use($owner,$model,$qty,$cost,$key,$note,$bot,$chat,$payment,$viaTelegram) {
            $m = DB::table('store_models')->lockForUpdate()->find($model);
            self::check($m && $qty >= 1 && $qty <= self::MAX_QUANTITY, 'محصول یا تعداد معتبر نیست.');
            $prior = DB::table('store_orders')->where('request_key',$key)->lockForUpdate()->first();
            if ($prior) {
                self::check($prior->owner_id==$owner && $prior->model_id==$model && $prior->quantity==$qty &&
                    $prior->chat===$chat && $prior->setting_id==$bot?->id,'درخواست تکراری است.');
                return $prior;
            }
            if (!$bot) {
                $buyer=DB::table('panel_users')->lockForUpdate()->find($owner);
                self::check($buyer && !$buyer->banned && in_array((int)$buyer->role,[1,2],true),'اجازه خرید ندارید.');
            }
            $partner = $bot ? $bot->owner_type!=='admin' : (int)$buyer->role===2;
            self::check(!$bot || ($bot->owner_id==$owner && $qty===1 && filled($chat)), 'مالک سفارش معتبر نیست.');
            $row = $bot ? self::listing($bot)->firstWhere('id',$model) : self::directCatalog($buyer)->where('m.id',$model)->first();
            self::check($row && $row->cost==$cost && (!$bot || $row->price==$payment?->amount),'قیمت یا وضعیت فروش تغییر کرده است. دوباره انتخاب کنید.');
            if ($bot) {
                self::check(!$partner || self::funded($owner,$cost),'در حال حاضر امکان خرید این محصول وجود ندارد.');
            }
            $id = DB::table('store_orders')->insertGetId([
                'owner_id'=>$owner,'setting_id'=>$bot?->id,'bot_id'=>$bot?self::botId($bot):null,'chat'=>$chat,
                'capacity_reserved'=>$row->kind==='support' && $row->capacity!==null,
                'model_id'=>$model,'title'=>$row->title,'instructions'=>$row->instructions??DB::table('store_products')->where('id',$m->product_id)->value('instructions'),'kind'=>$row->kind,
                'quantity'=>$qty,'cost'=>(!$bot && !$partner ? 0 : $cost*$qty),'bot_order_id'=>$payment?->id,
                'sale_amount'=>$payment?->amount,'payment_method'=>$payment?->payment_method,'order_code'=>$payment?->order_code,'debit'=>$partner,'request_key'=>$key,
                'payload'=>'sb_'.Str::random(44),'note'=>$note,'state'=>$bot?'pending':'ready',
                'paid_at'=>$bot?null:now(),'expires_at'=>$payment?->card_sms_expires_at ?? $payment?->offer_receipt_deadline ?? $payment?->crypto_expires_at,'created_at'=>now(),'updated_at'=>now(),
            ]);
            $o = DB::table('store_orders')->find($id);
            self::check(self::allocate($o),'موجودی کافی نیست.');
            self::check($bot || self::wallet($o,viaTelegram:$viaTelegram),'اعتبار شما کافی نیست');
            if (!$bot && $o->kind==='support') {
                if ($partner) $o->ticket_id=SupportDelivery::ticket($o);
                else {
                    self::set($id,'opened',['delivered_at'=>now(),'delivered_by'=>$owner,'delivery_actor'=>'ادمین']);
                    $o=DB::table('store_orders')->find($id);
                }
            }
            return $o;
        },3);
    }

    private static function funded(int $owner, int $cost): bool
    {
        return DB::table('panel_users')->where(['id'=>$owner,'banned'=>0])->where('credit','>=',$cost)->exists();
    }

    public static function quote(UserBotSetting $bot, array $data): bool
    {
        $selected = $data['selected_plan'] ?? [];
        $row = self::listing($bot)->firstWhere('id', $selected['model_id'] ?? 0);
        return $row && $row->stock > 0 && (int)$row->price === (int)($data['amount'] ?? 0)
            && (int)$row->cost === (int)($selected['cost'] ?? 0)
            && ($selected['bot_id'] ?? '') === self::botId($bot);
    }

    // Called by UserBotOrder::created inside the payment transaction. An unavailable
    // unit rolls back the payment request before a card number or address is sent.
    public static function attach(UserBotOrder $payment): void
    {
        $bot = UserBotSetting::findOrFail($payment->setting_id);
        $model = $payment->payload['selected_plan'] ?? [];
        $chat = (string)($payment->payload['telegram_chat_id'] ?? '');
        if (($model['bot_id'] ?? '') !== self::botId($bot) || $chat === ''
            || $payment->plan_key !== 'store:'.($model['model_id'] ?? '')
            || !DB::table('user_bot_sessions')->where(['id'=>$payment->session_id,
                'setting_id'=>$bot->id,'telegram_chat_id'=>$chat])
                ->when($bot->active_users_only, fn($q)=>$q->where('is_logged_in',true))->exists()) {
            throw new \DomainException('مشخصات سفارش تغییر کرده است. دوباره انتخاب کنید.');
        }
        try {
            self::reserve($bot->owner_id, (int)$model['model_id'], 1, (int)$model['cost'],
                'order:'.$payment->id, null, $bot, $chat, $payment);
        } catch (ValidationException $e) {
            throw new \DomainException($e->getMessage());
        }
    }

    public static function syncPayment(UserBotOrder $payment): void
    {
        $state = match ($payment->status) {
            'cancelled','expired','rejected' => $payment->status,
            'failed' => $payment->payment_confirmed_at ? 'review' : 'cancelled',
            'pending' => $payment->payment_confirmed_at ? 'review' : 'receipt',
            'card_retry_pending','crypto_retry_pending' => 'review',
            default => null,
        };
        if (!$state) return;
        $o = DB::table('store_orders')->where('bot_order_id',$payment->id)
            ->whereIn('state',self::RESERVED)->lockForUpdate()->first();
        if (!$o) return;
        if (in_array($state,['expired','cancelled','rejected'],true)) {
            if ($o->paid_at || $payment->payment_confirmed_at || $payment->card_sms_paid_at || $payment->crypto_paid_at) return;
            self::release($o);
            self::set($o->id,$state,['ended_at'=>now()]);
            return;
        }
        self::set($o->id,$state,$state==='review' ? ['paid_at'=>$payment->payment_confirmed_at ?? now()] : []);
    }

    // Receipt review and payment retries keep their stock, even past the original deadline.
    public static function expire(): void
    {
        $ids = DB::table('store_orders')->whereIn('state',['pending','checkout'])
            ->where('expires_at','<=',now())->orderBy('id')->limit(200)->get(['id','bot_order_id']);
        foreach ($ids as $row) {
            DB::transaction(function () use ($row) {
                if (!$row->bot_order_id) {
                    $o = DB::table('store_orders')->lockForUpdate()->find($row->id);
                    if ($o && !$o->paid_at && in_array($o->state,['pending','checkout'],true)) {
                        self::release($o);
                        self::set($row->id,'expired',['ended_at'=>now()]);
                    }
                    return;
                }
                $payment = UserBotOrder::lockForUpdate()->find($row->bot_order_id);
                if (!$payment) return;
                if (in_array($payment->status,['card_waiting_payment','crypto_pending','crypto_checking'],true)
                    && !$payment->payment_confirmed_at && !$payment->crypto_paid_at && !$payment->card_sms_paid_at) {
                    $payment->update(['status'=>'expired','card_sms_match_key'=>null]);
                } else {
                    self::syncPayment($payment);
                }
            },3);
        }
    }

    public static function fulfill(UserBotOrder $payment): array
    {
        $o = DB::table('store_orders')->where(['bot_order_id'=>$payment->id,'setting_id'=>$payment->setting_id])
            ->lockForUpdate()->first();
        if (!$o || !in_array($o->state,self::RESERVED,true) || !$payment->payment_confirmed_at
            || !in_array($payment->status,['card_processing','crypto_checking'],true)
            || $o->sale_amount!=$payment->amount || $payment->plan_key!=='store:'.$o->model_id
            || ($o->kind!=='support' && !DB::table('store_units')->where(['order_id'=>$o->id,'blocked'=>false])->exists())) {
            return ['ok'=>false,'message'=>'سفارش فروشگاه نیاز به بررسی دارد.'];
        }
        if (!self::wallet($o)) return ['ok'=>false,'message'=>'اعتبار کیف پول نماینده کافی نیست.'];
        self::set($o->id,'ready',['paid_at'=>$payment->payment_confirmed_at]);
        $tx = $o->debit ? DB::table('panel_transactions')->where('idempotency_key','store_bot:'.$o->id)->value('id') : null;
        $payment->update(['status'=>'done','approved_at'=>now(),'card_sms_match_key'=>null,
            'payload'=>array_merge($payment->payload ?: [],['transaction_id'=>$tx])]);
        return ['ok'=>true,'type'=>'store','store_order_id'=>$o->id];
    }

    public static function refund(int $id, object $actor): void
    {
        DB::transaction(function () use($id,$actor) {
            $o = DB::table('store_orders')->lockForUpdate()->find($id);
            abort_unless($o && SupportDelivery::manages($o,$actor),403);
            self::check($o->paid_at && !$o->opened_at && !$o->delivered_at && in_array($o->state,SupportDelivery::WAITING,true),'بازگشت وجه مجاز نیست.');
            $units = DB::table('store_units')->where('order_id',$id);
            if ($o->kind==='support') {
                if (SupportDelivery::resellerSupply($o)) {
                    self::check($o->supply_state==='not_supplied' && $o->supply_request_at && $o->supply_decision_at
                        && $o->supply_decided_by && $o->supply_decided_by!=$o->owner_id,
                        'استرداد تنها پس از تأیید عدم تأمین توسط مدیر امکان‌پذیر است.');
                }
                self::check(self::wallet($o,true,$actor),'بازگشت اعتبار انجام نشد.');
                self::release($o);
            } else {
                self::check($units->count()===$o->quantity,'موجودی سفارش نیاز به بررسی دارد.');
                self::check(self::wallet($o,true,$actor),'بازگشت اعتبار انجام نشد.');
                $units->update(['blocked'=>true]);
            }
            self::set($id,'refunded',['refunded_at'=>now()]);
        },3);
    }

    public static function contents(int $id, int $owner, ?UserBotSetting $bot=null, ?string $chat=null): array
    {
        return DB::transaction(function () use($id,$owner,$bot,$chat) {
            $q = $bot ? self::history($bot,$chat) : DB::table('store_orders')->whereNull('setting_id')->where('owner_id',$owner);
            $o = $q->lockForUpdate()->find($id);
            abort_unless($o && $o->kind!=='support' && in_array($o->state,self::OPEN,true),404);
            $data = DB::table('store_units')->where('order_id',$id)->where('blocked',false)
                ->orderBy('id')->pluck('secret')->map(fn($x)=>Crypt::decryptString($x))->all();
            self::check(count($data)==$o->quantity,'محصول قابل دریافت نیست.');
            if (!$o->opened_at) self::set($id,$bot?'requested':'opened',['opened_at'=>now(),'delivered_at'=>$bot?null:now()]);
            return $data;
        },3);
    }
}

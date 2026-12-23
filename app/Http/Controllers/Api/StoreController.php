<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{UserBotSetting, UserBotOrder};
use App\Services\UserBot\{UserBotCardOrderApprovalService, UserBotOrderDeliveryService};
use App\Services\UserBotCryptoOrderVerifier;
use App\Services\Store\{Store, StoreBot, StorePricing, SupportDelivery};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Crypt, DB};

final class StoreController extends Controller
{
    private function admin(Request $r): bool
    {
        return (int)$r->user()->role===1;
    }

    public function index(Request $r): array
    {
        $admin = $this->admin($r);
        if ($r->query('availability')==='bot') {
            $owner=UserBotSettingsController::resolveOwner($r);
            $bot=UserBotSetting::where('owner_type',$owner['type'])->where('owner_id',$owner['id'])->first();
            return ['available'=>(bool)($bot && $bot->bot_token && Store::listing($bot)->isNotEmpty())];
        }
        if ($r->query('availability')==='partners') {
            $products=Store::directCatalog($r->user());
            if ($admin) $products->where(fn($q)=>$q->where('p.partners',1)
                ->orWhereExists(fn($ids)=>$ids->from('store_product_access')->whereColumn('product_id','p.id')));
            return ['available'=>$products->exists()];
        }
        $catalog = Store::catalog(!$admin,null,false,$r->user()->id);
        if ($admin) $catalog->addSelect('m.fx_rate','p.sale_partners');
        $items = $catalog->get();
        if ($admin) {
            $counts = DB::table('store_units as u')->leftJoin('store_orders as o','o.id','=','u.order_id')
                ->select('u.model_id')->selectRaw("sum(case when o.state in ('pending','checkout','receipt','review') then 1 else 0 end) as reserved,
                sum(case when o.state in ('ready','sent','failed','requested','opened') and u.blocked=0 then 1 else 0 end) as sold,
                sum(case when u.blocked=1 then 1 else 0 end) as blocked")->groupBy('u.model_id')->get()->keyBy('model_id');
            $partners=$this->partners();
            $grants=fn($table)=>DB::table($table)->whereIn('partner_id',$partners->pluck('id'))->get()->groupBy('product_id');
            $access=$grants('store_product_access');
            $saleAccess=$grants('store_product_sale_access');
            foreach ($items as $m) {
                $m->pricing_mode=$m->fx_rate ? 'exchange' : 'fixed';
                $m->counts=$counts->get($m->id);
                $m->partner_ids=$access->get($m->product_id,collect())->pluck('partner_id')->all();
                $m->sale_partner_ids=$saleAccess->get($m->product_id,collect())->pluck('partner_id')->all();
            }
        }
        return ['pending'=>SupportDelivery::pending($r->user()->id,$admin),'partners'=>$partners??[],'admin'=>$admin,'credit'=>(int)$r->user()->credit,'items'=>$items];
    }

    private function partners()
    {
        return DB::table('panel_users')->where('role',2)->where('banned',0)
            ->orderBy('code')->get(['id','code','email']);
    }

    private function locked(int $id): object
    {
        $item = DB::table('store_models')->lockForUpdate()->find($id);
        abort_unless($item,404);
        $p = DB::table('store_products')->whereNull('deleted_at')->lockForUpdate()->find($item->product_id);
        abort_unless($p,404);
        return $p;
    }

    public function exchangeRate(Request $r): array
    {
        $current=StorePricing::status();
        return $current['available'] && !$r->boolean('refresh') ? $current : StorePricing::refresh();
    }

    public function product(Request $r): array
    {
        $data = $r->validate([
            'id'=>'nullable|integer|min:1','title'=>'required|string|max:96','category'=>'required|string|max:60',
            'capacity'=>'nullable|integer|min:0|max:1000000000','previous_capacity'=>'nullable|integer|min:0',
            'kind'=>'required|in:text,file,support','description'=>'nullable|string|max:480',
            'instructions'=>'nullable|string|max:480','cost'=>'required|integer|between:1,2000000000',
            'pricing_mode'=>'sometimes|in:fixed,exchange','quote'=>'nullable|integer|between:1,2000000000',
            'threshold'=>'required|integer|min:0|max:100000','partners'=>'required|boolean',
            'partner_ids'=>'present|array','partner_ids.*'=>'integer|min:1|distinct',
            'sale_partners'=>'required|boolean','sale_partner_ids'=>'present|array',
            'sale_partner_ids.*'=>'integer|min:1|distinct',
            'revision'=>'required_with:id|integer|min:1',
        ]);
        return DB::transaction(function () use ($data) {
            $id=$data['id']??null;
            $p=$id ? $this->locked($id) : null;
            $cost=(int)$data['cost'];
            $selected=$data['partners'] ? [] : array_map('intval',$data['partner_ids']);
            $sellers=$data['sale_partners'] ? [] : array_map('intval',$data['sale_partner_ids']);
            Store::check(!array_diff(array_merge($selected,$sellers),$this->partners()->pluck('id')->all()),'فهرست نمایندگان تغییر کرده است.');
            Store::check(!DB::table('store_products')->where(['title'=>$data['title'],'category'=>$data['category']])
                ->whereNull('deleted_at')->when($p,fn($q)=>$q->where('id','!=',$p->id))->exists(),'این محصول قبلاً ثبت شده است.');
            if ($p) {
                Store::check($p->revision==$data['revision'],'محصول تغییر کرده است. صفحه را تازه کنید.');
                Store::check($p->kind===$data['kind'],'نوع تحویل پس از ایجاد محصول قابل تغییر نیست.');
            }
            if ($data['kind']==='support') {
                Store::check(!$p || (array_key_exists('previous_capacity',$data) && $p->capacity===$data['previous_capacity']),
                    'موجودی تغییر کرده است. صفحه را تازه کنید.');
                $data['capacity']=$data['capacity']??null;
            } else unset($data['capacity']);
            $model=$id ? DB::table('store_models')->find($id) : null;
            $basis=StorePricing::basis($model,$cost,$data['pricing_mode']??null,$data['quote']??null);
            unset($data['previous_capacity'],$data['pricing_mode'],$data['quote']);
            unset($data['id'],$data['partner_ids'],$data['sale_partner_ids'],$data['cost'],$data['revision']);
            $data['updated_at']=now();
            if (!$p) {
                $data['position']=1+(int)DB::table('store_products')->whereNull('deleted_at')->max('position');
                $productId=DB::table('store_products')->insertGetId($data+['created_at'=>now(),'active'=>true]);
                $id=DB::table('store_models')->insertGetId($basis+['product_id'=>$productId,'label'=>'','cost'=>$cost,
                    'created_at'=>now(),'updated_at'=>now()]);
            } else {
                $productId=$p->id;
                $data['revision']=$p->revision+1;
                DB::table('store_products')->where('id',$productId)->update($data);
                if ($basis) DB::table('store_models')->where('id',$id)->update($basis);
                StorePricing::applyCost($model,$cost);
            }
            foreach (['store_product_access'=>$selected,'store_product_sale_access'=>$sellers] as $table=>$ids) {
                DB::table($table)->where('product_id',$productId)->delete();
                if ($ids) DB::table($table)->insert(array_map(
                    fn($partner)=>['product_id'=>$productId,'partner_id'=>$partner],$ids));
            }
            if (!$data['sale_partners']) {
                $revoked=DB::table('user_bot_settings')->select('id')->where('owner_type','partner')->whereNotIn('owner_id',$sellers);
                DB::table('store_prices')->where('model_id',$id)->whereIn('setting_id',$revoked)->update(['enabled'=>false]);
            }
            return ['id'=>$id];
        },3);
    }

    public function status(Request $r,int $id): array
    {
        $data=$r->validate(['active'=>'required|boolean']);
        DB::transaction(function () use($id,$data) {
            $p=$this->locked($id);
            DB::table('store_products')->where('id',$p->id)->update($data+['updated_at'=>now()]);
        },3);
        return ['ok'=>true];
    }

    public function sort(Request $r): array
    {
        $data=$r->validate(['ids'=>'required|array|min:1','ids.*'=>'integer|distinct',
            'previous'=>'required|array','previous.*'=>'integer|distinct']);
        DB::transaction(function () use($data) {
            $rows=Store::catalog(false)->lockForUpdate()->get();
            $ids=$rows->pluck('id')->map(fn($id)=>(int)$id)->all();
            Store::check(array_map('intval',$data['previous'])===$ids && count($ids)===count($data['ids'])
                && !array_diff($ids,$data['ids']),'ترتیب محصولات تغییر کرده است. صفحه را تازه کنید.');
            $items=$rows->keyBy('id');
            foreach (array_values($data['ids']) as $index=>$id) {
                $row=$items[(int)$id];
                if ($row->position!=$index+1) DB::table('store_products')->where('id',$row->product_id)
                    ->update(['position'=>$index+1,'updated_at'=>now()]);
            }
        },3);
        return ['ok'=>true];
    }

    public function remove(Request $r,int $id): array
    {
        $data=$r->validate(['stock'=>'required|integer|min:0','revision'=>'required|integer|min:1']);
        DB::transaction(function () use ($id,$data) {
            $p=$this->locked($id);
            Store::check($p->revision==$data['revision'] && ($p->kind==='support' ? ($p->capacity??Store::MAX_QUANTITY) : Store::available($id)->count())==$data['stock'],
                'مشخصات یا موجودی محصول تغییر کرده است. صفحه را تازه کنید.');
            // Archive the listing, keeping the original title on receipts and the units attached to orders.
            DB::table('store_products')->where('id',$p->id)->update(['active'=>false,'deleted_at'=>now(),
                'category'=>'archived-'.\Illuminate\Support\Str::uuid(),'updated_at'=>now()]);
            DB::table('store_prices')->where('model_id',$id)->update(['enabled'=>false]);
        },3);
        return ['ok'=>true];
    }

    public function units(Request $r, int $id): array
    {
        $m = Store::catalog(false)->where('m.id',$id)->first();
        abort_unless($m && $m->kind!=='support',404);
        $r->validate(['input'=>'nullable|string|max:80000','files'=>'nullable|array|max:8',
            'files.*'=>'required|file|max:512|mimes:pdf,txt,png,jpg','confirm'=>'required|boolean']);
        $units=[];
        if ($m->kind==='file') {
            foreach ($r->file('files',[]) as $file) {
                $bytes = $file->get();
                $ext = match ($file->getMimeType()) {
                    'application/pdf'=>'pdf','text/plain'=>'txt','image/jpeg'=>'jpg','image/png'=>'png',default=>null,
                };
                Store::check($ext,'نوع فایل پشتیبانی نمی‌شود.');
                $units[] = [$bytes,json_encode(["product.{$ext}",base64_encode($bytes)])];
            }
        } else {
            foreach (preg_split('/\R/u',(string)$r->input('input')) as $line=>$s) {
                if (trim($s)!=='') $units[$line]=[trim($s),trim($s)];
            }
        }
        Store::check(count($units)>0 && count($units)<=200,'بین ۱ تا ۲۰۰ مورد وارد کنید.');
        return DB::transaction(function () use($r,$units,$id,$m) {
            $this->locked($id);
            $seen=[]; $invalid=[]; $duplicates=[];
            $fingerprints=array_map(fn($unit)=>hash_hmac('sha256',$unit[0],config('app.key')),$units);
            $stored=DB::table('store_units')->whereIn('fingerprint',$fingerprints)->pluck('fingerprint')->flip();
            foreach ($units as $n=>[$value,$content]) {
                if ($m->kind!=='file' && (mb_strlen($value)<3 || mb_strlen($value)>1500)) {
                    $invalid[]=$n+1; continue;
                }
                $hash=$fingerprints[$n];
                if (isset($seen[$hash]) || $stored->has($hash)) {
                    $duplicates[]=$n+1; continue;
                }
                $seen[$hash]=$content;
            }
            if ($r->boolean('confirm')) {
                foreach ($seen as $hash=>$content) {
                    DB::table('store_units')->insert(['model_id'=>$id,'fingerprint'=>$hash,'secret'=>Crypt::encryptString($content),'created_at'=>now()]);
                }
            }
            return ['valid'=>count($seen),'invalid'=>$invalid,'duplicates'=>$duplicates];
        },3);
    }

    public function tariffs(Request $r): array
    {
        abort_if($this->admin($r),403);
        return ['items'=>Store::catalog(true,null,false,$r->user()->id)
            ->select('m.id','p.title','p.category','m.cost')->get()];
    }

    public function prices(Request $r): array
    {
        $owner=UserBotSettingsController::resolveOwner($r);
        $bot=UserBotSetting::where(['owner_type'=>$owner['type'],'owner_id'=>$owner['id']])->first();
        $sameBot=$bot && DB::table('store_channels')->where(['setting_id'=>$bot->id,'bot_id'=>Store::botId($bot)])->exists();
        $rows=Store::catalog($owner['type']!=='admin',$bot,false,$owner['id'],forSale:true)->where('p.active',1)->get();
        return ['items'=>$rows->map(fn($row)=>[
            'id'=>$row->id,'category'=>$row->category,'title'=>$row->title,'revision'=>$row->revision,
            'custom'=>$row->custom??'','price'=>$row->price??0,
            'enabled'=>$sameBot && ($row->enabled??false) && $row->quoted==$row->cost,
        ])];
    }

    public function toggle(Request $r): array
    {
        $owner=UserBotSettingsController::resolveOwner($r);
        $data=$r->validate(['item'=>'required|array','item.id'=>'required|integer|min:1',
            'item.revision'=>'required|integer|min:1','item.price'=>'nullable|integer|min:0|max:2000000000',
            'item.description'=>'nullable|string|max:255','item.enabled'=>'required|boolean']);
        DB::transaction(function () use ($owner,$data) {
            $bot=UserBotSetting::where(['owner_type'=>$owner['type'],'owner_id'=>$owner['id']])->lockForUpdate()->first();
            Store::check($bot && filled($bot->bot_token),'ابتدا تنظیمات ربات کاربران را ذخیره کنید.');
            self::savePrices($bot,['items'=>[$data['item']]]);
        },3);
        return ['status'=>'success'];
    }

    public static function savePrices(UserBotSetting $bot, array $store): void
    {
        if (!$store['items']) return;
        Store::check(filled($bot->bot_token),'ابتدا ربات کاربران را تنظیم کنید.');
        $channel=DB::table('store_channels')->where('setting_id',$bot->id)->lockForUpdate()->first();
        if ($channel && $channel->bot_id!==Store::botId($bot)) {
            DB::table('store_prices')->where('setting_id',$bot->id)->update(['enabled'=>false]);
        }
        DB::table('store_channels')->updateOrInsert(['setting_id'=>$bot->id],['bot_id'=>Store::botId($bot),'enabled'=>true]);
        foreach ($store['items'] as $v) {
            $m=Store::catalog($bot->owner_type!=='admin',null,false,$bot->owner_id,forSale:true)
                ->where('m.id',$v['id'])->where('p.active',true)->lockForUpdate()->first();
            Store::check($m && $m->revision==$v['revision'],'قیمت یا وضعیت محصول تغییر کرده است. صفحه را تازه کنید.');
            Store::check(!$v['enabled'] || $m->kind!=='support' || filled($bot->support_username),
                'ابتدا شناسه پشتیبانی ربات را وارد کنید.');
            Store::check(!$v['enabled'] || ($v['price']??0)>0,'برای فروش محصول فعال، قیمت را به تومان وارد کنید.');
            $key=['model_id'=>$m->id,'setting_id'=>$bot->id];
            $old=DB::table('store_prices')->where($key)->lockForUpdate()->first();
            $price=(int)($v['price']??0);
            $basis=$old && $old->price==$price && $old->cost==$m->cost
                ? [] : ['basis_cost'=>$m->cost,'basis_price'=>$price];
            DB::table('store_prices')->updateOrInsert($key,$basis+[
                'cost'=>$m->cost,'enabled'=>$v['enabled'],'stars'=>0,'price'=>$price,'description'=>$v['description']??null,
            ]);
        }
    }

    public function buy(Request $r): array
    {
        $v=$r->validate(['id'=>'required|integer','quantity'=>'required|integer|min:1|max:50','key'=>'required|uuid',
            'cost'=>'required|integer|min:1','note'=>'nullable|string|max:240']);
        $owner=$r->user()->id;
        $o=Store::reserve($owner,$v['id'],$v['quantity'],$v['cost'],"panel:{$owner}:{$v['key']}",$v['note']??null);
        return ['id'=>$o->id,'personal'=>true,'cost'=>$o->cost,'state'=>$o->state,'delivered_at'=>$o->delivered_at,'delivery_actor'=>$o->delivery_actor,'ticket_id'=>$o->ticket_id,'seller'=>$r->user()->code,'created_at'=>$o->created_at];
    }

    public function orders(Request $r): array
    {
        $admin=$this->admin($r);
        $dates=$r->validate(['start'=>'nullable|date_format:Y-m-d','end'=>'nullable|date_format:Y-m-d|after_or_equal:start']);
        $q=DB::table('store_orders as o')->leftJoin('panel_users as u','u.id','=','o.owner_id')
            ->leftJoin('user_bot_orders as b',function($join){
                $join->on('b.id','=','o.bot_order_id')->on('b.setting_id','=','o.setting_id')->where('b.order_type','store');
            });
        if (isset($dates['start'])) $q->where('o.created_at','>=',$dates['start'].' 00:00:00');
        if (isset($dates['end'])) $q->where('o.created_at','<',\Carbon\CarbonImmutable::parse($dates['end'])->addDay()->toDateTimeString());
        if (!$admin) $q->where('o.owner_id',$r->user()->id);
        $term=trim((string)$r->input('q'));
        $term=strtr($term,array_combine(mb_str_split('۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩'),str_split('01234567890123456789')));
        if ($term!=='') $q->where(function($q)use($term,$admin){
            $persian=strtr($term,array_combine(str_split('0123456789'),mb_str_split('۰۱۲۳۴۵۶۷۸۹')));
            $q->where('o.title','like',"%$term%")->orWhere('o.title','like',"%$persian%")->orWhere('o.order_code','like',"%$term%");
            if (preg_match('/^(?:SB-)?([0-9]+)$/i',$term,$id)) $q->orWhere('o.id',(int)$id[1]);
            $q->orWhere('u.code','like',"%$term%")->orWhere('b.payload->store_username','like',"%$term%")
                ->orWhere('o.chat','like',"%$term%")
                ->orWhere('b.payload->telegram_username','like','%'.ltrim($term,'@').'%');
            if (!$admin) $q->orWhere('o.note','like',"%$term%")->orWhere('o.note','like',"%$persian%");
        });
        $cols=['o.supply_state','o.supply_request_at','o.supply_decision_at','o.ticket_id','o.delivery_actor','o.notice_at','o.ended_at','o.expires_at','o.chat as telegram_id','o.id','o.title','o.kind','o.quantity','o.state','o.order_code','o.payment_method','o.sale_amount','o.cost','o.created_at','o.paid_at',
            'o.opened_at','o.delivered_at','o.failed_at','o.sent_at','o.refunded_at','o.setting_id','o.debit','u.code as seller',
            'b.payload->store_username as buyer','b.payload->telegram_username as telegram'];
        $cols[]='o.note';
        if (!$admin) {
            $cols[]=DB::raw("case when o.kind='support' and o.setting_id is null and o.paid_at is not null then o.instructions end as instructions");
        }
        $cols=array_merge($cols,['o.owner_id','b.status as payment_status','b.payment_confirmed_at',
            'b.card_sms_paid_at','b.crypto_paid_at','b.crypto_tx_hash','u.credit as wallet_credit']);
        // Surface reviews without mixing them into the seller's delivery queue.
        if ($admin) $q->orderByRaw("case when o.supply_state='requested' then 0 else 1 end");
        $orders=$q->orderByDesc('o.id')->paginate(in_array($r->integer('size'),[20,50,100,500],true)?$r->integer('size'):20,$cols);
        $orders->through(function ($o) use ($r,$admin) {
            $o->personal=!$o->setting_id && $o->owner_id==$r->user()->id;
            if ($admin && !$o->personal) unset($o->note);
            $o->can_manage=SupportDelivery::manages($o,$r->user());
            $o->can_recover=false;
            if ($o->state==='review') {
                $o->can_recover=$o->can_manage && self::recoveryMethod($o,$o->payment_status)!==null;
                $o->review_message=$o->debit && $o->wallet_credit<$o->cost
                    ? ($admin ? 'اعتبار کیف پول نماینده کافی نیست.' : 'اعتبار شما کافی نیست. پس از شارژ دوباره تلاش کنید.')
                    : ($o->can_recover ? 'پرداخت ثبت شده است. برای تکمیل سفارش دوباره تلاش کنید.' : 'وضعیت پرداخت را در ربات فروشنده بررسی کنید.');
            }
            unset($o->owner_id,$o->wallet_credit,$o->payment_status,$o->payment_confirmed_at,$o->card_sms_paid_at,$o->crypto_paid_at,$o->crypto_tx_hash);
            return $o;
        });
        return ['pending'=>SupportDelivery::pending($r->user()->id,$admin)] + $orders->toArray();
    }

    public function reveal(Request $r,int $id)
    {
        $data=Store::contents($id,$r->user()->id);
        $order=DB::table('store_orders')->find($id);
        return response()->json(['units'=>$data,'instructions'=>$order->instructions,'opened_at'=>$order->opened_at])->header('Cache-Control','private, no-store');
    }

    public function note(Request $r,int $id): array
    {
        $r->validate(['note'=>'nullable|string|max:240']);
        $q=DB::table('store_orders')->where(['id'=>$id,'owner_id'=>$r->user()->id])->whereNull('setting_id');
        abort_unless($q->exists(),404);
        $q->update(['note'=>$r->input('note')]);
        return ['ok'=>true];
    }

    public function support(Request $r,int $id): array
    {
        $action=$r->validate(['action'=>'required|in:ticket,deliver,request_cancel,supplied,not_supplied'])['action'];
        $result=SupportDelivery::handle($id,$r->user(),$action);
        if (!empty($result['notify'])) $result['notified']=StoreBot::notify($id);
        return $result;
    }

    // Never approve a fresh receipt from the recovery button.
    private static function recoveryMethod(object $payment, ?string $status): ?string
    {
        if (!$payment->payment_confirmed_at) return null;
        if ($payment->payment_method==='card') {
            if ($status==='card_retry_pending' && $payment->card_sms_paid_at) return 'sms_retry';
            if ($status==='pending') return 'manual';
        }
        if ($payment->payment_method==='crypto' && $status==='crypto_retry_pending'
            && $payment->crypto_paid_at && filled($payment->crypto_tx_hash)) return 'crypto';
        return null;
    }

    private function recover(object $o): array
    {
        Store::check($o->setting_id && $o->state==='review' && $o->paid_at,'این سفارش قابل پردازش مجدد نیست.');
        $bot=StoreBot::seller($o);
        $payment=UserBotOrder::where('order_type','store')->where('setting_id',$o->setting_id)->findOrFail($o->bot_order_id);
        $method=self::recoveryMethod($payment,$payment->status);
        Store::check($method,'وضعیت پرداخت را در ربات فروشنده بررسی کنید.');
        if ($o->debit) Store::check(DB::table('panel_users')->where('id',$o->owner_id)->value('credit') >= $o->cost,
            'اعتبار شما کافی نیست. پس از شارژ دوباره تلاش کنید.');
        // Both services lock and recheck payment state before debiting the wallet.
        if ($method==='crypto') {
            $result=app(UserBotCryptoOrderVerifier::class)->retryApprove($payment->id);
        } else {
            $result=app(UserBotCardOrderApprovalService::class)->approve($payment->id,$method);
            if (!empty($result['ok']) && ($result['state']??null)==='approved') {
                app(UserBotOrderDeliveryService::class)->notifyApproved($bot,$payment->refresh(),$result,$method);
            }
        }
        Store::check(!empty($result['ok']),'تکمیل سفارش انجام نشد. وضعیت سفارش را دوباره بررسی کنید.');
        return ['ok'=>true];
    }

    public function action(Request $r,int $id): array
    {
        $action=$r->validate(['action'=>'required|in:retry,refund,recover'])['action'];
        $o=DB::table('store_orders')->find($id);
        abort_unless($o && ($this->admin($r) || $o->owner_id==$r->user()->id),404);
        abort_unless(SupportDelivery::manages($o,$r->user()),403);
        if ($action==='recover') return $this->recover($o);
        if ($action==='refund') {
            DB::transaction(function () use($id,$o,$r) {
                $payment=$o->bot_order_id ? \App\Models\UserBotOrder::lockForUpdate()->find($o->bot_order_id) : null;
                $current=DB::table('store_orders')->lockForUpdate()->find($id);
                Store::check($current && !$current->delivered_at && !$current->opened_at && in_array($current->state,['ready','failed','sent'],true),
                    'بازگشت وجه این سفارش مجاز نیست.');
                if ($current->setting_id) {
                    Store::check($payment && $payment->order_type==='store' && $payment->setting_id==$current->setting_id && $payment->status==='done' && $r->boolean('returned'),
                        'ابتدا مبلغ را به خریدار برگردانید، سپس بازگشت وجه را ثبت کنید.');
                    $payment->update(['status'=>'refunded','payload'=>array_merge($payment->payload ?: [],['refunded'=>true])]);
                }
                Store::refund($id,$r->user());
            },3);
            if ($o->setting_id) StoreBot::notify($id);
        } else {
            abort_unless($o->setting_id,422);
            Store::check(!SupportDelivery::onHold($o),'درخواست لغو تأمین ثبت شده است.');
            Store::check(($o->kind==='support' && $o->state==='opened' && !$o->notice_at) || in_array($o->state,['failed','ready'],true) || ($o->kind==='text' && $o->state==='requested'),'این پیام قبلاً ارسال شده است.');
            Store::check(StoreBot::notify($id),'ارسال پیام تأیید نشد. سفارش قابل پیگیری است.');
        }
        return ['ok'=>true];
    }
}

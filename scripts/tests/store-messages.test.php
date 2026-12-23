<?php
// Standalone message checks. No database, real Telegram requests or payment providers.
namespace App\Http\Controllers { class Controller {} }
namespace App\Models {
    #[\AllowDynamicProperties] class UserBotSetting {}
    #[\AllowDynamicProperties] class UserBotOrder {}
    #[\AllowDynamicProperties] class UserBotSession {
        public function update($data) { foreach ($data as $key=>$value) $this->$key=$value; }
    }
    class UserBotPlan { static function availableTo(...$args) { return true; } }
    class CryptoPaymentOption {
        static function query() { return new self; }
        function __call($method,$args) { return $method==='isNotEmpty' ? true : $this; }
    }
}
namespace Illuminate\Support\Facades {
    class DB {
        static function table($name) { return new self; }
        function where(...$args) { return $this; }
        function first() { return (object)['plan_id'=>1]; }
        function find($id) { return (object)['id'=>$id]; }
    }
}
namespace App\Services { class SubscriptionServiceType { static function of($account) { return 'v2ray'; } static function available($plan) { return true; } } }
namespace App\Services\Store {
    class Store {
        const OPEN=['ready','sent','failed','requested','opened'];
        static function quote(...$args) { return true; }
    }
}
namespace App\Services\UserBot {
    class UserBotTelegram {
        public string $text;
        public ?array $buttons;
        public function sendMessage($id,$text,$buttons) { $this->text=$text; $this->buttons=$buttons; }
    }
}
namespace {
    use App\Http\Controllers\Api\UserBotWebhookController;
    use App\Services\Store\StoreBot;
    use App\Models\{UserBotSession,UserBotOrder,UserBotSetting};
    use App\Services\UserBot\UserBotTelegram;
    function app($name) { return new class {
        function active() { return $this; }
        function isEmpty() { return true; }
    }; }
    function now() { return new class { function diffInSeconds(...$args) { return 1780; } }; }
    function data_get(...$args) { return null; }
    function e($s) { return htmlspecialchars($s); }
    function check($ok, $reason) { if (!$ok) throw new RuntimeException($reason); }
    $root=dirname(__DIR__,2);
    foreach (['Support/JalaliDateFormatter','Services/BotAccountMessages','Services/UserBot/BotOrderMessages',
        'Services/UserBot/UserBotKeyboard','Services/Store/SupportDelivery','Services/Store/StoreBot',
        'Http/Controllers/Api/UserBotWebhookController'] as $file) require "$root/app/$file.php";
    $controller=(new ReflectionClass(UserBotWebhookController::class))->newInstanceWithoutConstructor();
    $call=fn($method,...$args)=>(new ReflectionMethod($controller,$method))->invoke($controller,...$args);
    $tg=new UserBotTelegram;
    $setting=new UserBotSetting;
    $setting->owner_id=1;
    $setting->owner_type='admin';
    $setting->crypto_payment_enabled=$setting->card_payment_enabled=true;
    $setting->card_holder='فروشگاه نمونه';
    $setting->card_number='0000000000000000';
    $session=new UserBotSession;
    $session->telegram_chat_id=123;
    $session->account_email='sina@R12.com';
    $session->account_snapshot=['email'=>$session->account_email];
    $item=['plan_key'=>'1m','title'=>'خدمات نصب','kind'=>'support','description'=>'نصب و راه‌اندازی از طریق پشتیبانی'];
    $messages=[];
    foreach (['buy_account','renew_account','buy_traffic','store'] as $type) {
        $data=['order_type'=>$type,'amount'=>300000,'selected_plan'=>$item];
        if ($type==='buy_account') $data['requested_email']='sina@R12.com';
        if (in_array($type,['buy_account','renew_account'])) $data['offer_quote']=['id'=>1,'title'=>'تخفیف','has_code'=>true,'base'=>400000,'amount'=>300000];
        $session->state_data=$data;
        $call('sendPaymentMethodSelection',$tg,$setting,$session,123);
        if (isset($data['offer_quote'])) {
            check($session->state==='buy_waiting_offer_code' && $tg->buttons['keyboard'][0][0]==='کد تخفیف ندارم','Missing code step');
            $messages['code']=[$tg->text,$tg->buttons];
            $data['offer_step_done']=true;
            $session->state_data=$data;
            $call('sendPaymentMethodSelection',$tg,$setting,$session,123);
            check(str_contains($tg->text,'sina-R12'),'Missing festival account name');
            check(str_contains($tg->text,'قیمت عادی') && str_contains($tg->text,'قیمت جشنواره'),'Missing offer summary');
        }
        check(str_contains($tg->text,'روش پرداخت') && count($tg->buttons['keyboard'])===3,'Unexpected payment keyboard');
        if ($type==='store') check(str_contains($tg->text,$item['title']) && str_contains($tg->text,'۳۰۰٬۰۰۰'),'Missing store summary');
        $messages[$type]=[$tg->text,$tg->buttons];
        $call('sendPaymentMethodSelection',$tg,$setting,$session,123,'مبلغ پرداخت به‌روز شد');
        check(str_starts_with($tg->text,'مبلغ پرداخت به‌روز شد'),'Missing price notice');
    }
    $session->state_data=['order_type'=>'buy_account','selected_plan'=>$item,'offer_quote'=>['id'=>null,'amount'=>400000,'has_code'=>false]];
    $call('sendPaymentMethodSelection',$tg,$setting,$session,123);
    check(str_contains($tg->text,'۴۰۰٬۰۰۰') && !str_contains($tg->text,'جشنواره'),'Regular price');
    $messages['standard']=[$tg->text,$tg->buttons];
    foreach (['auto'=>null,'custom'=>'sina@R12.com','renew'=>'sina@R12.com'] as $key=>$name) {
        $dataForPayment=['selected_plan'=>$item,'order_type'=>'buy_account','amount'=>400000,
            'offer_quote'=>['id'=>null,'amount'=>400000,'has_code'=>false]];
        if ($key==='renew') $dataForPayment['order_type']='renew_account';
        else $dataForPayment['requested_email']=$name;
        $session->state_data=$dataForPayment;
        $call('sendPaymentMethodSelection',$tg,$setting,$session,123);
        check(str_contains($tg->text,$name?'sina-R12':'خودکار') && str_contains($tg->text,'۴۰۰٬۰۰۰')
            && !str_contains($tg->text,'جشنواره') && count($tg->buttons['keyboard'])===3,'Missing identity or price for '.$key);
        $messages[$key]=[$tg->text,$tg->buttons];
    }
    foreach ([0,300080] as $instant) {
        $session->state_data=$data+['card_sms_payable_amount'=>$instant];
        $call('sendCardPaymentMessage',$tg,$setting,$session);
        check(str_contains($tg->text,$item['title']),'Missing product');
        check(str_contains($tg->text,'۳۰۰٬۰۰۰ تومان')===!$instant,'Manual amount leaked or missing');
        check(str_contains($tg->text,'3000800')===(bool)$instant,'Exact rial amount');
        $messages[$instant?'instant':'manual']=[$tg->text,$tg->buttons];
    }
    $order=new UserBotOrder;
    foreach (['id'=>4,'order_code'=>'SB-1218','order_type'=>'store','payload'=>$data,'amount'=>300000,'status'=>'crypto_pending',
        'crypto_asset'=>'USDT','crypto_network'=>'TRC20','crypto_amount'=>'3.25','crypto_wallet_address'=>'DEMO-ONLY',
        'crypto_expires_at'=>1,'traffic_gb'=>null,'offer_id'=>null] as $key=>$value) $order->$key=$value;
    $call('sendUserBotCryptoOrderMessage',$tg,$setting,$session,$order,false,false,false,false);
    check(str_contains($tg->text,'3.250000') && str_contains($tg->text,'TRC20') && str_contains($tg->text,$item['title']),'Crypto details missing');
    $messages['crypto']=[$tg->text,$tg->buttons];
    $receipt=new ReflectionMethod(StoreBot::class,'receipt');
    $row=(object)['id'=>1,'order_code'=>'SB-1218','title'=>$item['title'],'sale_amount'=>300000,'kind'=>'support',
        'created_at'=>null,'instructions'=>'','state'=>'sent','supply_state'=>null,'delivered_at'=>null];
    foreach ([63,65,66,67,68,69] as $page) {
        $row->supply_state=match($page){68=>'requested',69=>'not_supplied',default=>null};
        $row->delivered_at=in_array($page,[66,67])?'2026-12-20 15:27':null;
        $row->state=$row->delivered_at?'opened':'sent';
        $text=$receipt->invoke(null,$row,in_array($page,[63,66]));
        check(str_contains($text,'SB-1218') && !str_contains($text,'نماینده'),'Internal status or missing order number');
        check(str_contains($text,'پشتیبانی')===in_array($page,[63,65]),'Support action mismatch');
        check(str_contains($text,match($page){63=>'پرداخت شما',65=>'در انتظار تحویل',66,67=>'تحویل داده شد',68=>'بررسی',69=>'بازپرداخت'}),'Incorrect state');
        $messages[$page]=[$text,null];
    }
    echo in_array('--json',$argv,true)?json_encode($messages,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR):"Store messages passed\n";
}

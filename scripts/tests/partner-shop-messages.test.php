<?php
namespace App\Models {
    class User {
        public $id=5, $telegram_user_id='7', $role=2, $banned=false, $credit=100000;
        public static $instance;
        static function lockForUpdate() { return self::$instance; }
        function find($id) { return $this; }
        function fresh() { return $this; }
    }
    class PanelBotSession {
        public $chat_id=7, $id=3, $panel_user_id=5, $state='logged_in', $payload;
        public static $instance;
        static function lockForUpdate() { return self::$instance; }
        function find($id) { return $this; }
        function update($data) { $this->payload=$data['payload']; }
    }
}
namespace Illuminate\Support\Facades {
    class DB { static function transaction($callback,...$args) { return $callback(); } }
}
namespace Illuminate\Support {
    class Str { static function uuid() { return uniqid(); } }
}
namespace Illuminate\Validation {
    class ValidationException extends \RuntimeException {
        public $validator;
        function __construct($message) { parent::__construct($message); $this->validator=$this; }
        function errors() { return $this; }
        function first() { return $this->getMessage(); }
    }
}
namespace Carbon {
    class CarbonImmutable extends \DateTimeImmutable {
        static function instance($time) { return self::createFromInterface($time); }
        function setTimezone($timezone): static {
            return parent::setTimezone(is_string($timezone) ? new \DateTimeZone($timezone) : $timezone);
        }
    }
}
namespace App\Services\Store {
    class Store {
        const MAX_QUANTITY=50;
        static $item, $units=[], $orders=0;
        static function directCatalog($user) { return new self; }
        function where(...$args) { return $this; }
        function first() { return self::$item; }
        function exists() { return true; }
        function get() { return new class([self::$item]) extends \ArrayObject {
            function contains($key,$value) { return $this[0]->$key===$value; }
        }; }
        static function check($ok,$message) { if (!$ok) throw new \Illuminate\Validation\ValidationException($message); }
        static function reserve($owner,$id,$qty,$cost,$key,$viaTelegram) {
            self::check($viaTelegram && $id===self::$item->id && $owner===5,'Invalid order');
            $partner=\App\Models\User::$instance->role===2;
            self::check(!$partner || $cost*$qty<=100000,'اعتبار شما کافی نیست');
            $o=clone self::$item;
            $o->id=1229+(++self::$orders);
            $o->created_at=new \DateTimeImmutable('2026-12-22 12:30:00+03:30');
            $o->ticket_id=$partner && $o->kind==='support' ? 20 : null;
            $o->quantity=$qty;
            return $o;
        }
        static function contents($id,$owner) { return self::$units; }
    }
}
namespace App\Services\UserBot {
    class UserBotTelegram {
        public $sent=[], $files=[], $fail=false;
        function sendMessage($chat,$text,$buttons=null,$protected=false) {
            if ($this->fail) { $this->fail=false; throw new \RuntimeException(); }
            $this->sent[]=[$text,$buttons,$protected];
        }
        function storeDocument($chat,$unit,$caption) { $this->files[]=[$unit,$caption]; }
    }
}
namespace {
    use App\Models\{User,PanelBotSession};
    use App\Services\Store\{Store,PartnerShop};
    use App\Services\UserBot\UserBotTelegram;
    function e($s) { return htmlspecialchars($s); }
    function check($ok,$message) { if (!$ok) throw new RuntimeException($message); }
    $root=dirname(__DIR__,2);
    foreach (['Support/JalaliDateFormatter','Services/UserBot/BotUsername','Services/BotAccountMessages',
        'Services/PartnerBotMenu','Services/Store/PartnerShop'] as $file) require "$root/app/$file.php";
    $user=User::$instance=new User;
    $session=PanelBotSession::$instance=new PanelBotSession;
    $tg=new UserBotTelegram;
    $item=Store::$item=(object)['id'=>1,'cost'=>50000,'revision'=>1,'stock'=>50,'category'=>'گیفت کارت',
        'kind'=>'text','title'=>'گیفت کارت بازی','instructions'=>'کد را در بخش کارت هدیه وارد کنید','description'=>''];
    $messages=[];
    $n=0;
    $step=function($text,$name=null) use ($tg,$session,$user,&$n,&$messages) {
        $tg->sent=$tg->files=[];
        PartnerShop::handle($session,$user,$text,++$n,$tg);
        check(count($tg->sent)>0,'Missing reply for '.$text);
        [$msg,$kb]=$tg->sent[0];
        $keys=array_column(array_merge(...$kb['keyboard']),'text');
        check(!in_array('⬅️ بازگشت',$keys,true) && !str_contains($msg,'با ارسال تعداد'),'Redundant navigation or prompt');
        if ($session->payload) check(in_array('↩️ بازگشت به منو',$keys,true),'Missing home button');
        if ($name) $messages[$name]=[$msg,$kb];
        return $msg;
    };
    $start=function($name=null) use ($step,$item) {
        $step(PartnerShop::MENU);
        $step('▫️ '.$item->category,$name==='quantity'?'products':null);
        $msg=$step('📦 '.$item->title,$name);
        check(str_ends_with($msg,'تعداد مورد نظر را وارد کنید'),'Quantity prompt');
    };
    $start('quantity');
    $step('۰','invalid');
    check(str_contains($step('۳','credit'),'کسری اعتبار') && Store::$orders===0,'Insufficient balance');
    Store::$units=['TEST<&>01','TEST-02'];
    $stale=clone $session;
    $receipt=$step('۲','codes');
    check(count($tg->sent)===1 && $tg->sent[0][2] && substr_count($receipt,'<tg-spoiler>')===2
        && str_contains($receipt,'TEST&lt;&amp;&gt;01') && str_ends_with($receipt,$item->instructions)
        && str_contains($receipt,'۱۴۰۵') && !str_contains($receipt,'تومان'),'Single protected receipt');
    PartnerShop::handle($stale,$user,'۲',$n,$tg);
    check(Store::$orders===1 && count($tg->sent)===1,'Duplicate purchase');
    $item->stock=0;
    $step(PartnerShop::MENU);
    $step('▫️ '.$item->category);
    check($step('📦 '.$item->title.' (ناموجود)','out')==='⚠️ این محصول در حال حاضر موجود نیست','Unavailable product');
    $item->stock=50;
    $item->kind='support'; $item->title='خدمات نصب'; $item->category='خدمات ویژه'; $item->instructions='';
    $start('support');
    check(str_contains($step('1','ticket'),'تیکت') && count($tg->sent)===1,'Missing ticket');
    $user->role=1;
    $start();
    check(!str_contains($step('۱','admin'),'تیکت'),'Admin ticket');
    $item->kind='file'; $item->title='بسته آموزشی'; $item->instructions='فایل‌ها را پس از دانلود باز کنید';
    Store::$units=['sample-1.pdf','sample-2.pdf'];
    $start();
    $step('٢','file');
    check(count($tg->files)===2 && count($tg->sent)===1 && str_ends_with($tg->files[1][1],'2/2'),'File delivery');
    $messages['file'][]=$tg->files;
    $item->kind='text'; $item->title='گیفت کارت بازی'; $item->instructions='';
    $start();
    Store::$units=['TEST-12345'];
    check(str_contains($step('1','one'),'<tg-spoiler>TEST-12345</tg-spoiler>') && count($tg->sent)===1,'One code');
    $start();
    $item->stock=0;
    check($step('1')===$messages['out'][0],'Unavailable after selection');
    $item->stock=50;
    foreach ([str_repeat('A',1500),str_repeat('🍏',1495),str_repeat('&',70)] as $unit) {
        $item->instructions=str_repeat('س',480);
        Store::$units=array_map(fn($i)=>$unit.$i,range(1,50));
        $start();
        $step('50');
        $seen=[];
        foreach ($tg->sent as [$text,$buttons,$protected]) {
            check($protected && strlen(mb_convert_encoding(html_entity_decode(strip_tags($text)),'UTF-16LE','UTF-8'))<=8192,'Message overflow');
            preg_match_all('~<tg-spoiler>(.*?)</tg-spoiler>~s',$text,$matches);
            foreach ($matches[1] as $value) $seen[]=html_entity_decode($value);
        }
        check($seen===Store::$units && str_ends_with($text,$item->instructions),'Split or missing code');
    }
    $start();
    $before=Store::$orders;
    $tg->fail=true;
    check(str_contains($step('50'),'دوباره خرید نکنید') && Store::$orders===$before+1,'Recovery');
    echo in_array('--json',$argv,true)?json_encode($messages,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR):"Partner shop messages passed\n";
}

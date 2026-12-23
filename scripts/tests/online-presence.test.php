<?php

// No project .env, migrations against live data, or live services. Default: SQLite
// :memory:. --mysql: CREATE/DROP only a random, dedicated test database using
// explicitly supplied SPEEDBOX_TEST_MYSQL_SOCKET or SPEEDBOX_TEST_MYSQL_PORT.
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$root = dirname(__DIR__, 2);
if (!extension_loaded('bcmath')) { fwrite(STDERR, "Enable bcmath for isolated financial regressions.\n"); exit(1); }
$loader = require $root.'/vendor/autoload.php';
$map = [];
foreach ($loader->getClassMap() as $class => $file) {
    foreach (['App\\' => 'app/', 'Database\\Factories\\' => 'database/factories/'] as $prefix => $directory) {
        if (!str_starts_with($class, $prefix)) continue;
        $path = $root.'/'.$directory.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (is_file($path)) $map[$class] = $path;
    }
}
$loader->addClassMap($map);
$loader->setPsr4('App\\', $root.'/app');
$mysql = in_array('--mysql', $argv, true);
$temporary = sys_get_temp_dir().'/speedbox-online-presence-'.bin2hex(random_bytes(10));
$database = $admin = null;
$checks = 0;
$check = static function ($ok, string $label) use (&$checks): void {
    if (!$ok) throw new RuntimeException($label);
    $checks++;
};
try {
    mkdir($temporary, 0700, true);
    foreach (['framework/cache/data', 'framework/views', 'framework/sessions', 'logs'] as $part) mkdir($temporary.'/storage/'.$part, 0700, true);
    foreach (['APP_ENV'=>'testing', 'APP_DEBUG'=>'false', 'APP_URL'=>'https://preventive.example.test',
        'APP_KEY'=>'base64:'.base64_encode(str_repeat('a', 32)), 'DB_CONNECTION'=>'sqlite', 'DB_DATABASE'=>':memory:', 'DB_URL'=>'',
        'CACHE_STORE'=>'file', 'SESSION_DRIVER'=>'array', 'QUEUE_CONNECTION'=>'sync', 'LOG_CHANNEL'=>'null',
        'APP_CONFIG_CACHE'=>$temporary.'/config.php', 'APP_ROUTES_CACHE'=>$temporary.'/routes.php', 'APP_EVENTS_CACHE'=>$temporary.'/events.php',
        'LARAVEL_STORAGE_PATH'=>$temporary.'/storage', 'SPEEDBOX_NODE_RATE_LIMIT'=>'1200', 'SPEEDBOX_NODE_IP_RATE_LIMIT'=>'12000'] as $key=>$value) {
        putenv("$key=$value"); $_ENV[$key]=$_SERVER[$key]=$value;
    }
    $app = require $root.'/bootstrap/app.php';
    $app->addAbsoluteCachePathPrefix($temporary);
    $app->useEnvironmentPath($temporary);
    $app->useStoragePath($temporary.'/storage');
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    if ($mysql) {
            $socket = getenv('SPEEDBOX_TEST_MYSQL_SOCKET') ?: '';
            $port = getenv('SPEEDBOX_TEST_MYSQL_PORT') ?: '';
            $check($socket !== '' || (ctype_digit($port) && (int) $port > 0 && (int) $port <= 65535), 'Explicit isolated MySQL socket/port required');
            $connection = ['driver'=>'mysql', 'host'=>'127.0.0.1', 'port'=>$port ?: 3306, 'unix_socket'=>$socket,
                'username'=>getenv('SPEEDBOX_TEST_MYSQL_USER') ?: 'root', 'password'=>getenv('SPEEDBOX_TEST_MYSQL_PASSWORD') ?: '',
                'database'=>'mysql', 'charset'=>'utf8mb4', 'collation'=>'utf8mb4_unicode_ci', 'prefix'=>'', 'strict'=>true,
                'options'=>[PDO::ATTR_EMULATE_PREPARES=>false]];
            config(['database.connections.preventive_admin'=>$connection]);
            $admin = DB::connection('preventive_admin');
            $database = 'speedbox_online_presence_test_'.bin2hex(random_bytes(10));
            $admin->statement("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $connection['database'] = $database;
        config(['database.default'=>'preventive', 'database.connections.preventive'=>$connection]);
        DB::setDefaultConnection('preventive');
        $check(DB::connection()->getDriverName() === 'mysql', 'Actual MySQL PDO driver');
        echo 'Test engine: MySQL '.DB::selectOne('SELECT VERSION() AS v')->v."; random disposable database only.\n";
    }
    foreach (glob($root.'/database/migrations/*.php') as $file) {
        // SQLite fixtures do not claim to support a full production installation.
        if (!$mysql && basename($file)==='2026_06_07_000001_expand_panel_bot_sessions_for_actions.php') continue;
        $class=Illuminate\Support\Str::studly(implode('_',array_slice(explode('_',basename($file,'.php')),4)));
        if(class_exists($class,false)){(new $class)->up();continue;}
        $migration=require $file;
        if (!$mysql && basename($file)==='2026_06_18_000001_add_account_snapshot_to_v2_user.php') {
            // This fixture starts with no imported accounts: no MySQL-only data backfill.
            Schema::table('v2_user', function ($table) {
                $table->string('account_plan_name')->nullable();
                $table->string('account_group_type', 20)->nullable();
                $table->unsignedBigInteger('account_tariff_group_id')->nullable();
                $table->string('account_plan_key', 50)->nullable();
            });
        } elseif(is_object($migration))$migration->up();else(new $class)->up();
    }
    Illuminate\Support\Facades\Http::preventStrayRequests();
    $check(!Schema::hasTable('speedbox_sessions') && !Schema::hasTable('speedbox_client_app_releases'), 'Public schema excludes app tables');
    $appRoutes=array_filter(app('router')->getRoutes()->getRoutes(),fn($route)=>preg_match('~client-app|app/(?:heartbeat|account-online)|speedbox-sessions~',$route->uri()));
    $check($appRoutes===[], 'Public routes exclude private app APIs');
    $status = app(App\Services\AccountOnlineStatus::class);
    $read = app(App\Http\Controllers\Api\PartnerAccountReadController::class);
    $control = app(App\Services\NodeControlService::class);
    $owner = (object) ['id'=>101,'role'=>2,'code'=>'alpha'];
    $other = (object) ['id'=>102,'role'=>2,'code'=>'beta'];
    $adminOwner = (object) ['id'=>103,'role'=>1,'code'=>'admin'];
    $request = function ($owner) { $q=Request::create('/api/panel/dashboard/online','GET');$q->setUserResolver(fn()=>$owner);return $q; };
    $json = fn($response)=>$response->getData(true);
    $makeUser = function($email,$t=0) { return DB::table('v2_user')->insertGetId(['email'=>$email,'password'=>'test','uuid'=>Illuminate\Support\Str::uuid(),'token'=>bin2hex(random_bytes(16)),'t'=>$t,'group_id'=>1,'device_limit'=>5,'transfer_enable'=>1099511627776,'expired_at'=>time()+86400,'created_at'=>time(),'updated_at'=>time()]); };
    $machine=App\Models\ServerMachine::forceCreate(['name'=>'Online presence fixture','token'=>bin2hex(random_bytes(24))]);
    $nodeA=App\Models\ProxyServer::forceCreate(['name'=>'A','machine_id'=>$machine->id,'type'=>'vmess','kernel'=>'xray','host'=>'a.test','port'=>'443','server_port'=>'443','enabled'=>true,'group_ids'=>[1]]);
    $nodeB=App\Models\ProxyServer::forceCreate(['name'=>'B','machine_id'=>$machine->id,'type'=>'vmess','kernel'=>'xray','host'=>'b.test','port'=>'443','server_port'=>'443','enabled'=>true,'group_ids'=>[1]]);
    $alias=App\Models\ProxyServer::forceCreate(['name'=>'Alias','machine_id'=>$machine->id,'type'=>'vmess','kernel'=>'xray','host'=>'alias.test','port'=>'443','server_port'=>'443','enabled'=>true,'parent_id'=>$nodeA->id,'group_ids'=>[1]]);
    $a=$makeUser('one@alpha.com');$b=$makeUser('alpha@custom.test');$c=$makeUser('three@beta.com');$stale=$makeUser('stale@alpha.com',time());
    $admission=app(App\Services\ConnectionAdmission::class);
    $leases=[];
    $acquire=function($node,$user,$ip)use($admission,&$leases,$check){$id=bin2hex(random_bytes(32));$data=['operation'=>'acquire','user_id'=>$user,'source_ip'=>$ip,'lease_id'=>$id];$check($admission->handle($node,$data)['allowed'],'Connection admitted');$leases[]=[$node,$data];};
    $check($status->summary()===['users'=>0,'ips'=>0],'Recent traffic alone does not make a user online');
    $acquire($nodeA,$a,'192.0.2.1');$acquire($nodeB,$a,'192.0.2.1');
    $check($status->summary()===['users'=>1,'ips'=>1],'Same account/IP across nodes counted once globally');
    $acquire($nodeA,$a,'192.0.2.2');$acquire($nodeA,$b,'192.0.2.1');$acquire($nodeB,$c,'192.0.2.3');
    $check($status->summary()===['users'=>3,'ips'=>4],'Users and account/IP pairs remain distinct');
    $check($status->summary('alpha')===['users'=>2,'ips'=>3],'Partner summary includes all supported ownership forms');
    $check($status->summary('beta')===['users'=>1,'ips'=>1],'Other partner isolated');
    $check($status->summary('a%')===['users'=>0,'ips'=>0],'SQL wildcards in owner code are escaped');
    $counts=$status->nodeUserCounts([$nodeA->id,$nodeB->id,$nodeA->id]);
    $check($counts[$nodeA->id]===2 && $counts[$nodeB->id]===2,'Per-node unique users, not IPs or global count');
    $check($status->nodeUserCounts([])===[],'Empty node request');
    // Live leases are counted only after a fresh report confirms a running kernel.
    $check($control->stateFor($nodeA)['online_users']===0, 'Live leases without a node report do not imply a running kernel');
    foreach ([$nodeA,$nodeB] as $node) $control->report($node,['metrics'=>['kernel_status'=>true,'runtime_state'=>'ready']]);
    Illuminate\Support\Facades\Cache::put('speedbox:node:'.$nodeA->id.':online',[$stale=>9],300);
    $check($control->stateFor($nodeA)['online_users']===2,'Node count ignores stale report cache');
    $check($control->stateFor($alias)['online_users']===2,'Alias uses parent runtime leases');
    $response=$read->onlineSummary($request($owner),$status);
    $check($json($response)['data']===['usersOnline'=>2,'onlineIps'=>3],'Authenticated lightweight dashboard endpoint');
    $check(str_contains($response->headers->get('Cache-Control'),'no-store'),'Live summary is not browser-cached');
    $check($json($read->onlineSummary($request($adminOwner),$status))['data']['usersOnline']===3,'Admin sees global count');
    foreach ([null,(object)['role'=>2,'code'=>'']] as $bad) {
        try{$read->onlineSummary($request($bad),$status);throw new RuntimeException('Unauthorized summary accepted');}
        catch(Symfony\Component\HttpKernel\Exception\HttpException $e){$check($e->getStatusCode()===($bad?403:401),'Summary denies missing auth or partner code');}
    }
    DB::connection()->enableQueryLog();DB::connection()->flushQueryLog();
    $nodes=$json(app(App\Http\Controllers\Api\Admin\InfrastructureController::class)->nodes())['data'];
    $queries=array_filter(DB::getQueryLog(),fn($q)=>str_contains($q['query'],'speedbox_connection_leases'));
    $check(count($queries)===1,'Whole node list aggregates leases once, without N+1 queries');DB::connection()->disableQueryLog();
    $nodeMap=array_column($nodes,null,'id');$check($nodeMap[$alias->id]['runtime']['online_users']===2,'Node API preserves alias sharing');
    $control->report($nodeA,['metrics'=>['active_users'=>0,'kernel_status'=>true]]);
    $check(Illuminate\Support\Facades\Cache::get('speedbox:node:'.$nodeA->id.':online')===[],'Omitted online field with explicit zero metrics clears legacy cache');
    $check($control->stateFor($nodeA)['online_users']===2,'A delayed empty report cannot erase live leases');
    $control->report($nodeA,['online'=>[$a=>1],'metrics'=>['active_users'=>1,'kernel_status'=>true]]);
    $control->report($nodeA,['metrics'=>['kernel_status'=>true]]);
    $check(count(Illuminate\Support\Facades\Cache::get('speedbox:node:'.$nodeA->id.':online'))===1,'Missing snapshot is not treated as zero without evidence');
    $control->report($nodeA,['online'=>[]]);
    $check(Illuminate\Support\Facades\Cache::get('speedbox:node:'.$nodeA->id.':online')===[],'Explicit empty online array clears snapshot');
    if ($mysql) {
        Illuminate\Support\Facades\Cache::put('dash:panel',['usersTotal'=>4,'partnersTotal'=>0,'usersOnline'=>999,'usersExpired'=>0],10);
        $cards=$json(app(App\Http\Controllers\Api\Admin\DashboardAdminController::class)->cards($request($adminOwner)));
        $check($cards['panelStatus']['usersOnline']===3 && $cards['panelStatus']['onlineIps']===4,'Admin full cards override a warm stale online cache');
        $cards=$json(app(App\Http\Controllers\Api\DashboardPanelController::class)->cards($request($owner)));
        $check($cards['panelStatus']['usersOnline']===2 && $cards['panelStatus']['onlineIps']===3,'Partner full cards use the same live ownership-scoped summary');
    }
    // Releasing one of a user's two nodes must not make that user globally offline.
    [$node,$data]=$leases[0];$data['operation']='release';$admission->handle($node,$data);
    $check($status->summary()['users']===3 && $status->summary()['ips']===4,'Cross-node duplicate release preserves global pair');
    foreach(array_slice($leases,1) as [$node,$data]){$data['operation']='release';$admission->handle($node,$data);}
    $check($status->summary()===['users'=>0,'ips'=>0],'Disconnecting the last sessions becomes zero immediately');
    $check($control->stateFor($nodeA)['online_users']===0,'Node immediately follows final release');
    $acquire($nodeB,$a,'192.0.2.5');DB::table('speedbox_connection_leases')->update(['expires_at'=>time()-1]);
    $check($status->summary()===['users'=>0,'ips'=>0],'Expired leases do not remain online after a missed release');
    $check($status->nodeUserCounts([$nodeB->id])===[],'Expired node leases ignored');
    $acquire($nodeA,$a,'192.0.2.6');DB::table('v2_user')->where('id',$a)->delete();
    $check($status->summary()===['users'=>0,'ips'=>0] && $status->nodeUserCounts([$nodeA->id])===[],'Deleted accounts cannot leave ghost online counts');
    // Billing and admission share the account, but presence must never start its expiry clock.
    $table = fn ($id) => DB::table('v2_user')->where('id', $id);
    $check((int) $table($b)->value('v2ray_last_seen_at') > 0 && (int) $table($b)->value('t') === 0, 'Release does not start billing');
    $acquire($nodeB, $b, '192.0.2.9');
    $lease = end($leases)[1];
    $renew = array_replace($lease, ['operation' => 'renew']);
    $check(!$admission->handle($nodeB, array_replace($renew, ['lease_id' => 'wrong']))['allowed'], 'Stale renewal denied');
    $check($admission->handle($nodeB, $renew)['allowed'], 'Owner renewal accepted');
    $table($b)->update(['v2ray_last_seen_at' => null]);
    $expired = time() - 3;
    DB::table('speedbox_connection_leases')->where('user_id', $b)->update(['expires_at' => $expired]);
    $admission->pruneExpired();
    $check((int) $table($b)->value('v2ray_last_seen_at') === $expired - $admission::TTL, 'Missed release retains last grant time');
    $check(!$admission->handle($nodeB, $renew)['allowed'], 'Expired ID cannot be renewed');

    $nodeA->rate = 1;
    $nodeA->rate_time_enable = true;
    $nodeA->rate_time_ranges = [['start' => '04:00', 'end' => '04:59', 'rate' => 2]];
    $controller = app(App\Http\Controllers\Api\Node\NodeController::class);
    $send = function ($rows) use ($nodeA, $controller) {
        $req = Request::create('/report', 'POST', ['traffic_v2' => $rows]);
        $req->attributes->set('speedbox_node', $nodeA);
        return $controller->report($req)->getData(true);
    };
    $at = strtotime('yesterday 04:15:20');
    $packet = ['user_id' => $b, 'generation' => 0, 'u' => 123, 'd' => 0,
        'captured_at' => $at, 'id' => bin2hex(random_bytes(16))];
    $otherDay = array_replace($packet, ['captured_at' => strtotime('today midnight'), 'id' => bin2hex(random_bytes(16))]);
    $ack = $send([$packet, $otherDay]);
    $check($ack['data'] && hash_equals(hash('sha256', $packet['id'].$otherDay['id']), $ack['traffic_receipt']), 'Committed batch receipt');
    $send([$otherDay, $packet]);
    $check((int) $table($b)->value('u') === 369, 'Tariff at capture, retry idempotent');
    $check(DB::table('v2_stat_user')->where('user_id', $b)->count() === 2, 'Separate daily usage');
    $check((int) $table($b)->value('t') === strtotime('today midnight'), 'Old replay never moves activity backwards');
    $plan = DB::table('v2_plan')->insertGetId(['name'=>'lab','group_id'=>1,'transfer_enable'=>100,'reset_traffic_method'=>0,'created_at'=>time(),'updated_at'=>time()]);
    $requestReset = Request::create('/', 'POST', ['confirmed'=>true, 'reason'=>'Lab']);
    $requestReset->setUserResolver(fn () => (object) ['id'=>42,'role'=>1,'email'=>'admin@example.test']);
    $mixed = app(App\Services\SubscriptionTrafficReset::class)->generationAfterReset($table($b)->first());
    $check($mixed['v2ray_legacy_generation'] === 1 && $mixed['subscription_generation'] === 1, 'Legacy support isolated to one period');
    $table($b)->update($mixed + ['u'=>0, 'last_reset_at'=>time()]);
    $control->report($nodeA, ['traffic'=>[$b=>[7,0]]]);
    $send([array_replace($packet, ['id'=>bin2hex(random_bytes(16))])]);
    $check((int) $table($b)->value('u') === (int) round(7 * $nodeA->effectiveRate()), 'Legacy report counted but stale versioned report excluded');
    $table($b)->increment('subscription_generation');
    $legacyBefore = $table($b)->value('u');
    $control->report($nodeA, ['traffic'=>[$b=>[7,0]]]);
    $check($table($b)->value('u') === $legacyBefore, 'Legacy fallback ends with period');
    foreach ([$nodeA, $nodeB] as $runtime) {
        Illuminate\Support\Facades\Cache::put('speedbox:node:'.$runtime->id.':capabilities', ['subscription-generation-v1'], 600);
    }
    foreach (['manual', 'periodic'] as $mode) {
        foreach ([0, 2] as $generation) {
            $table($b)->update(['u'=>600,'d'=>0,'expired_at'=>time()+86400*40,'plan_id'=>$plan,'account_group_type'=>'time',
                'account_reset_traffic_method'=>0,'subscription_generation'=>$generation,'next_reset_at'=>time()-10]);
            if ($mode === 'manual') app(App\Http\Controllers\Api\Admin\AccountOperationsController::class)->resetTraffic($requestReset, $b);
            else app(App\Services\SubscriptionTrafficReset::class)->tick();
            $check((int) $table($b)->value('subscription_generation') === $generation+1, "$mode advances generation");
            $packet['generation'] = $generation;
            $packet['id'] = bin2hex(random_bytes(16));
            $send([$packet]);
            $check((int) $table($b)->value('u') === 0, "$mode late sample excluded");
            $table($b)->update(['last_reset_at' => $at-5]);
            $split = array_replace($packet, ['id'=>bin2hex(random_bytes(16)), 'samples'=>[[$at-10,100,0],[$at,23,0]]]);
            $send([$split]);
            $send([$split]);
            $check((int) $table($b)->value('u') === 46, "$mode post-reset samples before user sync charged exactly once");
            $table($b)->increment('subscription_generation');
            $send([array_replace($split, ['generation'=>$generation+1, 'id'=>bin2hex(random_bytes(16))])]);
            $check((int) $table($b)->value('u') === 46, 'Plan switch never accepts old-generation samples');
        }
    }
    $uid = $makeUser('partition@alpha.com');
    $nodeA->rate_time_enable = false;
    $table($uid)->update(['device_limit'=>1, 'transfer_enable'=>128*1024*1024]);
    $acquire($nodeA,$uid,'192.0.2.11');
    $first = end($leases)[1];
    $owners = fn () => DB::table('speedbox_connection_leases')->where('user_id',$uid);
    $batch = function ($node, $item, $extra=true) use ($controller, $admission) {
        unset($item['operation']);
        $req = Illuminate\Http\Request::create('/', 'POST', ['leases'=>[$item], 'continuity'=>$extra]);
        $req->attributes->set('speedbox_node', $node);
        return $controller->renewConnectionLeases($req, $admission)->getData(true)['results'][0];
    };
    $check(!isset($batch($nodeA,$first,false)['continuity']), 'Legacy node has no extended rights');
    $grant = $batch($nodeA,$first)['continuity'];
    $check($grant['bytes'] === 64*1024*1024 && $grant['seconds'] === 300 && $grant['identity'] === hash('sha256',$table($uid)->value('uuid')), 'Bounded account-specific grant');
    $owners()->update(['expires_at'=>time()-1]);
    $admission->pruneExpired();
    $check($owners()->count()===1 && ($status->nodeUserCounts([$nodeA->id])[$nodeA->id]??0)===0,'Seat held without ghost online status');
    $second = array_replace($first,['source_ip'=>'192.0.2.12','lease_id'=>bin2hex(random_bytes(16))]);
    $check(!$admission->handle($nodeB,$second)['allowed'],'No IP slot reuse during partition');
    $acquire($nodeB,$uid,$first['source_ip']);
    $shared = end($leases)[1];
    $check($batch($nodeB,$shared)['continuity']['bytes']===32*1024*1024, 'Other node reservations included');
    $table($uid)->update(['expired_at'=>time()+95]);
    $check($batch($nodeA,$first)['continuity']['seconds']<=95,'Rejoin before account expiry');
    $table($uid)->update(['expired_at'=>time()+28]);
    $short = $batch($nodeA,$first);
    $check(!isset($short['continuity']) && $short['ttl']<=28,'Short subscription caps response');
    $table($uid)->update(['expired_at'=>time()+500, 'u'=>128*1024*1024]);
    $check(!$batch($nodeA,$first)['allowed'],'No permit after quota');
    $table($uid)->update(['u'=>0, 'banned'=>1]);
    $check(!$batch($nodeA,$first)['allowed'],'Revocation after reconnect');
    $table($uid)->update(['banned'=>0]);
    $owners()->update(['reserved_until'=>time()-1,'expires_at'=>time()-1]);
    $check(!$batch($nodeA,$first)['allowed'] && $admission->handle($nodeB,$second)['allowed'],'Expired seat reusable, old renew rejected');
    $heldUser = $makeUser('predecessor@alpha.com');
    $table($heldUser)->update(['device_limit'=>1]);
    $acquire($nodeA,$heldUser,'192.0.2.50');
    $old = end($leases)[1];
    $check($batch($nodeA,$old)['continuity']['bytes']===256*1024*1024,'Emergency cap');
    $acquire($nodeA,$heldUser,'192.0.2.50');
    $replacement = end($leases)[1];
    $admission->handle($nodeA,array_replace($replacement,['operation'=>'release']));
    $check(!$batch($nodeA,$old)['allowed'], 'Replaced owner cannot renew');
    $check(!$admission->handle($nodeB,array_replace($second,['user_id'=>$heldUser]))['allowed'], 'Replacement release cannot free offline slot');
    $seen = $unknown = [];
    $status->counts([$heldUser],$unknown,$seen);
    $check(!isset($seen[$heldUser]),'Guard-only rows do not publish invalid last-seen times');
    $check($admission->handle($nodeB,array_replace($second,['user_id'=>$heldUser,'source_ip'=>'192.0.2.50']))['allowed'],'Same IP still shared');
    $offlineUser = $makeUser('offline-policy@alpha.com');
    $ends = time()+86400;
    $table($offlineUser)->update(['expired_at'=>$ends,'device_limit'=>1,'speed_limit'=>8]);
    $policy = fn () => $control->usersFor($nodeA)->firstWhere('id',$offlineUser);
    $check((int)$policy()->offline_until===$ends && (int)$policy()->speed_limit===8,'Node receives expiry and speed for a user who has never connected');
    $table($offlineUser)->update(['expired_at'=>null]);
    $check((int)$policy()->offline_until===0,'No-expiry explicitly advertised');
    $table($offlineUser)->update(['banned'=>1]);
    $check($policy()===null, 'Blocked user never enters node snapshot');
    $table($offlineUser)->update(['banned'=>0,'expired_at'=>time()-1]);
    $check($policy()===null, 'Expired user never enters node snapshot');
    $table($offlineUser)->update(['expired_at'=>$ends]);
    $resume = function ($node, $ips) use ($controller,$admission,$offlineUser) {
        $items = array_map(fn($ip)=>['user_id'=>$offlineUser,'source_ip'=>$ip,'lease_id'=>bin2hex(random_bytes(32))],$ips);
        $req = Request::create('/', 'POST', ['leases'=>$items, 'resume'=>true]);
        $req->attributes->set('speedbox_node',$node);
        return $controller->renewConnectionLeases($req,$admission)->getData(true)['results'];
    };
    $returned = $resume($nodeA,['192.0.2.71','192.0.2.72']);
    $check($returned[0]['allowed'] && !$returned[1]['allowed'] && !isset($returned[1]['revoked']) && !isset($returned[0]['continuity']),'Reconcile offline IPs against current global device limit');
    $check($resume($nodeB,['192.0.2.71'])[0]['allowed'] && !$resume($nodeB,['192.0.2.73'])[0]['allowed'],'Global count shared between recovered nodes');
    $table($offlineUser)->update(['u'=>1099511627776]);
    $check(($resume($nodeA,['192.0.2.71'])[0]['revoked']??false) && $policy()===null,'Quota applied on recovery');
    $late = $makeUser('delayed@alpha.com');
    $table($late)->update(['transfer_enable'=>128*1024*1024]);
    $history = [];
    for ($hour=28;$hour>=1;$hour--) {
        $history[] = ['id'=>bin2hex(random_bytes(16)), 'user_id'=>$late, 'generation'=>0,
            'captured_at'=>time()-3600*$hour, 'u'=>16*1024*1024, 'd'=>32*1024*1024];
    }
    $send($history);
    $send(array_reverse($history));
    $check((int)$table($late)->value('u')===28*16*1024*1024 && (int)$table($late)->value('d')===28*32*1024*1024,
        '28 hours above quota still charged exactly once');
    $check(!$control->usersFor($nodeA)->firstWhere('id',$late),'Recovered node list excludes depleted accounts');

    // Use V2Ray's real report endpoint as the reference for the same increments
    // from a managed account, including a second device and a Tehran midnight.
    $reference = $makeUser('reference@alpha.com');
    $managed = $makeUser('managed@alpha.com');
    $table($managed)->update(['service_type'=>'outline', 'u'=>1234, 'd'=>5678]);
    $midnight = strtotime('today midnight Asia/Tehran');
    $before = $midnight - 1;
    $events = [];
    foreach ([[$before,10,20], [$before,5,9], [$midnight,0,100], [$midnight,7,4]] as [$at,$up,$down]) {
        $events[] = ['id'=>bin2hex(random_bytes(16)), 'user_id'=>$reference, 'generation'=>0,
            'captured_at'=>$at, 'u'=>$up, 'd'=>$down];
    }
    $send($events);
    $send($events);
    // Seed counters that predate the update. Do not turn them into today's usage.
    $second = $makeUser('unrelated@beta.com');
    $instance = App\Models\OutlineInstance::create(['name'=>'Traffic fixture', 'owner_id'=>bin2hex(random_bytes(16)),
        'managed_server_id'=>1, 'endpoint_host'=>'outline.example.test', 'port'=>8388]);
    foreach ([$managed, $second] as $uid) $table($uid)->update(['service_type'=>'outline', 'outline_instance_id'=>$instance->id]);
    $keys = [];
    foreach ([[$managed,1,1234,5678], [$managed,2,0,0], [$second,1,0,0]] as [$uid,$device,$up,$down]) {
        $keys[] = $key = bin2hex(random_bytes(16));
        App\Models\OutlineProfile::create(['user_id'=>$uid, 'instance_id'=>$instance->id, 'device'=>$device,
            'identity'=>$key, 'secret'=>bin2hex(random_bytes(24)), 'uploaded'=>$up, 'downloaded'=>$down]);
    }
    $outline = app(App\Services\OutlineService::class);
    $ingest = new ReflectionMethod($outline, 'ingest');
    $write = function (int $at, int $up, int $down, int $otherUp) use ($outline, $instance, $keys, $ingest) {
        Illuminate\Support\Carbon::setTestNow(Illuminate\Support\Carbon::createFromTimestamp($at));
        try {
            $metrics = [$keys[0]=>['up'=>1234+$up, 'down'=>5678+$down], $keys[1]=>['up'=>5, 'down'=>9],
                $keys[2]=>['up'=>$otherUp, 'down'=>10]];
            $ingest->invoke($outline, $instance, $metrics);
            $ingest->invoke($outline, $instance, $metrics);
        } finally {
            Illuminate\Support\Carbon::setTestNow();
        }
    };
    $write($before, 10, 20, 800);
    $write($midnight, 10, 120, 1600);
    $write($midnight, 17, 124, 2400);
    DB::beginTransaction();
    $write($midnight, 500, 500, 3200);
    DB::rollBack();
    $check((int)$table($managed)->value('u')===1234+22 && (int)$table($managed)->value('d')===5678+133,
        'Outline quota only advances once, previous balance intact');
    $check((int)DB::table('v2_stat_user')->where('user_id',$second)->sum('u')===2400, 'Batch increments isolated per user');
    $details = function ($actor, $email, $page=1) use ($adminOwner) {
        $req = Request::create('/users/traffic-records','GET',compact('email','page')+['per_page'=>1]);
        $req->setUserResolver(fn()=>$actor);
        $controller = $actor === $adminOwner ? app(App\Http\Controllers\Api\Admin\UserAdminController::class)
            : app(App\Http\Controllers\Api\PanelController::class);
        return $controller->trafficRecords($req);
    };
    foreach ([1=>[$midnight,7,104], 2=>[$before,15,29]] as $page=>[$at,$up,$down]) {
        $expected = $json($details($adminOwner,'reference@alpha.com',$page));
        $row = $expected['data'][0];
        $check($row['day']===date('Y-m-d',$at) && (int)$row['upload']===$up && (int)$row['download']===$down
            && (int)$row['total']===$up+$down && $expected['meta']['total']===2, 'V2Ray reference by Tehran day');
        foreach ([$adminOwner,$owner] as $actor) {
            $check($json($details($actor,'managed@alpha.com',$page))===$expected, 'Managed traffic matches V2Ray page exactly');
        }
    }
    $check($details($other,'managed@alpha.com')->getStatusCode()===403, 'Traffic ownership enforced');

    echo 'ONLINE PRESENCE OK: '.$checks.' checks; '.($mysql?'real MySQL disposable database':'SQLite :memory: fixture').PHP_EOL;

} catch (Throwable $error) {
    fwrite(STDERR, 'ONLINE PRESENCE FAILED: '.$error->getMessage()."\n");
    $failed=true;
} finally {
        if ($database !== null && $admin !== null) {
            try { DB::disconnect('preventive'); $admin->statement("DROP DATABASE `$database`"); }
            catch (Throwable $error) { fwrite(STDERR,"Test database cleanup failed: $database\n");$failed=true; }
        }
        if (is_dir($temporary)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temporary,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($temporary);
        }
}
exit(isset($failed) ? 1 : 0);

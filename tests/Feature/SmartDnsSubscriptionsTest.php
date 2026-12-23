<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Admin\SmartDnsController;
use App\Models\{ManagedServer, ServerTunnel, SmartDnsInstance, VpnOperation};
use App\Services\{BotAccountMessages, SmartDnsComparison, SmartDnsGaming, SmartDnsGamingEvidence, SmartDnsKnowledge, SmartDnsLab, SmartDnsProxyPilot, SmartDnsPublisherRegistry, SmartDnsRuleBank, SmartDnsService, SubscriptionServiceType, TransactionServiceSnapshot, VpnServiceRetirement};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Queue};
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class SmartDnsSubscriptionsTest extends ReservationTestCase
{
    private SmartDnsInstance $instance;

    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2026_12_15_000002_defer_vpn_cleanup.php'))->up();
        config(['smartdns.allow_automatic' => true]);
        foreach ([
            '2026_10_08_000001_create_speedbox_infrastructure_tables',
            '2026_10_18_000002_create_speedbox_tunnels',
            '2026_10_20_000001_add_network_tunnel_engines',
            '2026_11_24_000003_create_speedbox_vpn_operations',
            '2026_11_25_000002_add_vpn_transfer_context',
            '2026_11_26_000001_create_speedbox_smart_dns',
            '2026_12_04_000001_add_smart_dns_ingress',
            '2026_12_09_000001_create_speedbox_smart_dns_lab',
            '2026_12_09_000002_add_smart_dns_proxy_pilots',
            '2026_12_09_000003_add_smart_dns_gaming_control',
            '2026_12_09_000004_add_smart_dns_knowledge_and_gaming_management',
            '2026_12_10_000001_smart_dns_registration_proofs',
            '2026_12_10_000002_smart_dns_evidence_scopes',
            '2026_12_10_000003_smart_dns_ownership_artifacts',
            '2026_12_10_000004_smart_dns_ordinary_lease_deadline',
            '2026_12_10_000005_smart_dns_network_handoffs',
            '2026_12_11_000001_add_smart_dns_domain_routes',
            '2026_11_27_000001_create_speedbox_ipsec',
            '2026_11_27_000002_add_managed_service_setup_settings',
            '2026_10_10_000003_create_connection_admission_leases',
            '2026_12_03_000001_add_wireguard_peer_activity',
        ] as $migration) {
            (require database_path("migrations/$migration.php"))->up();
        }
        Queue::fake();
        $host = ManagedServer::create(['name' => 'DNS ingress', 'host' => 'dns.example.test',
            'ssh_port' => 22, 'ssh_user' => 'root', 'auth_type' => 'password']);
        $response = app(SmartDnsController::class)->save(Request::create('/', 'POST', [
            'name' => 'Smart DNS', 'managed_server_id' => $host->id, 'dns_primary' => '8.8.8.8',
            'doh_host' => 'doh.example.test', 'configuration' => ['upstream' => '1.1.1.1', 'upstream_port' => 53, 'domains' => []],
        ]), app(SmartDnsService::class));
        $this->instance = SmartDnsInstance::findOrFail($response->getData(true)['data']['id']);
        $this->instance->update(['status' => 'ready', 'last_synced_at' => now()]);
        DB::table('v2_plan')->whereIn('id', [10, 20])->update([
            'service_type' => 'smartdns', 'smart_dns_instance_id' => $this->instance->id, 'transfer_enable' => 0, 'device_limit' => 1,
        ]);
    }

    public function test_private_ios_profile_follows_live_entitlement_and_keeps_stable_identifiers(): void
    {
        $dns = app(SmartDnsService::class);
        $user = $this->account(865, time() + 7200);
        $portal = '/s/'.$user->token;
        $output = '/smart-dns/profile.mobileconfig';
        $this->get($portal)->assertOk()->assertDontSee('پروفایل iOS');
        $this->post($output, ['ticket' => 'bad'])->assertForbidden();
        $capability = (new \ReflectionMethod($dns, 'profileCapability'))->invoke($dns, $this->instance);
        \Illuminate\Support\Facades\Cache::put($capability, true, 600);
        $this->assertArrayNotHasKey('ios_profile', $dns->details($user));
        $this->instance->update(['doh_port' => 2083]);
        $this->profileReady($this->instance, [$this->instance->dns_primary]);
        $details = $dns->details($user);
        $this->get($portal)->assertOk()->assertSee($output)
            ->assertSeeInOrder(['DNS اصلی', 'آدرس اختصاصی DoH', 'پروفایل <bdi dir="ltr">iOS</bdi>', '>دانلود</button>'], false);
        $download = $this->post($output, ['ticket' => $details['ios_profile']])->assertOk()
            ->assertHeader('Content-Type', \App\Services\SmartDnsIosProfile::TYPE)
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', $download->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $download->headers->get('Cache-Control'));
        $xml = $download->getContent();
        $doc = new \DOMDocument();
        $this->assertTrue($doc->loadXML($xml, LIBXML_NONET));
        $xp = new \DOMXPath($doc);
        $this->assertSame(1, $xp->query('/plist/dict/array/dict')->length);
        $this->assertSame(2083, parse_url($details['doh'], PHP_URL_PORT));
        $this->assertSame(str_replace(':2083/', '/', $details['doh']), $xp->evaluate('string(//key[.="ServerURL"]/following-sibling::string[1])'));
        $this->assertSame([$this->instance->dns_primary], $this->profileAddresses($xml));
        $this->assertSame('HTTPS', $xp->evaluate('string(//key[.="DNSProtocol"]/following-sibling::string[1])'));
        $this->assertStringNotContainsString($user->token, $xml);
        $this->assertStringNotContainsString('com.apple.security.', $xml);
        $acct = DB::table('v2_user')->where('id', $user->id);
        $acct->update(['expired_at' => time() + 14400]);
        $this->assertSame($xml, $this->post($output, ['ticket' => $details['ios_profile']])->getContent());
        $acct->update(['banned' => 1]);
        $this->post($output, ['ticket' => $details['ios_profile']])->assertForbidden();
        $acct->update(['banned' => 0, 'token' => str_repeat('f', 32)]);
        $this->post($output, ['ticket' => $details['ios_profile']])->assertForbidden();
        $changed = $dns->details($acct->first());
        $this->assertNotSame($changed['doh'], $details['doh']);
        $this->instance->update(['doh_host' => 'new.example.test']);
        $this->post($output, ['ticket' => $changed['ios_profile']])->assertForbidden();
        $acct->update(['expired_at' => time() - 1]);
        $this->assertEmpty($dns->details($acct->first())['ios_profile'] ?? null);
    }

    public function test_dns_renewal_preview_matches_immediate_activation_even_in_reserve_mode(): void
    {
        (require database_path('migrations/2026_06_18_000002_add_partner_access_to_tariff_groups.php'))->up();
        $controller = app(\App\Http\Controllers\Api\UserBotWebhookController::class);
        $preview = new \ReflectionMethod($controller, 'buildUserBotOrderSummaryText');
        $purchases = app(\App\Services\PanelAccountActionService::class);
        $policy = app(\App\Services\SubscriptionReservationService::class);
        DB::table('v2_plan')->where('id', 10)->update(['reset_traffic_method' => 0]);

        foreach ([[1, 2, 3600], [2, 3, 3600], [1, 3, -60]] as $index => [$ownerId, $mode, $remaining]) {
            \App\Services\RuntimeSetting::set('renew_order_event_id', $mode);
            $account = $this->account(900 + $index, time() + $remaining);
            $owner = DB::table('panel_users')->find($ownerId);
            $request = Request::create('/', 'GET', ['email' => $account->email]);
            $request->setUserResolver(fn () => $owner);
            $summary = app(\App\Http\Controllers\Api\SubscriptionReservationController::class)->show($request)->getData(true)['data'];
            $this->assertFalse($summary['account_has_periodic_reset']);
            $expected = $remaining > 0 ? 'مدت طرح بلافاصله به اعتبار فعلی اضافه می‌شود' : 'اعتبار جدید بلافاصله از همان زمان شروع می‌شود';
            $this->assertStringContainsString($expected, $summary['renewal_notice']);

            $session = new \App\Models\UserBotSession();
            $session->account_email = $account->email;
            $message = $preview->invoke($controller, $session, 'renew_account',
                ['plan_key' => '1_1m', 'title' => 'یک‌ماهه', 'group_name' => 'آزمایشی'], null, 1000, 'مبلغ');
            $this->assertStringContainsString($expected, $message);
            $this->assertStringNotContainsString('رزرو می‌شود', $message);

            $now = time();
            $result = $purchases->renewAccountForPanelUser($owner, $account->email, '1m', 1);
            $this->assertTrue($result['ok']);
            $this->assertFalse($result['reserved']);
            $this->assertNull($policy->current((int) $account->id));
            if ($remaining > 0) $this->assertSame((int) $account->expired_at + 30 * 86400, (int) $result['expired_at']);
            else $this->assertGreaterThanOrEqual($now + 30 * 86400, (int) $result['expired_at']);
            $this->assertStringContainsString('با موفقیت تمدید شد', BotAccountMessages::renewal($account, $result, 'آزمایشی'));
        }
    }

    private function profileReady(SmartDnsInstance $host, array $addresses): void
    {
        $service = app(SmartDnsService::class);
        $key = (new \ReflectionMethod($service, 'profileCapability'))->invoke($service, $host);
        app('cache')->put($key, ['host' => $host->doh_host, 'addresses' => $addresses, 'checked_at' => time()], 120);
        $this->mock(\App\Services\SmartDnsProfileProbe::class)->shouldReceive('ready')->andReturn(true);
    }

    private function profileAddresses(string $xml): array
    {
        $doc = new \DOMDocument();
        $this->assertTrue($doc->loadXML($xml, LIBXML_NONET));
        $values = (new \DOMXPath($doc))->query('//key[.="DNSSettings"]/following-sibling::dict[1]/key[.="ServerAddresses"]/following-sibling::array[1]/string');
        return array_map(fn ($item) => $item->textContent, iterator_to_array($values));
    }

    public function test_both_telegram_paths_deliver_only_in_private_and_protect_the_file(): void
    {
        $dns = app(SmartDnsService::class);
        $user = $this->account(866, time() + 3600);
        $alias = '8.8.8.9';
        $this->instance->update(['dns_secondary' => $alias, 'configuration' =>
            array_replace($this->instance->configuration, ['secondary_dns_address' => $alias])]);
        $this->profileReady($this->instance, [$this->instance->dns_primary, $alias]);
        $docs = 0;
        \Illuminate\Support\Facades\Http::fake(function ($request) use (&$docs, $alias) {
            if (str_ends_with($request->url(), '/sendDocument')) {
                $docs++;
                $this->assertStringContainsString('protect_content', $request->body());
                $this->assertStringContainsString('SPEEDBOX.mobileconfig', $request->body());
                $this->assertStringContainsString('<string>'.$this->instance->dns_primary.'</string>', $request->body());
                $this->assertStringContainsString('<string>'.$alias.'</string>', $request->body());
                $this->assertStringContainsString('com.apple.dnsSettings.managed', $request->body());
                $this->assertStringContainsString('پروفایل iOS', $request->body());
            } elseif (($request['chat_id'] ?? null) === '-10019') {
                $this->assertStringNotContainsString('private-example', $request['text']);
            }
            return \Illuminate\Support\Facades\Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
        });
        $bot = new \App\Services\UserBot\UserBotTelegram('fixture');
        $bot->sendPurchasedAccount('62', $user, 'private-example', 'private-example', null);
        $bot->sendAccount('63', $user, 'private-example', 'private-example', null, true);
        $bot->sendAccount('-10019', $user, 'private-example', 'private-example', null, true);
        $this->assertSame(2, $docs);
    }

    public function test_reserved_443_suppresses_the_new_listener_and_keeps_the_custom_doh_port(): void
    {
        $host = $this->instance;
        $host->update(['doh_port' => 2083]);
        $service = app(SmartDnsService::class);
        $policy = new \ReflectionMethod($service, 'policy');
        $this->assertTrue($policy->invoke($service, $host)['profile_doh_443']);
        $host->server->update(['ssh_port' => 443]);
        $state = $policy->invoke($service, $host->fresh());
        $this->assertTrue($state['profile_port_reserved']);
        $this->assertSame(2083, $state['doh_port']);
        $this->assertArrayNotHasKey('proxy_listener', $state);
    }

    public function test_profile_delivery_requires_current_443_on_every_address_and_a_fresh_public_probe(): void
    {
        $host = $this->instance;
        $alias = '8.8.8.9';
        $host->update(['doh_port' => 2083, 'configuration' => $host->configuration + ['secondary_dns_address' => $alias]]);
        $service = app(SmartDnsService::class);
        $user = $this->account(867, time() + 7200);
        $key = (new \ReflectionMethod($service, 'profileCapability'))->invoke($service, $host);
        $addresses = [$host->dns_primary, $alias];
        $receipt = ['host' => $host->doh_host, 'addresses' => $addresses, 'checked_at' => time()];
        $this->mock(\App\Services\SmartDnsProfileProbe::class)->shouldNotReceive('ready');
        foreach ([true, $addresses, ['host' => 'old.example.test'] + $receipt,
            ['addresses' => [$alias]] + $receipt, ['checked_at' => time() - 121] + $receipt] as $old) {
            app('cache')->put($key, $old);
            $details = $service->details($user);
            $this->assertArrayNotHasKey('ios_profile', $details);
            $this->assertSame(2083, parse_url($details['doh'], PHP_URL_PORT));
        }
        $this->profileReady($host, $addresses);
        $details = $service->details($user);
        $this->assertNull(parse_url($details['profile_server'], PHP_URL_PORT));
        $this->assertSame(parse_url($details['doh'], PHP_URL_PATH), parse_url($details['profile_server'], PHP_URL_PATH));
        $probe = $this->mock(\App\Services\SmartDnsProfileProbe::class);
        $probe->shouldReceive('ready')->withArgs(fn ($id, $name, $ips, $secret, $delivery) =>
            $delivery && $name === $host->doh_host && $ips === $addresses)->times(3)->andReturn(false);
        $route = '/smart-dns/profile.mobileconfig';
        $this->post($route, ['ticket' => $user->id.'.'.(time() + 60).'.'.str_repeat('0', 64)])->assertForbidden();
        $this->post($route, ['ticket' => $details['ios_profile']])->assertForbidden();
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        $bot = new \App\Services\UserBot\UserBotTelegram('fixture');
        $bot->sendPurchasedAccount('62', $user, 'private', 'private', null);
        $bot->sendAccount('63', $user, 'private', 'private', null, true);
        \Illuminate\Support\Facades\Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/sendDocument'));
    }

    public function test_domain_drafts_can_be_reopened_and_compared_before_publication(): void
    {
        $scope = ['service_id' => $this->instance->id];
        $inventory = app(\App\Services\SmartDnsInventory::class);
        $registry = app(SmartDnsPublisherRegistry::class);
        $controller = app(\App\Http\Controllers\Api\Admin\SmartDnsLabController::class);
        $record = ['domain' => 'signin.game.example.net', 'publisher' => 'qa-game', 'game' => 'sample',
            'category' => 'authentication', 'source' => 'https://publisher.example.net/info'];
        $digest = $registry->stage(['schema' => 1, 'records' => [$record]]);
        $before = $inventory->browse($scope + ['publisher' => 'qa-game']);
        $this->assertSame([], $before['rows']);
        $this->assertSame($digest, $before['drafts']->first()->digest);
        $preview = $controller->draft($digest, $registry)->getData(true)['changes'];
        $this->assertCount(1, $preview);
        $this->assertSame($record['domain'], $preview[0]['domain']);
        $registry->publish($digest);
        $after = $inventory->browse($scope + ['publisher'=>'qa-game', 'game'=>'sample', 'purpose'=>'authentication', 'status'=>'known']);
        $this->assertTrue($after['drafts']->isEmpty());
        $this->assertSame('known', $after['rows'][0]['status']);
        $this->assertNull(app(SmartDnsRuleBank::class)->runtime($this->instance->id));
    }

    public function test_engine_usernames_are_literal_active_scoped_and_unambiguous(): void
    {
        $lab = app(SmartDnsLab::class);
        $scope = $this->instance->id;
        foreach ([861 => 'pro-a@team.com', 862 => 'pro@a-team.com', 863 => 'gone@team.com'] as $id => $email) {
            $this->account($id, $id === 863 ? time() - 1 : time() + 900);
            DB::table('v2_user')->where('id', $id)->update(['email' => $email]);
        }
        $this->assertCount(2, $lab->subscriptions($scope, 'pro-a'));
        $this->assertSame([], $lab->subscriptions($scope, 'pr%'));
        $this->assertSame([], $lab->subscriptions($scope + 1, 'pro'));
        $this->assertSame([], $lab->subscriptions($scope, 'go'));
        $this->assertSame(862, $lab->subject(['service_id' => $scope, 'username' => 'pro@a-team.com']));
        foreach (['pro-a', 'pro-a-team', 'gone@team.com'] as $candidate) {
            try {
                $lab->subject(['service_id' => $scope, 'username' => $candidate]);
                $this->fail('Unexpected diagnostic subject');
            } catch (\Illuminate\Validation\ValidationException $rejected) {
                $this->assertNotEmpty($rejected->errors());
            }
        }
        $this->assertArrayNotHasKey('id', $lab->subscriptions($scope, 'pro')[0]);
    }

    private function reviewFacts(array $entries): void
    {
        $registry = app(SmartDnsPublisherRegistry::class);
        $records = [];
        foreach ($entries as [$name, $publisher, $purpose]) {
            $records[] = ['domain' => $name, 'publisher' => $publisher, 'category' => $purpose, 'source' => 'https://publisher.example.net/facts',
                'review' => $this->fixtureReview($name)];
        }
        $registry->publish($registry->stage(['schema' => 1, 'records' => $records]));
    }

    private function fixtureReview(string $name, string $source = 'https://publisher.example.net/facts'): array
    {
        return ['reviewer' => 'test reviewer', 'method' => 'publisher_document', 'evidence_sha256' => app(SmartDnsPublisherRegistry::class)->archive($name, $source, 'Test publisher documentation for '.$name),
            'checked_at' => time(), 'review_by' => time() + 86400];
    }

    private function proveAddress(object $user, ?string $ip, ?SmartDnsInstance $route = null): string
    {
        $route ??= $this->instance;
        $service = app(SmartDnsService::class);
        [$stamp, $account] = explode('.', $service->registrationQuery($route->id, $user->token));
        $key = hash_hmac('sha256', 'smartdns-registration-v1:'.$route->id, config('app.key'));
        $proof = "sbip1:$stamp:$ip:".hash_hmac('sha256', "proof:$stamp:$account:$ip", $key);
        $service->activateFromDns($user->token, $proof, $route->id);
        return $proof;
    }

    private function account(int $id, int $expiry): object
    {
        DB::table('v2_user')->insert(['id' => $id, 'email' => "$id@rep.com", 'password' => 'fixture',
            'uuid' => (string) Str::uuid(), 'token' => str_pad(dechex($id), 32, '0', STR_PAD_LEFT), 'plan_id' => 10,
            'group_id' => 0, 'service_type' => 'smartdns', 'smart_dns_instance_id' => $this->instance->id, 'device_limit' => 1,
            'u' => 0, 'd' => 0, 'transfer_enable' => 0, 'expired_at' => $expiry, 'account_group_type' => 'time',
            'created_at' => time(), 'updated_at' => time()]);
        return DB::table('v2_user')->find($id);
    }

    public function test_panel_distributes_one_checked_asn_version_only_to_automatic_hosts(): void
    {
        $automatic = [];
        $helperVersion = \App\Services\ManagedVpnHost::smartDnsVersion();
        foreach (['asn-iran.example.test', 'asn-foreign.example.test'] as $name) {
            $server = ManagedServer::create(['name' => $name, 'host' => $name, 'ssh_port' => 22, 'ssh_user' => 'root']);
            $response = app(SmartDnsController::class)->save(Request::create('/', 'POST', [
                'name' => $name, 'managed_server_id' => $server->id, 'dns_primary' => '9.9.9.9',
                'configuration' => ['upstream' => null, 'upstream_port' => 53],
            ]), app(SmartDnsService::class));
            $instance = SmartDnsInstance::findOrFail($response->getData(true)['data']['id']);
            $instance->update(['status' => 'ready', 'last_synced_at' => now()]);
            $automatic[$server->id] = $instance->owner_id;
            $serverKey = hash('sha256', (string) $server->updated_at);
            \Illuminate\Support\Facades\Cache::put("smartdns:helper:$server->id:$helperVersion:$serverKey", true, 600);
        }

        $previousStorage = storage_path();
        $temporary = sys_get_temp_dir().'/speedbox-asn-test-'.Str::random(16);
        $this->app->useStoragePath($temporary);
        $root = storage_path('app/private/smartdns-asn');
        mkdir($root, 0700, true);
        try {
            $source = time() - 60;
            $digest = str_repeat('a', 64);
            $version = hash('sha256', "speedbox-asn-v1:ipfire:$source:$digest");
            $bundle = gzencode('snapshot fixture');
            $compressed = hash('sha256', $bundle);
            $file = "$root/$compressed.sqlite3.gz";
            $manifest = ['provider' => 'ipfire', 'source_modified_at' => $source, 'version' => $version,
                'archive_sha256' => $digest, 'bundle_sha256' => $compressed, 'bundle_bytes' => strlen($bundle),
                'database_bytes' => 16, 'database_sha256' => hash('sha256', 'snapshot fixture')];
            file_put_contents($file, $bundle);
            file_put_contents($root.'/catalog.json', json_encode(['current' => $manifest, 'next_attempt_at' => time() + 3600], JSON_THROW_ON_ERROR));

            $ssh = \Mockery::mock(\App\Services\SshExecutor::class);
            $this->app->instance(\App\Services\SshExecutor::class, $ssh);
            $ssh->shouldReceive('withinBudget')->times(3)->andReturnUsing(fn ($seconds, $operation) => $operation());
            $iranId = array_key_first($automatic);
            $failed = false;
            $ssh->shouldReceive('run')->times(12)->andReturnUsing(function ($server, $command, $timeout, $input = null) use ($automatic, $manifest, $iranId, &$failed) {
                $this->assertArrayHasKey($server->id, $automatic);
                if ($input === null) {
                    return str_starts_with($command, 'mktemp') ? '/tmp/speedbox-asn.ABCDEFGH' : '';
                }
                $data = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame($automatic[$server->id], $data['policy']['owner']);
                if ($data['action'] === 'asn_status') {
                    return '{"ok":true,"asn":{"state":"missing"}}';
                }
                $this->assertSame('install_asn', $data['action']);
                $this->assertSame($manifest, $data['policy']['manifest']);
                $this->assertStringContainsString('nice -n 10', $command);
                if ($server->id === $iranId && !$failed) {
                    $failed = true;
                    return '{"ok":false,"error":"asn_bundle_invalid"}';
                }
                return json_encode(['ok' => true, 'version' => $manifest['version']], JSON_THROW_ON_ERROR);
            });
            $ssh->shouldReceive('upload')->times(3)->withArgs(fn ($server, $local, $remote) => isset($automatic[$server->id])
                && $local === $file && $remote === '/tmp/speedbox-asn.ABCDEFGH/asn.sqlite3.gz');
            $catalog = app(\App\Services\SmartDnsAsn::class);
            $result = $catalog->synchronize();
            $this->assertSame('ipfire', $result['provider']);
            $this->assertSame('partial', $result['status']);
            $this->assertSame(1, $result['synced']);
            $this->assertSame(1, $result['failures']);
            $delivery = json_decode(file_get_contents($root.'/delivery.json'), true);
            $failedInstance = array_key_first(array_filter($delivery, fn ($state) => $state['state'] === 'failed'));
            $this->assertNotNull($failedInstance);
            $this->assertSame('asn_bundle_invalid', $delivery[$failedInstance]['error']);
            $this->assertSame('verify_install', $delivery[$failedInstance]['stage']);
            $this->assertGreaterThanOrEqual(time() + 290, $delivery[$failedInstance]['retry_at']);
            $this->assertSame(0, $catalog->synchronize()['synced']);
            // Advance the stored deadline to model the next scheduled retry.
            $delivery[$failedInstance]['retry_at'] = time() - 1;
            file_put_contents($root.'/delivery.json', json_encode($delivery));
            $retried = $catalog->synchronize();
            $this->assertSame('ready', $retried['status']);
            $this->assertSame(1, $retried['synced']);
            $this->assertSame(0, $retried['failures']);
            $this->assertSame(['ready', 'ready'], array_values(array_column($retried['hosts'], 'state')));
        } finally {
            $this->app->useStoragePath($previousStorage);
            \Illuminate\Support\Facades\File::deleteDirectory($temporary);
        }
    }

    public function test_asn_lock_excludes_live_workers_and_recovers_after_process_death(): void
    {
        $this->instance->update(['configuration' => ['upstream' => null, 'upstream_port' => 53, 'domains' => []]]);
        $previousStorage = storage_path();
        $temporary = sys_get_temp_dir().'/speedbox-asn-lock-'.Str::random(16);
        $this->app->useStoragePath($temporary);
        $root = storage_path('app/private/smartdns-asn');
        mkdir($root, 0700, true);
        file_put_contents($root.'/catalog.json', json_encode(['streak' => 1, 'next_attempt_at' => time() + 600]));
        $worker = new \Symfony\Component\Process\Process([PHP_BINARY, '-r',
            '$h=fopen($argv[1], "c+e"); flock($h, LOCK_EX); echo "locked\n"; sleep(20);', $root.'/panel.lock']);
        $fileCache = new \Illuminate\Cache\FileStore(app('files'), $root.'/legacy-cache');
        $legacy = $fileCache->lock('smartdns:asn:catalog', 1800);
        try {
            $this->assertTrue($legacy->get());
            $worker->start();
            $this->assertTrue($worker->waitUntil(fn ($type, $output) => str_contains($output, 'locked')));
            $catalog = app(\App\Services\SmartDnsAsn::class);
            $this->assertSame('already_running', $catalog->synchronize()['status']);
            $worker->stop(0, 9);
            $this->assertSame('no_fresh_snapshot', $catalog->synchronize()['status']);
            $this->assertFalse($fileCache->lock('smartdns:asn:catalog', 1800)->get());
        } finally {
            $worker->stop(0, 9);
            $legacy->release();
            $this->app->useStoragePath($previousStorage);
            \Illuminate\Support\Facades\File::deleteDirectory($temporary);
        }
    }

    public function test_migrations_preserve_legacy_dns_registration_and_backfill_evidence_scope(): void
    {
        $registration = require database_path('migrations/2026_12_10_000001_smart_dns_registration_proofs.php');
        $evidence = require database_path('migrations/2026_12_10_000002_smart_dns_evidence_scopes.php');
        $artifact = require database_path('migrations/2026_12_10_000003_smart_dns_ownership_artifacts.php');
        $user = $this->account(995, time() + 600);
        app(SmartDnsService::class)->activate($user->token, '9.8.7.6');
        $artifact->down();
        $evidence->down();
        $registration->down();
        $sample = ['name' => 'sample.publisher.net', 'network_scope' => str_repeat('a',64), 'asn' => 64500, 'type' => 'A',
            'scenario' => 'custom', 'phase' => 'feature'];
        DB::table(SmartDnsRuleBank::TRIALS)->insert(['service_id' => $this->instance->id, 'session_id' => str_repeat('a',32),
            'fingerprint' => str_repeat('b',64), 'observation' => json_encode($sample), 'recorded_at' => time()]);
        $registration->up();
        $evidence->up();
        $artifact->up();
        $row = DB::table('speedbox_smart_dns_accounts')->where('user_id', 995)->first();
        $this->assertSame('9.8.7.6', $row->source_ip);
        $this->assertSame('legacy', $row->registration_method);
        $this->assertNull($row->grant_generation);
        $this->assertNull(app(SmartDnsService::class)->proxyGrant($this->instance, 995));
        $this->assertSame(SmartDnsGamingEvidence::scope($sample), DB::table(SmartDnsRuleBank::TRIALS)->value('evidence_scope'));
    }

    public function test_renewal_runs_while_queued_and_records_an_acknowledged_bounded_deadline(): void
    {
        $host = $this->instance;
        $host->update(['status' => 'queued', 'last_synced_at' => null, 'lease_ack_at' => time() - 65]);
        $server = $host->server;
        $version = \App\Services\ManagedVpnHost::smartDnsVersion();
        \Illuminate\Support\Facades\Cache::put("smartdns:helper:$server->id:$version:".hash('sha256', (string) $server->updated_at), true, 600);
        $ssh = \Mockery::mock(\App\Services\SshExecutor::class);
        $this->app->instance(\App\Services\SshExecutor::class, $ssh);
        $ssh->shouldReceive('withinBudget')->andReturnUsing(fn ($limit, $work) => $work());
        $ack = false;
        $front = ['host' => $host->doh_host, 'addresses' => [$host->dns_primary], 'checked_at' => time()];
        $ssh->shouldReceive('run')->times(3)->andReturnUsing(function ($server, $command, $timeout, $input) use (&$ack, &$front) {
            $message = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('refresh_access', $message['action']);
            $this->assertLessThanOrEqual(time() + 180, $message['policy']['valid_until']);
            return json_encode(['ok' => true, 'refreshed' => $ack, 'doh_network_binding' => 1, 'profile_443' => $front]);
        });
        $dns = app(SmartDnsService::class);
        $this->assertFalse($dns->renewAccess($host->id));
        $this->assertSame('lease_not_acknowledged', $host->fresh()->lease_error);
        $ack = true;
        $this->assertTrue($dns->renewAccess($host->id));
        $this->assertNull($host->fresh()->lease_error);
        $this->assertGreaterThan(time(), (int) $host->fresh()->lease_deadline);
        $this->assertSame($host->fresh()->lease_deadline, $host->fresh()->ordinary_lease_deadline);
        $key = (new \ReflectionMethod($dns, 'profileCapability'))->invoke($dns, $host);
        $this->assertSame($front, app('cache')->get($key));
        $front['checked_at'] -= 46;
        $this->assertTrue($dns->renewAccess($host->id));
        $this->assertNull(app('cache')->get($key));
    }

    public function test_central_ordinary_window_preserves_short_cutoff_and_actual_subscription_expiry(): void
    {
        $now = time();
        $valid = $this->account(984, $now + 210);
        $this->account(985, $now - 1);
        $dns = app(SmartDnsService::class);
        $dns->activate($valid->token, '9.8.7.6');
        $leaseFor = new \ReflectionMethod($dns, 'accessLease');
        foreach ([[3600, 3600], ['700', 700], [180, 180], [30, 180], [3601, 180], ['bad', 180]] as [$input, $expected]) {
            config(['smartdns.ordinary_lease_seconds' => $input]);
            $lease = $leaseFor->invoke($dns, $this->instance);
            $issued = intdiv($lease['access_issued_at'], 1_000_000);
            $this->assertSame(['version' => 1, 'until' => $issued + $expected], $lease['dns_lease']);
            $this->assertSame($issued + 180, $lease['valid_until']);
            $this->assertSame([984], array_column($lease['access'], 'subject'));
            $this->assertSame($now + 210, $lease['access'][0]['expires']);
            $this->assertArrayNotHasKey('generation', $lease['access'][0]);
        }
    }

    public function test_stalled_queue_ssh_failure_and_scheduler_recovery_keep_only_the_last_acknowledgement(): void
    {
        $host = $this->instance;
        $host->update(['status' => 'queued', 'lease_ack_at' => time() - 240, 'lease_deadline' => time() - 60,
            'ordinary_lease_deadline' => time() + 3360]);
        $original = $host->fresh();
        $queued = Queue::pushed(\App\Jobs\SyncSmartDns::class)->count();
        $this->assertGreaterThan(0, $queued);
        $server = $host->server;
        $helper = \App\Services\ManagedVpnHost::smartDnsVersion();
        $cache = \Illuminate\Support\Facades\Cache::class;
        $cache::put("smartdns:helper:$server->id:$helper:".hash('sha256', (string) $server->updated_at), true, 600);
        $cache::put('smartdns:lease-heartbeat', time() - 250);
        $ssh = \Mockery::mock(\App\Services\SshExecutor::class);
        $this->app->instance(\App\Services\SshExecutor::class, $ssh);
        $ssh->shouldReceive('withinBudget')->andReturnUsing(fn ($budget, $work) => $work());
        $connected = false;
        $ssh->shouldReceive('run')->andReturnUsing(function ($server, $cmd, $timeout, $input) use (&$connected) {
            if (!$connected) throw new \RuntimeException('fixture management transport offline');
            $message = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('refresh_access', $message['action']);
            return json_encode(['ok' => true, 'refreshed' => true, 'ordinary_until' => $message['policy']['dns_lease']['until']]);
        });
        $this->assertSame(1, \Illuminate\Support\Facades\Artisan::call('smartdns:refresh-ingress-access', ['--host' => $host->id]));
        $failed = $host->fresh();
        $this->assertSame($original->lease_ack_at, $failed->lease_ack_at);
        $this->assertSame($original->ordinary_lease_deadline, $failed->ordinary_lease_deadline);
        $this->assertNotNull($failed->lease_error);
        $state = app(SmartDnsLab::class)->engine($host->id);
        $this->assertSame('overdue', $state['scheduler_state']);
        $this->assertSame('unavailable', $state['hosts']['entry']['state']);
        $this->assertSame('ordinary_only', $state['hosts']['entry']['lease_mode_at_panel']);
        $connected = true;
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('smartdns:refresh-ingress-access', ['--host' => $host->id]));
        $recovered = $host->fresh();
        $this->assertNull($recovered->lease_error);
        $this->assertGreaterThan($failed->lease_ack_at, $recovered->lease_ack_at);
        $this->assertSame(3420, $recovered->ordinary_lease_deadline - $recovered->lease_deadline);
        Queue::assertPushed(\App\Jobs\SyncSmartDns::class, $queued);
    }

    public function test_sync_lock_releases_on_process_exit_and_excludes_a_live_owner(): void
    {
        $name = 'test-'.bin2hex(random_bytes(8));
        $lock = new \App\Services\SmartDnsProcessLock($name);
        $file = storage_path('app/private/smartdns-locks/'.$name.'.lock');
        $child = new \Symfony\Component\Process\Process([PHP_BINARY, '-r',
            '$h=fopen($argv[1],"r");flock($h,LOCK_EX);echo "acquired\n";sleep(15);', $file]);
        try {
            $child->start();
            $this->assertTrue($child->waitUntil(fn ($type, $text) => str_contains($text, 'acquired')));
            $this->assertFalse($lock->get());
            $child->stop(0, 9);
            $this->assertTrue($lock->get());
            $lock->release();
        } finally {
            $child->stop(0, 9);
            @unlink($file);
        }
    }

    public function test_rule_versions_require_independent_device_evidence_and_filter_expired_rules(): void
    {
        $this->instance->update(['configuration' => ['upstream' => null, 'upstream_port' => 53, 'domains' => []]]);
        $bank = app(SmartDnsRuleBank::class);
        $test = ['name' => 'video.sample.net', 'phase' => 'video', 'type' => 'A', 'asn' => 64500, 'resolver' => 'google-1',
            'route' => 'local', 'ecs' => false, 'scenario' => 'ps-video', 'attempts' => 10, 'successes' => 10,
            'reference_attempts' => 10, 'reference_successes' => 2, 'same_network' => true, 'method' => 'device',
            'isolated' => true, 'classification' => 'video', 'reference_recorded_at' => time()];
        $insert = fn ($session, $observations) => DB::table(SmartDnsRuleBank::TRIALS)->insertGetId([
            'service_id' => $this->instance->id, 'session_id' => str_repeat($session, 32),
            'fingerprint' => hash('sha256', $session), 'observation' => json_encode($observations), 'recorded_at' => time(),
        ]);
        $first = $insert('a', $test + ['reference_session' => str_repeat('c', 32)]);
        $second = $insert('b', $test + ['reference_session' => str_repeat('d', 32)]);
        $dns = $insert('e', array_replace($test, ['method' => 'dns', 'reference_session' => str_repeat('f', 32)]));
        $repeat = $insert('f', $test + ['reference_session' => str_repeat('c', 32)]);
        $bank->suggest($second);
        $bank->suggest($second);
        $proposal = DB::table(SmartDnsRuleBank::RULES)->whereNotNull('recommendation_key')->get();
        $this->assertCount(1, $proposal);
        $this->assertSame('proposed', $proposal[0]->status);
        $this->assertNull($bank->runtime($this->instance->id));
        $rule = ['domain' => 'VIDEO.sample.net.', 'match' => 'exact', 'apex' => false, 'service_id' => $this->instance->id,
            'asn' => 64500, 'resolver' => 'google-1', 'route' => 'local', 'type' => 'A', 'ecs' => false,
            'phase' => 'video', 'scenario' => 'ps-video', 'traffic' => 'video', 'expires' => time() + 72,
            'service' => 'Test media', 'proxy_assessment' => 'candidate'];
        foreach ([[$first, $dns], [$first, $repeat]] as $ids) {
            $incomplete = $bank->propose($rule + ['trial_ids' => $ids]);
            $this->assertNull($bank->review($incomplete, 'experimental'));
            try {
                $bank->review($incomplete, 'approved');
                $this->fail('Approval accepted DNS-only or reused baseline');
            } catch (\Illuminate\Validation\ValidationException) {
                $this->assertNull($bank->runtime($this->instance->id));
            }
        }
        $id = $bank->propose($rule + ['trial_ids' => [$first, $second]]);
        $published = $bank->review($id, 'approved');
        $runtime = $bank->runtime($this->instance->id);
        $this->assertSame('video.sample.net', $runtime['evidence'][0]['suffix']);
        $this->assertSame(64500, $runtime['evidence'][0]['asn']);
        $this->assertArrayNotHasKey('proxy_assessment', $runtime['evidence'][0]);
        $this->assertNull($bank->runtime($this->instance->id + 1));
        $duplicate = $bank->propose($rule + ['trial_ids' => [$first, $second]]);
        try {
            $bank->review($duplicate, 'approved');
            $this->fail('Overlapping rule was approved');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertSame($published, $bank->state()['version']);
        }
        $withdrawn = $bank->review($id, 'withdrawn');
        $this->assertNull($bank->runtime($this->instance->id));
        $bank->rollback($published, $this->instance->id + 1);
        $this->assertNull($bank->runtime($this->instance->id));
        $restored = $bank->rollback($published, $this->instance->id);
        $this->assertGreaterThan($withdrawn, $restored);
        $this->assertSame($runtime, $bank->runtime($this->instance->id));
        $current = $bank->rollback($withdrawn, $this->instance->id + 1);
        $this->assertSame($runtime, $bank->runtime($this->instance->id));
        $snapshot = DB::table(SmartDnsRuleBank::VERSIONS)->find($restored);
        $this->assertSame($published, (int) $snapshot->rollback_of);
        $value = json_decode($snapshot->rules, true);
        $value[0]['compiled']['expires'] = time() - 1;
        DB::table(SmartDnsRuleBank::VERSIONS)->where('id', $current)->update(['rules' => json_encode($value)]);
        $this->assertNull($bank->runtime($this->instance->id));
        $this->assertNotNull(DB::table(SmartDnsRuleBank::VERSIONS)->find($published));
    }

    public function test_diagnostic_records_shared_dependencies_and_requires_a_single_factor_paired_device_trial(): void
    {
        $this->instance->update(['configuration' => ['upstream' => null, 'upstream_port' => 53, 'domains' => []]]);
        $this->account(981, time() + 900);
        $this->proveAddress(DB::table('v2_user')->find(981), '9.8.7.6');
        $server = $this->instance->server;
        $version = \App\Services\ManagedVpnHost::smartDnsVersion();
        $serverKey = hash('sha256', (string) $server->updated_at);
        \Illuminate\Support\Facades\Cache::put("smartdns:helper:$server->id:$version:$serverKey", true, 600);
        $ssh = \Mockery::mock(\App\Services\SshExecutor::class);
        $this->app->instance(\App\Services\SshExecutor::class, $ssh);
        $ssh->shouldReceive('withinBudget')->andReturnUsing(fn ($limit, $call) => $call());
        $controls = [];
        $ssh->shouldReceive('run')->andReturnUsing(function ($server, $command, $timeout, $body) use (&$controls) {
            $this->assertStringNotContainsString('9.8.7.6', $body);
            $request = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            $policy = $request['policy'];
            $this->assertSame($this->instance->owner_id, $policy['owner']);
            if ($request['action'] === 'diagnostic_write') {
                $controls[$policy['session']] = $policy['configuration'];
                return '{"ok":true}';
            }
            $config = $controls[$policy['session']];
            $item = ['last_seen_at' => time(), 'type' => 'A', 'asn' => 64500, 'resolver' => $config['variant']['resolver'], 'route' => 'local', 'ecs' => $config['variant']['ecs'],
                'cnames' => ['shared.sample.net'], 'destinations' => ['1.2.3.4'], 'rcodes' => ['0' => 1], 'phase' => 'video'];
            return json_encode(['ok' => true, 'report' => ['items' => [
                $item + ['name' => 'video.sample.net'], $item + ['name' => 'images.sample.net'],
                array_replace($item, ['name' => 'images.sample.net', 'phase' => 'idle']),
            ]]]);
        });
        config(['smartdns.gaming.services' => [$this->instance->id]]);
        $this->reviewFacts([['video.sample.net', 'lab-game', 'media']]);
        $lab = app(SmartDnsLab::class);
        $data = ['service_id' => $this->instance->id, 'subject' => 981, 'transport' => 'ip', 'scenario' => 'ps-video', 'phase' => 'idle', 'minutes' => 10];
        $pin = ['target' => 'video.sample.net', 'type' => 'A', 'route' => 'local', 'ecs' => false];
        $username = DB::table('v2_user')->where('id', 981)->value('email');
        $this->assertSame(981, $lab->subject(['service_id' => $this->instance->id, 'username' => $username]));
        $before = $lab->start($data + ['variant' => $pin + ['resolver' => 'cloudflare-1']])['session'];
        $lab->phase($before, 'video');
        $report = $lab->stop($before);
        $this->assertSame('video', $report['items'][0]['classification']);
        $this->assertTrue($report['items'][0]['shared']);
        $this->assertTrue($report['items'][1]['background']);
        $outcome = ['attempts' => 10, 'method' => 'device', 'same_network' => true, 'reference_attempts' => 0, 'reference_successes' => 0];
        $baseline = $lab->observe($before, $outcome + ['sample' => $report['items'][0]['sample'], 'successes' => 2, 'reference' => 'none', 'failure' => 'unknown']);
        $after = $lab->start($data + ['variant' => $pin + ['resolver' => 'google-1']])['session'];
        $sample = $lab->report($after)['items'][0]['sample'];
        $measured = $lab->observe($after, $outcome + ['sample' => $sample, 'successes' => 10, 'reference' => 'previous-variant',
            'reference_trial' => $baseline, 'failure' => 'none']);
        $entry = json_decode(DB::table(SmartDnsRuleBank::TRIALS)->find($measured)->observation, true);
        $this->assertSame(2, $entry['reference_successes']);
        $this->assertSame($before, $entry['reference_session']);
        $this->assertArrayNotHasKey('destinations', $entry);
        $changedBoth = $lab->start($data + ['variant' => array_replace($pin, ['resolver' => 'google-1', 'ecs' => true])])['session'];
        $sample = $lab->report($changedBoth)['items'][0]['sample'];
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $lab->observe($changedBoth, $outcome + ['sample' => $sample, 'successes' => 10, 'reference' => 'previous-variant',
            'reference_trial' => $baseline, 'failure' => 'none']);
    }

    public function test_knowledge_labels_do_not_associate_spotify_with_ea_or_publish_a_rule(): void
    {
        $knowledge = app(SmartDnsKnowledge::class);
        $snapshot = $knowledge->catalog();
        $index = $knowledge->index($snapshot);
        $this->assertSame('MIT', $snapshot['license']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{40}$/', $snapshot['version']);
        $this->assertSame('candidate', $knowledge->hint('signin.ea.com', 'fifa-ea', $index)['association']);
        $this->assertTrue($knowledge->hint('audio.spotify.com', 'fifa-ea', $index)['background_hint']);
        $this->assertSame([], $knowledge->hint('iloveea.com', 'fifa-ea', $index)['groups']);
        $this->assertNull(app(SmartDnsRuleBank::class)->runtime($this->instance->id));
    }

    public function test_one_comparison_selects_a_service_wide_route_with_the_same_resolver(): void
    {
        $instance = $this->instance;
        $instance->update(['configuration' => ['upstream' => null, 'upstream_port' => 53, 'domains' => []]]);
        config(['smartdns.gaming.services' => [$instance->id], 'smartdns.allow_proxy_pilot' => true]);
        $this->account(991, time() + 3600);
        $this->proveAddress(DB::table('v2_user')->find(991), '9.8.7.6');
        $name = 'session.lab-publisher.net';
        $this->reviewFacts([[$name, 'lab-publisher', 'authentication']]);
        $server = $instance->server;
        $version = \App\Services\ManagedVpnHost::smartDnsVersion();
        \Illuminate\Support\Facades\Cache::put("smartdns:helper:$server->id:$version:".hash('sha256', (string) $server->updated_at), true, 600);
        $ssh = \Mockery::mock(\App\Services\SshExecutor::class);
        $this->app->instance(\App\Services\SshExecutor::class, $ssh);
        $ssh->shouldReceive('withinBudget')->andReturnUsing(fn ($limit, $work) => $work());
        $windows = [];
        $active = null;
        $receipt = true;
        $ssh->shouldReceive('run')->andReturnUsing(function ($server, $command, $timeout, $input) use (&$windows, &$active, &$receipt, $name) {
            $message = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
            $p = $message['policy'];
            if ($message['action'] === 'diagnostic_write') {
                $this->assertNull($active, 'The previous capture must close first.');
                $active = $p['session'];
                $windows[$active] = $p['configuration'];
            }
            if ($message['action'] === 'diagnostic_stop' && $active === $p['session']) $active = null;
            if (!in_array($message['action'], ['diagnostic_read', 'diagnostic_stop'], true)) return '{"ok":true}';
            $config = $windows[$p['session']];
            $proxied = $config['variant'] && !$config['force_direct'];
            $item = ['name' => $name, 'type' => 'A', 'asn' => 64500, 'phase' => 'feature', 'route' => 'local',
                'resolver' => $config['variant']['resolver'] ?? 'cloudflare-1', 'ecs' => false, 'proxy' => $proxied, 'proxy_path' => $proxied && $receipt,
                'cnames' => [], 'destinations' => ['1.2.3.4'], 'rcodes' => ['0' => 6], 'last_seen_at' => time()];
            $discovered = array_replace($item, ['name' => 'login.new-publisher.net']);
            return json_encode(['ok' => true, 'report' => ['items' => [$item, $discovered]]], JSON_THROW_ON_ERROR);
        });
        $workflow = app(SmartDnsComparison::class);
        $lab = app(SmartDnsLab::class);
        $input = ['service_id' => $instance->id, 'subject' => 991];
        $discovery = $lab->start($input + ['transport' => 'ip', 'phase' => 'feature', 'scenario' => 'custom', 'minutes' => 10, 'game' => 'New Game']);
        $lab->stop($discovery['session']);
        $lab->rememberDomain($discovery['session'], 'login.new-publisher.net');
        $inventory = app(\App\Services\SmartDnsInventory::class);
        $pending = $inventory->search(['service_id' => $instance->id, 'path' => 'review', 'q' => 'New Game']);
        $this->assertSame(['login.new-publisher.net'], array_column($pending['rows'], 'domain'));
        $this->assertSame('review', $pending['rows'][0]['route']);
        $this->assertNotNull($pending['rows'][0]['review']);
        $this->assertNull(app(SmartDnsKnowledge::class)->declaration('login.new-publisher.net'));
        $inputs = $input + ['target' => $name, 'capture' => $discovery['session']];
        $first = $workflow->start($inputs);
        $this->assertSame('measure_forced_direct', $first['state']);
        $second = $workflow->result($first['comparison'], 1, false);
        $this->assertSame('measure_reviewed_proxy', $second['state']);
        // MySQL JSON may return object keys in a different order.
        $directVariant = $windows[$first['session']]['variant'];
        $proxyVariant = $windows[$second['session']]['variant'];
        ksort($directVariant);
        ksort($proxyVariant);
        $this->assertSame($directVariant, $proxyVariant);
        $this->assertSame('cloudflare-1', $windows[$second['session']]['variant']['resolver']);
        $this->assertSame($second, $workflow->result($first['comparison'], 1, false));

        $receipt = false;
        try {
            $workflow->result($first['comparison'], 2, true);
            $this->fail('Unobserved proxy traffic was accepted.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertFalse(DB::table(SmartDnsComparison::DOMAIN_ROUTES)->exists());
        }
        $receipt = true;
        $end = $workflow->result($first['comparison'], 2, true);
        $this->assertSame('proxy_selected', $end['state']);
        $this->assertSame($end, $workflow->result($first['comparison'], 2, true));
        $gaming = app(SmartDnsGaming::class);
        $rules = $gaming->runtime($instance, $instance)['rules'];
        $this->assertSame([$name], array_column($rules, 'domain'));
        $this->assertNull($rules[0]['asn']);
        $this->assertNull($rules[0]['network']);
        $this->assertFalse((bool) DB::table(SmartDnsProxyPilot::TABLE)->where('service_id', $instance->id)->value('enabled'));
        $this->assertSame([], $gaming->domainRoutes($instance->id + 1));
        $this->assertSame('proxy', $inventory->search(['service_id' => $instance->id, 'path' => 'proxy', 'q' => 'publisher'])['rows'][0]['route']);

        $abandoned = $workflow->start($inputs);
        $second = $workflow->result($abandoned['comparison'], 1, false);
        $this->assertSame('inconclusive', $workflow->result($second['comparison'], 2, false)['state']);
        $this->assertSame('proxy', $gaming->domainRoutes($instance->id)[$name]['route']);

        $bypassed = $workflow->start($inputs);
        $this->assertSame('direct_sufficient', $workflow->result($bypassed['comparison'], 1, true)['state']);
        $this->assertNull($gaming->runtime($instance, $instance));
        $this->assertSame('direct', $gaming->domainRoutes($instance->id)[$name]['route']);
    }

    public function test_gaming_admits_exact_verified_scopes_and_releases_them_after_repeatable_direct_recovery(): void
    {
        $service = $this->instance;
        $service->update(['configuration' => ['upstream' => null, 'upstream_port' => 53, 'domains' => []]]);
        $gaming = app(SmartDnsGaming::class);
        $scope = SmartDnsGaming::network($service->id, '9.8.7.6');
        $other = SmartDnsGaming::network($service->id, '9.8.9.6');
        $this->assertSame($scope, SmartDnsGaming::network($service->id, '9.8.7.99'));
        $this->assertNotSame($scope, $other);
        $this->assertNull($gaming->runtime($service, $service));
        config(['smartdns.gaming.services' => [$service->id]]);
        $this->assertNull($gaming->runtime($service, $service));

        $this->reviewFacts([['login.ea.com', 'ea', 'authentication'], ['api.playstation.net', 'playstation', 'api']]);
        $testStart = time();
        $record = function (array $data, int $age) use ($service, $scope, $testStart): int {
            $session = bin2hex(random_bytes(16));
            $sample = $data + ['name' => 'login.ea.com', 'type' => 'A', 'phase' => 'feature', 'scenario' => 'custom',
                'asn' => 44244, 'network_scope' => $scope, 'resolver' => 'google-1', 'route' => 'local', 'ecs' => false,
                'attempts' => 6, 'successes' => 0, 'failure' => 'transport', 'method' => 'device', 'isolated' => true,
                'capture_binding' => str_repeat('b', 64), 'same_network' => true, 'forced_direct' => empty($data['proxy']), 'proxy' => false, 'shared' => false, 'cnames' => [], 'destinations' => ['1.2.3.4']];
            $sample['gaming_identity'] = app(SmartDnsKnowledge::class)->declaration($sample['name'])['identity'] ?? null;
            return DB::table(SmartDnsRuleBank::TRIALS)->insertGetId(['service_id' => $service->id, 'session_id' => $session,
                'fingerprint' => hash('sha256', $session), 'evidence_scope' => SmartDnsGamingEvidence::scope($sample), 'observation' => json_encode($sample, JSON_THROW_ON_ERROR), 'recorded_at' => $testStart - $age]);
        };
        $compare = function (array $which, int $age, array $baseline = [], array $trial = []) use ($record): void {
            $id = $record($baseline + $which, $age);
            $record($trial + $which + ['proxy' => true, 'proxy_path' => true, 'successes' => 6, 'failure' => 'none', 'reference_trial' => $id], $age - 20);
        };
        foreach (['auth.instagram.com', 'api.youtube.com', 'api.telegram.org', 'auth.cloudfront.net', 'login.unknown.net', 'download.login.ea.com'] as $name) {
            $compare(['name' => $name], 700);
            $compare(['name' => $name, 'resolver' => 'cloudflare-1'], 500);
        }
        $compare(['name' => 'api.playstation.net'], 700, ['cnames' => ['shared.akamai.net']]);
        $compare(['name' => 'api.playstation.net', 'resolver' => 'cloudflare-1'], 500, ['cnames' => ['shared.akamai.net']]);
        $compare(['name' => 'login.ea.com'], 700);
        $compare(['name' => 'login.ea.com', 'resolver' => 'cloudflare-1', 'network_scope' => $other], 500);
        $compare(['name' => 'login.ea.com', 'resolver' => 'cloudflare-1'], 500, [], ['method' => 'https']);
        $compare(['name' => 'login.ea.com', 'resolver' => 'cloudflare-1'], 490, [], ['proxy_path' => false]);
        $this->assertNull($gaming->runtime($service, $service));
        $compare(['name' => 'login.ea.com', 'resolver' => 'cloudflare-1'], 400);
        // Unrelated diagnostic traffic must never evict eligible observations for this cohort.
        $noise = DB::table(SmartDnsRuleBank::TRIALS)->where('observation->name', 'login.unknown.net')->first();
        $records = [];
        for ($i = 0; $i < 520; $i++) {
            $records[] = ['service_id' => $service->id, 'session_id' => bin2hex(random_bytes(16)),
                'fingerprint' => hash('sha256', "noise:$i"), 'evidence_scope' => $noise->evidence_scope,
                'observation' => $noise->observation, 'recorded_at' => $testStart];
        }
        foreach (array_chunk($records, 60) as $batch) DB::table(SmartDnsRuleBank::TRIALS)->insert($batch);
        $record(['phase' => 'store', 'successes' => 6], 210);
        $record(['phase' => 'store', 'successes' => 6], 150);
        $record(['forced_direct' => false, 'successes' => 6], 120);
        $plan = $gaming->runtime($service, $service);
        $this->assertSame('local', $plan['role']);
        $this->assertSame(['login.ea.com'], array_column($plan['rules'], 'domain'));
        $this->assertSame([$scope], array_column($plan['rules'], 'network'));
        $this->assertArrayNotHasKey('source', $plan['rules'][0]);
        $this->assertSame('authentication', $plan['rules'][0]['purpose']);
        $this->assertSame(['1.2.3.4'], $plan['rules'][0]['targets']);
        $gaming->control($service->id, true);
        $this->assertNull($gaming->runtime($service, $service));
        $gaming->control($service->id, false);
        $this->assertSame($plan['rules'][0]['revision'], $gaming->runtime($service, $service)['rules'][0]['revision']);
        $record(['successes' => 6, 'failure' => 'none'], 240);
        $this->assertNotNull($gaming->runtime($service, $service));
        $record(['successes' => 6, 'failure' => 'none', 'forced_direct' => true], 150);
        $this->assertNull($gaming->runtime($service, $service));
        $gameDns = $gaming->resolverEvidence([['match' => 'suffix', 'suffix' => 'com',
            'verified_names' => ['login.ea.com', 'www.youtube.com', 'api.unknown.com'],
            'verified_identities' => ['login.ea.com' => [app(SmartDnsKnowledge::class)->declaration('login.ea.com')['identity']]]]]);
        $this->assertSame('exact', $gameDns[0]['match']);
        $this->assertSame(['login.ea.com'], array_column($gameDns, 'suffix'));
        foreach ([100, 50] as $age) {
            $game = ['name' => 'api.playstation.net', 'attempts' => 10];
            $reference = $record($game + ['resolver' => 'cloudflare-1'], $age);
            $record($game + ['successes' => 10, 'failure' => 'none', 'reference_trial' => $reference], $age - 10);
        }
        $choices = $gaming->resolverPolicy($service, $service->id, config('smartdns.resolver'), $gaming->decisions($service->id));
        $this->assertSame(['api.playstation.net'], array_column($choices['evidence'], 'suffix'));
        $this->assertSame([$scope], array_column($choices['evidence'], 'network'));
        $this->assertSame(['google-1'], array_column($choices['evidence'], 'resolver'));
        $this->assertNotEmpty($choices['network_key']);

        $service->delete();
        $this->assertDatabaseMissing('speedbox_smart_dns_gaming_control', ['service_id' => $service->id]);
    }

    public function test_reviewed_publisher_records_work_offline_and_never_grant_a_proxy_by_themselves(): void
    {
        $registry = app(SmartDnsPublisherRegistry::class);
        $knowledge = app(SmartDnsKnowledge::class);
        $catalog = $knowledge->index($knowledge->catalog());
        foreach (['clashofclans.com', 'clashroyale.com', 'brawlstars.com'] as $name) {
            $this->assertSame('supercell', $knowledge->gaming($name, [])['owner']);
            $this->assertNull($knowledge->gaming($name, [])['purpose']);
        }
        $name = 'session.fresh-gaming.net';
        $change = ['domain' => $name, 'publisher' => 'fresh-gaming', 'game' => 'fresh-title',
            'category' => 'authentication', 'source' => 'https://fresh-gaming.net/network-help', 'review' => $this->fixtureReview($name, 'https://fresh-gaming.net/network-help')];
        $this->assertFalse($registry->witnessed($name, 'https://other.example.net/', $change['review']['evidence_sha256']));
        try {
            $registry->stage(['schema' => 1, 'records' => [array_replace_recursive($change, ['review' => ['evidence_sha256' => str_repeat('d', 64)]])]]);
            $this->fail('A missing artifact was accepted.');
        } catch (\InvalidArgumentException $error) {
            $this->assertSame('knowledge_ownership_artifact_missing', $error->getMessage());
        }
        $registry->candidates([$name => ['groups' => ['category-games']]]);
        $this->assertDatabaseHas(SmartDnsPublisherRegistry::CANDIDATES, ['domain' => $name]);
        $this->assertNull($knowledge->gaming($name, $catalog));
        $draft = $registry->stage(['schema' => 1, 'records' => [$change]]);
        $this->assertNull($registry->current()['version']);
        $this->assertNull($knowledge->gaming($name, $catalog));
        $registry->publish($draft);
        $knowledge = app(SmartDnsKnowledge::class);
        $this->assertSame('authentication', $knowledge->gaming($name, [])['purpose']);
        $identity = $knowledge->declaration($name)['identity'];
        $this->assertNull($knowledge->gaming('child.'.$name, []));
        $this->assertNull($knowledge->gaming('accounts.instagram.com', []));
        $this->assertSame([], $knowledge->lookup([$name])[$name] ?? []);

        $service = $this->instance;
        $service->update(['configuration' => ['upstream' => null, 'upstream_port' => 53, 'domains' => []]]);
        config(['smartdns.gaming.services' => [$service->id]]);
        $this->assertNull(app(SmartDnsGaming::class)->runtime($service, $service));
        $this->artisan('smartdns:knowledge', ['action' => 'lookup', 'value' => $name])->assertSuccessful();

        $next = $registry->stage(['schema' => 1, 'records' => [array_replace($change, ['category' => 'revoked'])]]);
        $registry->publish($next);
        $this->assertNull(app(SmartDnsKnowledge::class)->declaration($name));
        $registry->publish($draft, true);
        $this->assertSame($identity, app(SmartDnsKnowledge::class)->declaration($name)['identity']);
        $this->expectException(\InvalidArgumentException::class);
        $registry->stage(['schema' => 1, 'records' => [array_replace($change, ['domain' => 'auth.youtube.com'])]]);
    }

    public function test_device_evidence_keeps_its_identity_and_expires_even_if_probes_could_be_healthy(): void
    {
        $name = 'id.supercell.com';
        $this->reviewFacts([[$name, 'supercell', 'authentication']]);
        $knowledge = app(SmartDnsKnowledge::class);
        $identity = $knowledge->declaration($name)['identity'];
        $now = time();
        $rows = [];
        foreach ([8 * 86400 + 90, 8 * 86400] as $age) {
            $id = count($rows) + 1;
            $base = ['type' => 'A', 'name' => $name, 'method' => 'device', 'isolated' => true, 'forced_direct' => true, 'capture_binding' => str_repeat('b', 64), 'same_network' => true,
                'asn' => 44244, 'network_scope' => str_repeat('a', 64), 'gaming_identity' => $identity, 'phase' => 'feature',
                'scenario' => 'custom', 'attempts' => 6, 'successes' => 0, 'failure' => 'transport', 'route' => 'local',
                'resolver' => $id === 1 ? 'google-1' : 'cloudflare-1', 'ecs' => false, 'destinations' => ['1.2.3.4']];
            $rows[] = ['id' => $id, 'session' => 'direct-'.$id, 'at' => $now - $age, 'sample' => $base];
            $rows[] = ['id' => $id + 1, 'session' => 'proxy-'.$id, 'at' => $now - $age + 10,
                'sample' => array_replace($base, ['proxy' => true, 'proxy_path' => true, 'successes' => 6, 'reference_trial' => $id])];
        }
        $evidence = app(SmartDnsGamingEvidence::class);
        $stillValid = $evidence->evaluate($rows, $knowledge, [], $now);
        $this->assertSame(['eligible_with_live_checks' => 1], $stillValid['states']);
        $this->assertSame([$name], array_column($stillValid['routes'], 'domain'));
        $this->assertSame([], $evidence->evaluate($rows, $knowledge, [], $now + 23 * 86400)['routes']);
        $rows[0]['sample']['gaming_identity'] = str_repeat('b', 64);
        $this->assertSame([], $evidence->evaluate($rows, $knowledge, [], $now)['routes']);
        $rows[0]['sample']['gaming_identity'] = $identity;
        foreach ($rows as &$observation) $observation['sample']['method'] = 'server';
        unset($observation);
        $this->assertSame([], $evidence->evaluate($rows, $knowledge, [], $now)['routes']);
    }

    public function test_test_panel_controls_toggle_and_bound_capacity_without_per_service_env(): void
    {
        $service = $this->instance;
        $service->update(['configuration' => ['upstream' => null, 'upstream_port' => 53, 'domains' => []]]);
        $gaming = app(SmartDnsGaming::class);
        config(['smartdns.gaming.services' => [], 'smartdns.gaming.test_control' => true]);
        $this->assertFalse(SmartDnsGaming::selected($service->id));
        $this->artisan('smartdns:sync-proxy', ['--enable' => (string) $service->id, '--profile' => 'balanced'])->assertSuccessful();
        $this->assertTrue(SmartDnsGaming::selected($service->id));
        $limits = $gaming->configure($service->id, null, ['rules' => 90, 'streams' => 15, 'user_streams' => 100, 'rule_streams' => 40])['capacity'];
        $this->assertSame([64, 15, 8, 15], [$limits['rules'], $limits['streams'], $limits['user_streams'], $limits['rule_streams']]);
        $this->artisan('smartdns:sync-proxy', ['--disable' => (string) $service->id])->assertSuccessful();
        $this->assertFalse(SmartDnsGaming::selected($service->id));
        $this->assertTrue(SmartDnsGaming::disabledByOperator($service->id));
        config(['smartdns.gaming.test_control' => false]);
        $this->expectException(\InvalidArgumentException::class);
        $gaming->configure($service->id, true, SmartDnsGaming::BALANCED);
    }

    public function test_two_account_qa_is_ephemeral_and_never_enters_the_operational_registry(): void
    {
        $service = $this->instance;
        $service->update(['configuration' => ['upstream' => null, 'upstream_port' => 53, 'domains' => []]]);
        config(['smartdns.gaming.test_control' => true, 'smartdns.allow_proxy_pilot' => true]);
        $parts = [];
        foreach ([997 => '9.8.7.6', 998 => '9.8.7.7'] as $id => $ip) {
            $this->account($id, time() + 3600);
            $user = DB::table('v2_user')->find($id);
            $this->proveAddress($user, $ip);
            $parts[] = ['username' => $user->email, 'asn' => 64500];
        }
        $gaming = app(SmartDnsGaming::class);
        $domain = 'session.qa-operator.net';
        $gaming->configure($service->id, false, null, true, ['domain' => $domain, 'targets' => ['1.2.3.4'],
            'until' => time() + 600, 'participants' => $parts]);
        $this->assertFalse(SmartDnsGaming::selected($service->id));
        $this->assertNull(app(SmartDnsKnowledge::class)->declaration($domain));
        $this->assertCount(0, $gaming->decisions($service->id)['routes']);
        $policy = new \ReflectionMethod(SmartDnsService::class, 'policy');
        $spec = $policy->invoke(app(SmartDnsService::class), $service);
        $this->assertTrue($spec['qa_only']);
        $this->assertArrayNotHasKey('gaming_service', $spec);
        $this->assertCount(2, $spec['qa_target']['actors']);
        $this->assertCount(2, $spec['gaming_proxy']['rules'][0]['participants']);
        DB::table('v2_user')->where('id', 997)->update(['banned' => 1]);
        $fresh = $gaming->runtime($service, $service);
        $this->assertSame([SmartDnsGaming::actor($service->id, 998)], array_keys($fresh['rules'][0]['participants']));
        $gaming->configure($service->id, false, null, false);
        $this->assertNull($gaming->runtime($service, $service));
        $this->assertSame(0, DB::table(SmartDnsRuleBank::TRIALS)->count());
    }

    public function test_direct_proxy_uses_the_dns_host_and_preserves_review_and_recovery(): void
    {
        config(['smartdns.allow_proxy_pilot' => true]);
        $this->instance->update(['configuration' => ['upstream' => null, 'upstream_port' => 53, 'domains' => []]]);
        $user = $this->account(982, time() + 3600);
        DB::table('speedbox_smart_dns_gaming_control')->insert(['service_id' => $this->instance->id, 'paused' => false, 'qa_only' => true, 'qa_scope' => json_encode(['domain' => 'login.pilot.example.com', 'targets' => ['1.2.3.4'], 'until' => time() + 3600]), 'changed_at' => time()]);
        $this->proveAddress(DB::table('v2_user')->find(982), '9.8.7.6');
        $server = $this->instance->server;
        $version = \App\Services\ManagedVpnHost::smartDnsVersion();
        \Illuminate\Support\Facades\Cache::put("smartdns:helper:$server->id:$version:".hash('sha256', (string) $server->updated_at), true, 600);
        $session = str_repeat('e', 32);
        DB::table(SmartDnsLab::SESSIONS)->insert(['id' => $session, 'service_id' => $this->instance->id, 'host_id' => $this->instance->id,
            'subject' => 982, 'ends_at' => time() + 600, 'configuration' => json_encode(['scenario' => 'custom', 'transport' => 'ip', 'variant' => null,
                'capture_binding' => app(SmartDnsService::class)->diagnosticSelector($this->instance, 982, 'ip')])]);
        $ssh = \Mockery::mock(\App\Services\SshExecutor::class);
        $this->app->instance(\App\Services\SshExecutor::class, $ssh);
        $ssh->shouldReceive('withinBudget')->andReturnUsing(fn ($limit, $work) => $work());
        $down = true;
        $stopped = false;
        $ssh->shouldReceive('run')->andReturnUsing(function ($server, $command, $timeout, $input) use (&$down, &$stopped) {
            $request = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
            if ($request['action'] === 'diagnostic_read') {
                $this->assertSame($this->instance->managed_server_id, $server->id);
                return json_encode(['ok' => true, 'report' => ['items' => [['phase' => 'feature', 'name' => 'login.pilot.example.com',
                    'type' => 'A', 'asn' => 44244, 'resolver' => 'google-1', 'route' => 'local', 'ecs' => false, 'proxy' => false,
                    'destinations' => ['1.2.3.4', '127.0.0.1'], 'cnames' => [], 'rcodes' => ['0' => 2]]]]]);
            }
            $this->assertSame($this->instance->managed_server_id, $server->id);
            if ($request['action'] === 'proxy_status') {
                return json_encode(['ok' => true, 'proxy' => ['state' => $down ? 'proxy_port_443_in_use' : 'ready']]);
            }
            $this->assertSame('proxy_revoke', $request['action']);
            $stopped = true;
            return '{"ok":true,"state":"stopped"}';
        });
        $lab = app(SmartDnsLab::class);
        $proxy = app(SmartDnsProxyPilot::class);
        $data = ['session' => $session, 'sample' => $lab->report($session)['items'][0]['sample'], 'minutes' => 15];
        $this->assertSame([], $lab->subscriptions($this->instance->id, 'x'));
        $this->assertSame($user->email, $lab->subscriptions($this->instance->id, $user->email)[0]['email']);
        $this->assertSame([], $lab->subscriptions($this->instance->id + 1, '982'));
        try {
            $proxy->arm($data + ['mode' => 'reviewed']);
            $this->fail('Activated a real domain without matching device failures');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertSame([], $proxy->state()['pilots']);
        }
        $this->assertSame('queued', $proxy->arm($data + ['mode' => 'canary'])['state']);
        $id = $this->instance->id;
        $proxy->synchronize();
        $this->assertSame('proxy_port_443_in_use', $proxy->status($id)['proxy']['state']);
        $down = false;
        $local = $proxy->runtime($this->instance, $this->instance);
        $this->assertSame('ready', $proxy->status($id)['proxy']['state']);
        $this->assertSame('local', $local['role']);
        $this->assertSame($this->instance->dns_primary, $local['listen']);
        $this->assertSame(['1.2.3.4'], $local['targets']);
        $this->assertSame(44244, $local['asn']);
        $this->assertSame('stopped', $proxy->stop($id)['state']);
        $this->assertTrue($stopped);
        $this->assertNull($proxy->runtime($this->instance, $this->instance));

        $evidence = ['name' => 'login.pilot.example.com', 'asn' => 44244, 'type' => 'A', 'scenario' => 'custom',
            'phase' => 'feature', 'method' => 'device', 'same_network' => true, 'forced_direct' => true, 'proxy' => false, 'attempts' => 3,
            'successes' => 0, 'ecs' => false, 'failure' => 'service', 'route' => 'local'];
        $addTrial = fn ($window, $fields) => DB::table(SmartDnsRuleBank::TRIALS)->insert(['service_id' => $id, 'session_id' => $window,
            'fingerprint' => hash('sha256', $window), 'observation' => json_encode($fields), 'recorded_at' => time()]);
        $addTrial(str_repeat('a', 32), $evidence + ['resolver' => 'google-1']);
        $addTrial(str_repeat('b', 32), $evidence + ['resolver' => 'cloudflare-1']);
        $proxy->arm($data + ['mode' => 'reviewed']);
        $proxy->synchronize();
        $this->assertNotNull($proxy->runtime($this->instance, $this->instance));
        foreach (['c', 'd'] as $suffix) {
            $window = str_repeat($suffix, 32);
            DB::table(SmartDnsLab::SESSIONS)->insert(['id' => $window, 'service_id' => $id, 'host_id' => $id,
                'subject' => 982, 'ends_at' => time() + 600, 'configuration' => '{}']);
            $addTrial($window, array_replace($evidence, ['successes' => 3, 'forced_direct' => true, 'failure' => 'none']));
        }
        $proxy->synchronize();
        $this->assertSame('direct_recovered', $proxy->state()['pilots'][0]['reason']);
        $this->assertNull($proxy->runtime($this->instance, $this->instance));
    }

    public function test_tunneled_service_provisions_its_ingress_and_dedicated_tunnel_from_one_request(): void
    {
        config(['queue.default' => 'database']);
        $iran = ManagedServer::create(['name' => 'Iran', 'host' => '193.151.150.51', 'ssh_port' => 22]);
        $foreign = ManagedServer::create(['name' => 'Foreign', 'host' => '155.117.5.210', 'ssh_port' => 22]);
        $controller = app(SmartDnsController::class);
        $service = app(SmartDnsService::class);
        $body = [
            'name' => 'Automatic route', 'managed_server_id' => $foreign->id, 'ingress_server_id' => $iran->id,
            'doh_host' => 'dns.example.test', 'doh_port' => 2083,
            'configuration' => ['upstream' => '1.1.1.1'],
        ];
        $response = $controller->save(Request::create('/', 'POST', $body), $service);
        $origin = SmartDnsInstance::findOrFail($response->getData(true)['data']['id']);
        $edge = $origin->ingress;
        $tunnel = ServerTunnel::sole();
        $route = $origin->configuration['managed_tunnel'];
        $this->assertSame((int) $iran->id, (int) $edge->managed_server_id);
        $this->assertSame('193.151.150.51', $edge->dns_primary);
        $this->assertSame('127.0.0.1', $origin->configuration['relay_address']);
        $this->assertSame($tunnel->id, $route['id']);
        $this->assertTrue($route['owned']);
        $this->assertSame($route['port'], $tunnel->settings['mappings'][0]['public_port']);
        $this->assertSame(2083, $tunnel->settings['mappings'][0]['target_port']);
        $this->assertNotContains(53, array_column($tunnel->settings['mappings'], 'public_port'));
        $this->assertFalse($tunnel->settings['preserve_client_ip']);
        $this->assertSame('apply', $tunnel->operations()->sole()->action);
        $this->assertNotContains($edge->id, array_column($controller->index()->getData(true)['data'], 'id'));
        $this->assertTrue($service->synchronize($origin->id));
        $this->assertSame('queued', $origin->fresh()->status);
        $this->assertSame('running', VpnOperation::where('instance_id', $origin->id)->sole()->status);
    }

    public function test_tunneled_service_reuses_matching_forward_without_editing_it(): void
    {
        $iran = ManagedServer::create(['name' => 'Iran', 'host' => '193.151.150.51']);
        $foreign = ManagedServer::create(['name' => 'Foreign', 'host' => '155.117.5.210']);
        $tunnel = ServerTunnel::create([
            'name' => 'Shared', 'remote_name' => 'sb-'.str_repeat('a', 32), 'subnet' => 1200, 'secret' => str_repeat('a', 64),
            'iran_server_id' => $iran->id, 'foreign_server_id' => $foreign->id, 'status' => 'connected',
            'kind' => 'reverse', 'transport' => 'tcp', 'orientation' => 'normal',
            'settings' => ['tunnel_port' => 18083, 'mappings' => [['public_port' => 12083, 'target_port' => 2083]]],
        ]);
        $storedSettings = $tunnel->fresh()->settings;
        $request = Request::create('/', 'POST', [
            'name' => 'Reuse route', 'managed_server_id' => $foreign->id, 'ingress_server_id' => $iran->id,
            'doh_host' => 'dns.example.test', 'doh_port' => 2083,
        ]);
        $response = app(SmartDnsController::class)->save($request, app(SmartDnsService::class));
        $this->assertSame(['id' => $tunnel->id, 'owned' => false, 'port' => 12083],
            $response->getData(true)['data']['configuration']['managed_tunnel']);
        $this->assertSame($storedSettings, $tunnel->fresh()->settings);
        $this->assertSame(0, $tunnel->operations()->count());
    }

    public function test_ingress_access_refresh_does_not_need_a_healthy_origin_or_tunnel(): void
    {
        config(['queue.default' => 'database']);
        $iran = ManagedServer::create(['name' => 'Pilot Iran', 'host' => '193.151.150.51']);
        $service = app(SmartDnsService::class);
        VpnOperation::where('instance_id', $this->instance->id)->update(['status' => 'succeeded']);
        app(SmartDnsController::class)->save(Request::create('/', 'PUT', [
            'name' => 'Managed DNS', 'managed_server_id' => $this->instance->managed_server_id,
            'dns_primary' => $this->instance->dns_primary, 'ingress_server_id' => $iran->id,
            'doh_host' => $this->instance->doh_host,
        ]), $service, $this->instance->id);
        $origin = $this->instance->fresh();
        $edge = $origin->ingress;
        $edge->update(['status' => 'ready', 'last_synced_at' => now()]);
        $member = $this->account(231, time() + 600);
        $service->activate($member->token, '21.22.23.24', $origin->id, $edge->id);
        $service->activate($member->token, '21.22.23.25', $origin->id, $edge->id);
        $this->account(232, time() - 1);

        $origin->update(['status' => 'failed', 'last_synced_at' => now()->subMinutes(10)]);
        $edge->update(['last_synced_at' => now()->subMinutes(4)]);
        ServerTunnel::whereKey($origin->configuration['managed_tunnel']['id'])->update(['status' => 'stopped']);
        $ssh = \Mockery::mock(\App\Services\SshExecutor::class);
        $this->app->instance(\App\Services\SshExecutor::class, $ssh);
        $version = \App\Services\ManagedVpnHost::smartDnsVersion();
        $serverVersion = hash('sha256', (string) $iran->updated_at);
        \Illuminate\Support\Facades\Cache::put("smartdns:helper:$iran->id:$version:$serverVersion", true, 600);
        $ssh->shouldReceive('withinBudget')->once()->andReturnUsing(fn ($limit, $work) => $work());
        $ssh->shouldReceive('run')->once()->andReturnUsing(function ($host, $command, $timeout, $input) use ($iran, $edge, $member) {
            $this->assertSame($iran->id, $host->id);
            $request = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('refresh_access', $request['action']);
            $this->assertSame(['owner', 'access', 'valid_until', 'access_issued_at', 'dns_lease'], array_keys($request['policy']));
            $this->assertSame($edge->owner_id, $request['policy']['owner']);
            $this->assertSame(['21.22.23.25'], array_column($request['policy']['access'], 'ip'));
            $this->assertSame((int) $member->expired_at, $request['policy']['access'][0]['expires']);
            $this->assertGreaterThan(time(), $request['policy']['valid_until']);
            $key = $request['policy']['access'][0]['activity_key'];
            return json_encode(['ok' => true, 'refreshed' => true, 'doh_network_binding' => 1,
                'activity' => ['at' => time(), 'seen' => [$key => time() - 2]]]);
        });

        $this->artisan('smartdns:refresh-ingress-access', ['--host' => $edge->id])->assertExitCode(0);
        $this->assertTrue($edge->fresh()->isReady());
        $this->assertSame([231 => 1], app(\App\Services\AccountOnlineStatus::class)->counts([231, 232]));
        $this->assertSame('failed', $origin->fresh()->status);
    }

    public function test_pilot_controls_resolver_address_location_and_ecs_independently(): void
    {
        config(['queue.default' => 'database']);
        $controller = app(SmartDnsController::class);
        $service = app(SmartDnsService::class);
        $iran = ManagedServer::create(['name' => 'Pilot Iran', 'host' => '193.151.150.51']);
        $foreign = ManagedServer::create(['name' => 'Pilot Foreign', 'host' => '155.117.5.210']);
        $body = [
            'name' => 'PlayStation pilot', 'managed_server_id' => $foreign->id, 'ingress_server_id' => $iran->id,
            'doh_host' => 'pilot.example.test',
        ];
        $origin = null;
        $policy = new \ReflectionMethod(SmartDnsService::class, 'policy');
        $original = $this->instance->configuration;
        foreach (['8.8.8.8', '1.1.1.1'] as $upstream) {
            foreach (['iran' => 'local', 'foreign' => 'relay'] as $location => $route) {
                foreach ([false, true] as $ecs) {
                    $input = $body + ['configuration' => ['upstream' => $upstream, 'upstream_port' => 5353,
                        'pilot' => ['resolve_from' => $location, 'ecs' => $ecs]]];
                    $response = $controller->save(Request::create('/', $origin ? 'PUT' : 'POST', $input),
                        $service, $origin?->id);
                    $origin = SmartDnsInstance::findOrFail($response->getData(true)['data']['id']);
                    $edgePolicy = $policy->invoke($service, $origin->ingress);
                    $originPolicy = $policy->invoke($service, $origin);
                    $this->assertSame(['route' => $route, 'ecs' => $ecs], $edgePolicy['pilot']);
                    $this->assertSame(['route' => 'origin', 'ecs' => $ecs], $originPolicy['pilot']);
                    $this->assertSame($upstream, $edgePolicy['config']['upstream']);
                    $this->assertSame($edgePolicy['config'], $originPolicy['config']);
                    $this->assertSame(5353, $edgePolicy['config']['upstream_port']);
                    VpnOperation::where('service_type', 'smartdns')->where('instance_id', $origin->id)
                        ->update(['status' => 'succeeded']);
                }
            }
        }
        $controller->save(Request::create('/', 'PUT', $body + ['configuration' => ['pilot' => null]]),
            $service, $origin->id);
        $origin->refresh();
        $this->assertArrayNotHasKey('pilot', $policy->invoke($service, $origin->ingress));
        $this->assertArrayNotHasKey('pilot', $policy->invoke($service, $origin));
        $this->assertSame($original, $this->instance->fresh()->configuration);
    }

    public function test_local_pilot_applies_only_to_iran_and_stays_available_without_its_relay(): void
    {
        config(['queue.default' => 'database']);
        $iran = ManagedServer::create(['name' => 'Pilot Iran', 'host' => '193.151.150.51']);
        VpnOperation::where('instance_id', $this->instance->id)->update(['status' => 'succeeded']);
        app(SmartDnsController::class)->save(Request::create('/', 'PUT', [
            'name' => 'PlayStation pilot', 'managed_server_id' => $this->instance->managed_server_id,
            'dns_primary' => $this->instance->dns_primary, 'ingress_server_id' => $iran->id,
            'doh_host' => $this->instance->doh_host,
            'configuration' => ['upstream' => '9.9.9.9', 'pilot' => ['resolve_from' => 'iran', 'ecs' => true]],
        ]), app(SmartDnsService::class), $this->instance->id);
        $origin = $this->instance->fresh();
        ServerTunnel::whereKey($origin->configuration['managed_tunnel']['id'])->update(['status' => 'stopped']);
        \App\Models\TunnelOperation::where('action', 'apply')->update(['status' => 'failed']);
        $ssh = \Mockery::mock(\App\Services\SshExecutor::class);
        $this->app->instance(\App\Services\SshExecutor::class, $ssh);
        $version = \App\Services\ManagedVpnHost::smartDnsVersion();
        $serverVersion = hash('sha256', (string) $iran->updated_at);
        \Illuminate\Support\Facades\Cache::put("smartdns:helper:$iran->id:$version:$serverVersion", true, 600);
        $ssh->shouldReceive('run')->once()->andReturnUsing(function ($host, $command, $timeout, $input) use ($iran) {
            $this->assertSame($iran->id, $host->id);
            $payload = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('apply', $payload['action']);
            $this->assertSame(['route' => 'local', 'ecs' => true], $payload['policy']['pilot']);
            $this->assertSame('9.9.9.9', $payload['policy']['config']['upstream']);
            return '{"ok":true}';
        });

        $service = app(SmartDnsService::class);
        $this->assertTrue($service->synchronize($origin->id));
        $this->assertTrue($origin->fresh()->isReady());
        $user = $this->account(233, time() + 600);
        $this->assertTrue($service->details($user)['active']);
        $this->assertSame([$origin->ingress_instance_id], array_column($service->registrationEndpoints($user)['endpoints'], 'id'));
    }

    public function test_pilot_is_rejected_without_a_managed_tunnel(): void
    {
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('پایلوت PlayStation به ورودی تونلی مدیریت‌شده نیاز دارد.');
        app(SmartDnsController::class)->save(Request::create('/', 'PUT', [
            'name' => 'Direct DNS', 'managed_server_id' => $this->instance->managed_server_id,
            'dns_primary' => $this->instance->dns_primary, 'ingress_instance_id' => null,
            'configuration' => ['pilot' => ['resolve_from' => 'iran', 'ecs' => true]],
        ]), app(SmartDnsService::class), $this->instance->id);
    }

    public function test_automatic_creation_is_gated_and_saved_without_a_provider_address(): void
    {
        $controller = app(SmartDnsController::class);
        $service = app(SmartDnsService::class);
        $host = ManagedServer::create(['name' => 'DNS lab', 'host' => '23.24.25.26']);
        $body = ['name' => 'Automatic DNS', 'managed_server_id' => $host->id];
        config(['smartdns.allow_automatic' => false]);
        try {
            $controller->save(Request::create('/', 'POST', $body), $service);
            $this->fail('Expected the rollout gate to reject automatic mode.');
        } catch (\Illuminate\Validation\ValidationException $error) {
            $this->assertArrayHasKey('configuration.upstream', $error->errors());
        }
        $this->assertFalse(SmartDnsInstance::where('managed_server_id', $host->id)->exists());
        config(['smartdns.allow_automatic' => true]);
        try {
            $options = ['configuration' => ['upstream' => null, 'upstream_port' => 5353]];
            $controller->save(Request::create('/', 'POST', $body + $options), $service);
            $this->fail('Expected automatic mode to require the default port.');
        } catch (\Illuminate\Validation\ValidationException $error) {
            $this->assertArrayHasKey('configuration.upstream_port', $error->errors());
        }
        $response = $controller->save(Request::create('/', 'POST', $body + ['configuration' => ['upstream' => null]]), $service);
        $entry = SmartDnsInstance::findOrFail($response->getData(true)['data']['id']);
        $this->assertSame(['upstream' => null, 'upstream_port' => 53, 'domains' => []], $entry->configuration);
        $policy = (new \ReflectionMethod(SmartDnsService::class, 'policy'))->invoke($service, $entry);
        $this->assertNull($policy['config']['upstream']);
        $this->assertSame('local', $policy['resolver']['site']);
        $this->assertSame(['1.1.1.1', '1.0.0.1', '149.112.112.10', '8.8.8.8', '8.8.4.4', '149.112.112.12'],
            array_column($policy['resolver']['catalog'], 'address'));
    }

    public function test_pinned_upstream_and_port_survive_an_unrelated_edit_and_can_be_restored(): void
    {
        $controller = app(SmartDnsController::class);
        $service = app(SmartDnsService::class);
        $edit = ['name' => 'DNS renamed', 'managed_server_id' => $this->instance->managed_server_id,
            'dns_primary' => $this->instance->dns_primary];
        $commit = function (array $configuration) use ($controller, $service, $edit) {
            VpnOperation::where('instance_id', $this->instance->id)->update(['status' => 'succeeded']);
            $controller->save(Request::create('/', 'PUT', $edit + ['configuration' => $configuration]), $service, $this->instance->id);
            return $this->instance->fresh();
        };
        $commit(['upstream' => '10.90.0.1', 'upstream_port' => 5353]);
        $this->assertSame(['upstream' => '10.90.0.1', 'upstream_port' => 5353, 'domains' => []], $commit([])->configuration);
        $this->assertNull($commit(['upstream' => null, 'upstream_port' => 53])->configuration['upstream']);
        $manual = $commit(['upstream' => '10.90.0.1', 'upstream_port' => 5353]);
        $policy = (new \ReflectionMethod(SmartDnsService::class, 'policy'))->invoke($service, $manual);
        $this->assertArrayNotHasKey('resolver', $policy);
        $this->assertSame('10.90.0.1', $policy['config']['upstream']);
        $this->assertSame(5353, $policy['config']['upstream_port']);
    }

    public function test_automatic_tunnel_publishes_both_roles_and_brings_up_iran_while_foreign_is_down(): void
    {
        config(['queue.default' => 'database']);
        $iran = ManagedServer::create(['name' => 'Pilot Iran', 'host' => '193.151.150.51']);
        VpnOperation::where('instance_id', $this->instance->id)->update(['status' => 'succeeded']);
        app(SmartDnsController::class)->save(Request::create('/', 'PUT', [
            'name' => 'Automatic lab', 'managed_server_id' => $this->instance->managed_server_id,
            'dns_primary' => $this->instance->dns_primary, 'ingress_server_id' => $iran->id,
            'doh_host' => $this->instance->doh_host, 'configuration' => ['upstream' => null],
        ]), app(SmartDnsService::class), $this->instance->id);
        $origin = $this->instance->fresh();
        $route = $origin->configuration['managed_tunnel'];
        ServerTunnel::whereKey($route['id'])->update(['status' => 'stopped']);
        \App\Models\TunnelOperation::where('action', 'apply')->update(['status' => 'failed']);
        $ssh = \Mockery::mock(\App\Services\SshExecutor::class);
        $this->app->instance(\App\Services\SshExecutor::class, $ssh);
        $version = \App\Services\ManagedVpnHost::smartDnsVersion();
        $serverVersion = hash('sha256', (string) $iran->updated_at);
        \Illuminate\Support\Facades\Cache::put("smartdns:helper:$iran->id:$version:$serverVersion", true, 600);
        $ssh->shouldReceive('run')->once()->andReturnUsing(function ($host, $command, $timeout, $input) use ($iran, $version) {
            $this->assertSame($iran->id, $host->id);
            $this->assertStringContainsString("/release-$version/host.py", $command);
            $payload = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('apply', $payload['action']);
            $this->assertNull($payload['policy']['config']['upstream']);
            $this->assertSame('iran', $payload['policy']['resolver']['site']);
            $this->assertArrayHasKey('relay_upstream', $payload['policy']);
            return '{"ok":true}';
        });
        $service = app(SmartDnsService::class);
        $policy = new \ReflectionMethod(SmartDnsService::class, 'policy');
        $originPolicy = $policy->invoke($service, $origin);
        $this->assertSame('foreign', $originPolicy['resolver']['site']);
        $this->assertNull($originPolicy['config']['upstream']);
        $this->assertArrayHasKey('relay_token_hash', $originPolicy);
        $this->assertTrue($service->synchronize($origin->id));
        $this->assertTrue($origin->fresh()->isReady());
        $this->assertTrue($origin->fresh()->ingress->isReady());
    }

    public function test_engine_health_checks_the_client_dns_addresses_and_the_configured_relay(): void
    {
        $host = $this->instance;
        $iran = ManagedServer::create(['name' => 'Health ingress', 'host' => '193.151.150.51']);
        $version = \App\Services\ManagedVpnHost::smartDnsVersion();
        $cache = \Illuminate\Support\Facades\Cache::class;
        foreach ([$host->server, $iran] as $server) {
            $cache::put("smartdns:helper:$server->id:$version:".hash('sha256', (string) $server->updated_at), true, 600);
        }
        $ssh = $this->mock(\App\Services\SshExecutor::class);
        $ssh->shouldReceive('withinBudget')->andReturnUsing(fn ($budget, $work) => $work());

        $exitDns = false;
        $entryAlias = true;
        $entryLease = 3586;
        $entryState = 'ready';
        $relayError = null;
        $probes = 0;
        $exitReportUnavailable = false;
        $ssh->shouldReceive('run')->andReturnUsing(function ($server, $command, $timeout, $input) use ($iran, $host,
            &$exitDns, &$entryAlias, &$entryLease, &$entryState, &$relayError, &$probes, &$exitReportUnavailable) {
            $isIran = $server->id === $iran->id;
            $request = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
            if ($request['action'] === 'check_relay') {
                $this->assertTrue($isIran);
                $probes++;
                if ($relayError instanceof \RuntimeException) throw $relayError;
                return json_encode($relayError ? ['ok' => false, 'error' => $relayError] : ['ok' => true], JSON_THROW_ON_ERROR);
            }
            $this->assertSame('engine_status', $request['action']);
            if (!$isIran && $exitReportUnavailable) throw new \RuntimeException('fixture SSH unavailable');
            return json_encode(['ok' => true, 'engine' => ['state' => $isIran ? $entryState : 'ready', 'resolver' => [
                'management' => ['ordinary_seconds_remaining' => $isIran ? $entryLease : 3583],
                'ingress_listeners' => $isIran ? [
                    $iran->host => ['dns' => true], '193.151.150.55' => ['dns' => $entryAlias],
                ] : [$host->dns_primary => ['dns' => $exitDns]],
                'health' => ['local/quad9-1' => ['successes' => 8, 'dns_success_rate' => 1, 'backoff_seconds' => 0]],
            ]]], JSON_THROW_ON_ERROR);
        });
        $engine = fn () => app(SmartDnsLab::class)->engine($host->id);

        $this->assertSame('entry_dns_failed', $engine()['health']['state']);
        $exitDns = true;
        $this->assertSame('healthy', $engine()['health']['state']);
        $exitDns = false;

        config(['queue.default' => 'database']);
        VpnOperation::where('instance_id', $host->id)->update(['status' => 'succeeded']);
        app(SmartDnsController::class)->save(Request::create('/', 'PUT', [
            'name' => 'Health tunnel', 'managed_server_id' => $host->managed_server_id,
            'dns_primary' => $host->dns_primary, 'ingress_server_id' => $iran->id,
            'ingress_dns_secondary' => '193.151.150.55',
            'doh_host' => $host->doh_host, 'configuration' => ['upstream' => null],
        ]), app(SmartDnsService::class), $host->id);

        $result = $engine();
        $this->assertSame('healthy', $result['health']['state']);
        $this->assertSame(['entry' => 'ready'], $result['health']['dns']);
        $this->assertFalse($result['hosts']['exit']['resolver']['ingress_listeners'][$host->dns_primary]['dns']);
        $exitReportUnavailable = true;
        $this->assertSame('healthy', $engine()['health']['state']);
        $this->assertSame(1, $probes, 'opening status again should reuse the current relay probe');
        $exitReportUnavailable = false;

        $entryAlias = false;
        $this->assertSame('entry_dns_failed', $engine()['health']['state']);
        $entryAlias = true;
        $entryLease = 0;
        $this->assertSame('entry_dns_failed', $engine()['health']['state']);
        $entryLease = 3586;
        $entryState = 'stale';
        $this->assertSame('entry_unknown', $engine()['health']['state']);
        $entryState = 'ready';

        $this->travel(26)->seconds();
        $relayError = 'relay_tcp';
        $result = $engine()['health'];
        $this->assertSame('fallback_failed', $result['state']);
        $this->assertSame(['state' => 'failed', 'reason' => 'relay_tcp', 'mode' => 'fallback'], $result['relay']);
        $this->travel(26)->seconds();
        $relayError = new \RuntimeException('fixture management failure', 1001);
        $this->assertSame('relay_unknown', $engine()['health']['state']);

        $host->refresh();
        $config = $host->configuration;
        unset($config['ingress_dns_secondary']);
        $config['upstream'] = '9.9.9.9';
        $host->update(['dns_secondary' => $host->dns_primary, 'configuration' => $config]);
        $relayError = null;
        $this->assertSame('exit_dns_failed', $engine()['health']['state']);
        $exitDns = true;
        $this->assertSame('healthy', $engine()['health']['state']);
        $this->travel(26)->seconds();
        $relayError = 'relay_dns_upstream';
        $this->assertSame('relay_failed', $engine()['health']['state']);

        $config['pilot'] = ['resolve_from' => 'iran', 'ecs' => true];
        $host->update(['dns_secondary' => null, 'configuration' => $config]);
        $before = $probes;
        $result = $engine()['health'];
        $this->assertSame('healthy', $result['state']);
        $this->assertSame('not_required', $result['relay']['state']);
        $this->assertSame($before, $probes);

        unset($config['pilot'], $config['relay_address'], $config['relay_port'], $config['managed_tunnel']);
        $host->update(['configuration' => $config]);
        $host->ingress()->update(['doh_host' => 'separate-ingress.example.test']);
        $exitDns = false;
        $result = $engine()['health'];
        $this->assertSame('exit_dns_failed', $result['state']);
        $this->assertSame('not_required', $result['relay']['state']);
        $host->update(['enabled' => false]);
        $this->assertSame('disabled', $engine()['health']['state']);
        $this->assertSame($before, $probes);
    }

    public function test_proxy_roles_follow_the_managed_mapping_without_modifying_it(): void
    {
        config(['queue.default' => 'database', 'smartdns.allow_proxy_pilot' => true]);
        $iran = ManagedServer::create(['name' => 'Proxy Iran', 'host' => '193.151.150.51']);
        VpnOperation::where('instance_id', $this->instance->id)->update(['status' => 'succeeded']);
        app(SmartDnsController::class)->save(Request::create('/', 'PUT', [
            'name' => 'Shared TLS lab', 'managed_server_id' => $this->instance->managed_server_id,
            'dns_primary' => $this->instance->dns_primary, 'ingress_server_id' => $iran->id,
            'doh_host' => $this->instance->doh_host, 'configuration' => ['upstream' => null],
        ]), app(SmartDnsService::class), $this->instance->id);
        $origin = $this->instance->fresh(['ingress']);
        $ingress = $origin->ingress;
        $route = $origin->configuration['managed_tunnel'];
        $tunnel = ServerTunnel::findOrFail($route['id']);
        $settings = $tunnel->settings;
        $ingress->update(['status' => 'ready', 'last_synced_at' => now()]);
        $this->proveAddress($this->account(983, time() + 600), '9.8.7.6', $ingress);
        $generation = app(SmartDnsService::class)->proxyGrant($ingress, 983)['generation'];
        DB::table('speedbox_smart_dns_gaming_control')->insert(['service_id' => $origin->id, 'paused' => false, 'qa_only' => true, 'qa_scope' => json_encode(['domain' => 'login.pilot.example.com', 'targets' => ['1.2.3.4'], 'until' => time() + 3600]), 'changed_at' => time()]);
        DB::table(SmartDnsProxyPilot::TABLE)->insert(['service_id' => $origin->id, 'proxy_server_id' => $origin->managed_server_id,
            'revision' => str_repeat('b', 32), 'state' => 'queued', 'enabled' => true, 'expires_at' => time() + 400,
            'configuration' => json_encode(['managed' => true, 'subject' => 983, 'generation' => $generation, 'source_hash' => hash('sha256', inet_pton('9.8.7.6')),
                'domain' => 'login.pilot.example.com', 'asn' => 44244, 'targets' => ['1.2.3.4']])]);
        $compile = new \ReflectionMethod(SmartDnsService::class, 'policy');
        $dns = app(SmartDnsService::class);
        $entry = $compile->invoke($dns, $ingress);
        $exit = $compile->invoke($dns, $origin);
        $this->assertSame('ingress', $entry['tls_proxy']['role']);
        $this->assertSame($ingress->dns_primary, $entry['tls_proxy']['listen']);
        $this->assertSame((int) $route['port'], $entry['relay_upstream']['port']);
        $this->assertSame('egress', $exit['tls_proxy']['role']);
        $this->assertSame(['1.2.3.4'], $exit['tls_proxy']['targets']);
        $this->assertArrayNotHasKey('source', $exit['tls_proxy']);
        $this->assertArrayNotHasKey('subject', $exit['tls_proxy']);
        $this->assertSame($entry['tls_proxy']['revision'], $exit['tls_proxy']['revision']);
        $this->assertSame($entry['tls_proxy']['key'], $exit['tls_proxy']['key']);
        $this->assertNotSame($entry['relay_upstream']['token'], $entry['tls_proxy']['key']);
        $this->assertSame($settings, $tunnel->fresh()->settings);

        $settings['mappings'] = [['public_port' => $route['port'] + 1, 'target_port' => $origin->doh_port]];
        $tunnel->update(['settings' => $settings]);
        $this->assertArrayNotHasKey('tls_proxy', $compile->invoke($dns, $ingress));
        $configuration = $origin->configuration;
        $configuration['managed_tunnel']['port']++;
        $configuration['relay_port']++;
        $origin->update(['configuration' => $configuration]);
        $newEntry = $compile->invoke($dns, $ingress, $origin);
        $newExit = $compile->invoke($dns, $origin);
        $this->assertNotSame($entry['tls_proxy']['key'], $newEntry['tls_proxy']['key']);
        $this->assertSame($newEntry['tls_proxy']['key'], $newExit['tls_proxy']['key']);
        $this->assertSame($settings, $tunnel->fresh()->settings);
        $apply = \App\Models\TunnelOperation::where('tunnel_id', $tunnel->id)->where('action', 'apply')->firstOrFail();
        app(\App\Services\TunnelManager::class)->finish($apply, 'succeeded', 'Test mapping installed');
        $replacement = ManagedServer::create(['name' => 'Replacement exit', 'host' => '155.117.5.210']);
        $newRoute = app(\App\Services\SmartDnsTunnel::class)->provision($iran, $replacement, $ingress->dns_primary,
            $origin->doh_port, 'Transfer lab');
        $moved = clone $origin;
        $moved->fill(['managed_server_id' => $replacement->id, 'configuration' => array_replace($configuration,
            ['managed_tunnel' => $newRoute, 'relay_port' => $newRoute['port']])]);
        $proxy = app(SmartDnsProxyPilot::class);
        $this->assertNotSame($newExit['tls_proxy']['key'], $proxy->runtime($moved, $moved)['key']);
        $this->assertSame($proxy->runtime($moved, $moved)['key'], $proxy->runtime($moved, $ingress)['key']);
        $this->assertNull($proxy->runtime($moved, $origin));
        DB::table('speedbox_smart_dns_ingress_accounts')->where('user_id', 983)->update(['source_ip' => '9.8.7.5']);
        $this->assertNull($proxy->runtime($moved, $moved));
    }

    public function test_dns_sync_adopts_a_moved_port_without_editing_a_shared_tunnel(): void
    {
        $iran = ManagedServer::create(['name' => 'Iran', 'host' => '193.151.150.51']);
        $foreign = ManagedServer::create(['name' => 'Foreign', 'host' => '155.117.5.210']);
        $shared = ServerTunnel::create([
            'name' => 'Shared', 'remote_name' => 'sb-'.str_repeat('c', 32), 'subnet' => 1350, 'secret' => str_repeat('c', 64),
            'iran_server_id' => $iran->id, 'foreign_server_id' => $foreign->id, 'status' => 'connected',
            'kind' => 'reverse', 'transport' => 'tcp', 'orientation' => 'normal',
            'settings' => ['tunnel_port' => 18083, 'mappings' => [['public_port' => 12083, 'target_port' => 2083]]],
        ]);
        $request = Request::create('/', 'POST', [
            'name' => 'Repair route', 'managed_server_id' => $foreign->id, 'ingress_server_id' => $iran->id,
            'doh_host' => 'dns.example.test', 'doh_port' => 2083,
        ]);
        $controller = app(SmartDnsController::class);
        $service = app(SmartDnsService::class);
        $id = $controller->save($request, $service)->getData(true)['data']['id'];
        $shared->update(['settings' => array_replace($shared->settings,
            ['mappings' => [['public_port' => 12084, 'target_port' => 2083]]])]);
        $entry = SmartDnsInstance::findOrFail($id);
        $tunnel = app(\App\Services\SmartDnsTunnel::class);
        $this->assertStringContainsString('پورت داخلی Smart DNS اصلاح شد', $tunnel->reconcileMapping($entry));
        $this->assertSame(12084, $entry->configuration['relay_port']);
        $this->assertSame($shared->id, $entry->configuration['managed_tunnel']['id']);
        $this->assertTrue($tunnel->ready($entry->configuration['managed_tunnel'], $entry));
        $this->assertEquals($shared->settings, $shared->fresh()->settings);
        $this->assertNull($tunnel->reconcileMapping($entry));

        config(['queue.default' => 'database']);
        $shared->update(['settings' => array_replace($shared->settings,
            ['mappings' => [['public_port' => 12084, 'target_port' => 2090]]])]);
        VpnOperation::where('instance_id', $entry->id)->update(['status' => 'succeeded']);
        $controller->action(Request::create('/', 'POST', ['action' => 'sync']), $entry->id, $service);
        $this->assertTrue($service->synchronize($entry->id));
        $entry->refresh();
        $newRoute = $entry->configuration['managed_tunnel'];
        $this->assertNotSame($shared->id, $newRoute['id']);
        $this->assertTrue($newRoute['owned']);
        $this->assertSame($newRoute['port'], $entry->configuration['relay_port']);
        $this->assertEquals($shared->settings, $shared->fresh()->settings);
        $this->assertEmpty($entry->configuration['retiring_tunnels'] ?? []);
        $this->assertTrue($service->synchronize($entry->id));
        $this->assertSame($newRoute, $entry->fresh()->configuration['managed_tunnel']);
        $this->assertSame(2, ServerTunnel::count());
    }

    public function test_target_ports_on_other_entrances_do_not_block_a_new_managed_forward(): void
    {
        config(['queue.default' => 'database']);
        $old = ManagedServer::create(['name' => 'Old Iran', 'host' => '193.151.150.51', 'ssh_port' => 22]);
        $new = ManagedServer::create(['name' => 'New Iran', 'host' => '185.215.230.37', 'ssh_port' => 22]);
        $foreign = ManagedServer::create(['name' => 'Outside', 'host' => '155.117.5.210', 'ssh_port' => 22]);
        $previous = ServerTunnel::create([
            'name' => 'Previous forward', 'remote_name' => 'sb-'.str_repeat('e', 32), 'subnet' => 1401,
            'secret' => str_repeat('e', 64), 'iran_server_id' => $old->id, 'foreign_server_id' => $foreign->id,
            'status' => 'connected', 'kind' => 'reverse', 'transport' => 'tcp', 'orientation' => 'normal',
            'settings' => ['tunnel_port' => 18083, 'mappings' => [['public_port' => 12083, 'target_port' => 2083]]],
        ]);
        $storedSettings = $previous->fresh()->settings;
        $manager = app(\App\Services\TunnelManager::class);
        $this->assertContains(2083, $manager->reservedPorts($foreign));
        $this->assertNotContains(2083, $manager->reservedPorts($foreign, includeForwardTargets: false));
        $this->assertContains(12083, $manager->reservedPorts($old, includeForwardTargets: false));
        $route = app(\App\Services\SmartDnsTunnel::class)->provision($new, $foreign, $new->host, 2083, 'New entry');
        $this->assertTrue($route['owned']);
        $tunnel = ServerTunnel::findOrFail($route['id']);
        $this->assertSame((int) $new->id, (int) $tunnel->iran_server_id);
        $this->assertSame([['public_port' => $route['port'], 'target_port' => 2083]], $tunnel->settings['mappings']);
        $this->assertSame($storedSettings, $previous->fresh()->settings);

        $foreign->update(['ssh_port' => 2083]);
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('پورت DNS یا HTTPS خروجی در سرور خارج رزرو شده است.');
        app(\App\Services\SmartDnsTunnel::class)->provision($old, $foreign, $old->host, 2083, 'Real conflict');
    }

    public function test_direct_secondary_is_an_address_of_the_same_resolver(): void
    {
        $service = app(SmartDnsService::class);
        VpnOperation::where('instance_id', $this->instance->id)->update(['status' => 'succeeded']);
        app(SmartDnsController::class)->save(Request::create('/', 'PUT', [
            'name' => 'Direct alias', 'managed_server_id' => $this->instance->managed_server_id,
            'dns_primary' => '8.8.8.8', 'dns_secondary' => '8.8.8.9', 'doh_host' => $this->instance->doh_host,
        ]), $service, $this->instance->id);
        $instance = $this->instance->fresh();
        $policy = new \ReflectionMethod(SmartDnsService::class, 'policy');
        $this->assertSame('8.8.8.9', $policy->invoke($service, $instance)['secondary_dns_address']);
        $user = $this->account(194, time() + 3600);
        $instance->update(['status' => 'ready', 'last_synced_at' => now()]);
        $key = (new \ReflectionMethod($service, 'profileCapability'))->invoke($service, $instance);
        $cache = app('cache');
        $cache->put($key, true, 600);
        $this->assertArrayNotHasKey('ios_profile', $service->details($user));
        $addresses = ['8.8.8.8', '8.8.8.9'];
        $this->profileReady($instance, $addresses);
        $details = $service->details($user);
        $this->assertSame($addresses[1], $details['secondary']);
        config(['app.url' => 'https://accounts.speedbox.example']);
        $output = '/smart-dns/profile.mobileconfig';
        $xml = $this->post($output, ['ticket' => $details['ios_profile']])->assertOk()->getContent();
        $this->assertSame($addresses, $this->profileAddresses($xml));
        $this->assertStringContainsString($details['doh'], $xml);
        $doc = new \DOMDocument();
        $doc->loadXML($xml, LIBXML_NONET);
        $xp = new \DOMXPath($doc);
        $rule = '//key[.="OnDemandRules"]/following-sibling::array[1]/dict';
        $this->assertSame('EvaluateConnection', $xp->evaluate("string($rule/key[.='Action']/following-sibling::string[1])"));
        $exception = "$rule/key[.='ActionParameters']/following-sibling::array[1]/dict";
        $this->assertSame('NeverConnect', $xp->evaluate("string($exception/key[.='DomainAction']/following-sibling::string[1])"));
        $hosts = $xp->query("$exception/key[.='Domains']/following-sibling::array[1]/string");
        $this->assertSame(['accounts.speedbox.example', $instance->doh_host], array_map(fn ($n) => $n->textContent, iterator_to_array($hosts)));
        $this->assertStringNotContainsString('AllowFailover', $xml);
        // A signed ticket cannot be reused for an edited pair on the same host.
        $instance->update(['configuration' => array_replace($instance->configuration, ['secondary_dns_address' => '8.8.8.10'])]);
        $this->assertArrayNotHasKey('ios_profile', $service->details($user));
        $this->profileReady($instance, [$addresses[0], '8.8.8.10']);
        $this->post($output, ['ticket' => $details['ios_profile']])->assertForbidden();
        $this->assertImmediateNetworkChange($service, $user, $instance, $instance);

    }

    private function assertImmediateNetworkChange(SmartDnsService $service, object $user, SmartDnsInstance $parent, SmartDnsInstance $host): void
    {
        $state = DB::table(\App\Services\SmartDnsNetworkBinding::TABLE)->where('user_id', $user->id);
        foreach (['21.22.23.24', '21.22.23.25'] as $ip) {
            $challenge = explode('.', $service->registrationQuery($host->id, $user->token));
            $until = (int) $challenge[0];
            $key = hash_hmac('sha256', 'smartdns-registration-v1:'.$host->id, config('app.key'));
            $sig = hash_hmac('sha256', "proof:$until:$challenge[1]:$ip", $key);
            $service->activateFromDns($user->token, "sbip1:$until:$ip:$sig", $host->id);
            $row = $state->first();
            $this->assertSame($ip, $row->address);
            $this->assertSame(0, (int) $row->deadline);
            $this->assertSame([], json_decode($row->waiting, true));
            $this->assertSame(\App\Services\SmartDnsNetworkBinding::servingHosts($parent), array_keys(json_decode($row->hosts, true)));
            $policy = (new \ReflectionMethod($service, 'policy'))->invoke($service, $host);
            $this->assertSame([$ip], array_column($policy['access'], 'ip'));
            $this->assertTrue($service->details($user)['registration']['verified']);
        }
    }

    public function test_two_a_management_name_needs_an_unambiguous_configured_primary(): void
    {
        $controller = app(SmartDnsController::class);
        $select = new \ReflectionMethod($controller, 'primaryFromRecords');
        $pair = ['8.8.8.8', '8.8.8.9'];
        foreach ([$pair, array_reverse($pair)] as $records) {
            $this->assertSame($pair[0], $select->invoke($controller, $records, $pair[1]));
            $this->assertNull($select->invoke($controller, $records, null));
            $this->assertNull($select->invoke($controller, $records, '1.1.1.1'));
            $this->assertNull($select->invoke($controller, [...$records, '1.1.1.1'], $pair[1]));
        }
        $this->assertNull($select->invoke($controller, ['127.0.0.1', $pair[1]], $pair[1]));
        $this->assertSame($pair[0], $select->invoke($controller, [$pair[0]], null));
    }

    public function test_second_address_is_served_on_the_same_iran_ingress_with_one_registration(): void
    {
        config(['queue.default' => 'database']);
        $service = app(SmartDnsService::class);
        $iran = ManagedServer::create(['name' => 'Iran', 'host' => '193.151.150.51']);
        VpnOperation::where('instance_id', $this->instance->id)->update(['status' => 'succeeded']);
        app(SmartDnsController::class)->save(Request::create('/', 'PUT', [
            'name' => 'Ingress alias', 'managed_server_id' => $this->instance->managed_server_id,
            'dns_primary' => $this->instance->dns_primary, 'ingress_dns_secondary' => '193.151.150.55',
            'ingress_server_id' => $iran->id, 'doh_host' => $this->instance->doh_host,
        ]), $service, $this->instance->id);
        $origin = $this->instance->fresh();
        $origin->update(['status' => 'ready', 'last_synced_at' => now()]);
        $origin->ingress->update(['status' => 'ready', 'last_synced_at' => now()]);
        $user = $this->account(193, time() + 3600);
        $details = $service->details($user);
        $this->assertSame('193.151.150.51', $details['primary']);
        $this->assertSame('193.151.150.55', $details['secondary']);
        $this->assertNull($origin->dns_secondary);
        $host = $origin->ingress;
        $addresses = [$details['primary'], $details['secondary']];
        $this->profileReady($host, $addresses);
        $details = $service->details($user);
        $xml = $this->post('/smart-dns/profile.mobileconfig', ['ticket' => $details['ios_profile']])->assertOk()->getContent();
        $this->assertSame($addresses, $this->profileAddresses($xml));
        $this->assertNotContains($origin->dns_primary, $details['profile_addresses']);
        $this->assertSame([$origin->ingress_instance_id], array_column($service->registrationEndpoints($user)['endpoints'], 'id'));
        $service->activate($user->token, '21.22.23.24', $origin->id, $origin->ingress_instance_id);
        $policy = new \ReflectionMethod(SmartDnsService::class, 'policy');
        $edgePolicy = $policy->invoke($service, $origin->ingress);
        $this->assertTrue($edgePolicy['profile_doh_443']);
        $this->assertFalse($policy->invoke($service, $origin)['profile_doh_443']);
        $this->assertSame('193.151.150.55', $edgePolicy['secondary_dns_address']);
        $this->assertSame(['21.22.23.24'], array_column($edgePolicy['access'], 'ip'));
        $this->assertArrayNotHasKey('secondary_dns_address', $policy->invoke($service, $origin));
        $this->assertSame([], $policy->invoke($service, $origin)['access']);
        $this->assertImmediateNetworkChange($service, $user, $origin, $host);
    }

    public function test_existing_service_moves_between_modes_and_changes_ingress_with_same_subscription(): void
    {
        config(['queue.default' => 'database']);
        $service = app(SmartDnsService::class);
        $controller = app(SmartDnsController::class);
        $iran = ManagedServer::create(['name' => 'Iran', 'host' => '193.151.150.51', 'ssh_port' => 22]);
        $secondIran = ManagedServer::create(['name' => 'Another Iran', 'host' => '193.151.150.52', 'ssh_port' => 22]);
        $user = $this->account(190, time() + 3600);
        $body = [
            'name' => 'Change route', 'managed_server_id' => $this->instance->managed_server_id,
            'dns_primary' => $this->instance->dns_primary, 'ingress_server_id' => $iran->id,
            'doh_host' => 'doh.example.test', 'doh_port' => 2083,
        ];
        $finishOperations = static function (): void {
            VpnOperation::whereIn('status', ['queued', 'running'])->update(['status' => 'succeeded']);
            \App\Models\TunnelOperation::where('status', 'queued')->update(['status' => 'succeeded']);
            DB::table('speedbox_tunnel_leases')->delete();
        };
        $finishOperations();
        $controller->save(Request::create('/', 'PUT', $body), $service, $this->instance->id);
        $origin = $this->instance->fresh();
        $oldIngress = $origin->ingress;
        $firstRoute = $origin->configuration['managed_tunnel'];
        $this->assertSame((int) $iran->id, (int) $oldIngress->managed_server_id);
        $finishOperations();

        $controller->save(Request::create('/', 'PUT', array_replace($body, ['ingress_server_id' => $secondIran->id])),
            $service, $origin->id);
        $origin->refresh();
        $this->assertSame((int) $secondIran->id, (int) $origin->ingress->managed_server_id);
        $this->assertSame([['ingress_id' => $oldIngress->id, 'route' => $firstRoute]], $origin->configuration['retiring_ingresses']);
        $finishOperations();

        unset($body['ingress_server_id']);
        $controller->save(Request::create('/', 'PUT', $body + ['ingress_instance_id' => null]), $service, $origin->id);
        $origin->refresh();
        $this->assertNull($origin->ingress_instance_id);
        $this->assertArrayNotHasKey('managed_tunnel', $origin->configuration);
        $this->assertCount(2, $origin->configuration['retiring_ingresses']);
        $this->assertSame($origin->id, (int) DB::table('v2_user')->where('id', $user->id)->value('smart_dns_instance_id'));
    }

    public function test_failed_topology_change_restores_previous_direct_service(): void
    {
        config(['queue.default' => 'database']);
        $controller = app(SmartDnsController::class);
        $iran = ManagedServer::create(['name' => 'Iran', 'host' => '193.151.150.51']);
        $ssh = \Mockery::mock(\App\Services\SshExecutor::class);
        $this->app->instance(\App\Services\SshExecutor::class, $ssh);
        $server = $this->instance->server;
        $version = \App\Services\ManagedVpnHost::smartDnsVersion();
        $serverVersion = hash('sha256', (string) $server->updated_at);
        \Illuminate\Support\Facades\Cache::put("smartdns:helper:$server->id:$version:$serverVersion", true, 600);
        $ssh->shouldReceive('run')->once()->andReturnUsing(function ($host, $command, $timeout, $input) use ($server) {
            $this->assertSame($server->id, $host->id);
            $payload = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('apply', $payload['action']);
            $this->assertArrayNotHasKey('relay_token_hash', $payload['policy']);
            return '{"ok":true}';
        });
        VpnOperation::where('instance_id', $this->instance->id)->update(['status' => 'succeeded']);
        $service = app(SmartDnsService::class);
        $controller->save(Request::create('/', 'PUT', [
            'name' => 'Move', 'managed_server_id' => $server->id,
            'dns_primary' => $this->instance->dns_primary, 'ingress_server_id' => $iran->id,
            'doh_host' => $this->instance->doh_host,
        ]), $service, $this->instance->id);
        \App\Models\TunnelOperation::where('action', 'apply')->update(['status' => 'failed']);
        $this->assertTrue($service->synchronize($this->instance->id));
        $restored = $this->instance->fresh();
        $this->assertNull($restored->ingress_instance_id);
        $this->assertSame($this->instance->name, $restored->name);
        $this->assertSame('ready', $restored->status);
        $this->assertCount(1, $restored->configuration['retiring_ingresses']);
        $operation = VpnOperation::where('instance_id', $restored->id)->latest('id')->firstOrFail();
        $this->assertSame('failed', $operation->status);
        $this->assertStringContainsString('مسیر قبلی بازیابی شد', $operation->log);
    }

    public function test_tunneled_backup_reuses_verified_ip_without_second_domain(): void
    {
        config(['queue.default' => 'database']);
        $service = app(SmartDnsService::class);
        $iran = ManagedServer::create(['name' => 'Iran', 'host' => '193.151.150.51']);
        VpnOperation::where('instance_id', $this->instance->id)->update(['status' => 'succeeded']);
        app(SmartDnsController::class)->save(Request::create('/', 'PUT', [
            'name' => 'Backup test', 'managed_server_id' => $this->instance->managed_server_id,
            'dns_primary' => $this->instance->dns_primary, 'dns_secondary' => $this->instance->dns_primary,
            'ingress_server_id' => $iran->id, 'doh_host' => $this->instance->doh_host,
        ]), $service, $this->instance->id);
        $origin = $this->instance->fresh();
        $origin->update(['status' => 'ready', 'last_synced_at' => now()]);
        $origin->ingress->update(['status' => 'ready', 'last_synced_at' => now()]);
        $user = $this->account(191, time() + 3600);
        $this->assertSame($origin->dns_primary, $service->details($user)['secondary']);
        $this->profileReady($origin->ingress, [$origin->ingress->dns_primary]);
        $this->assertSame([$origin->ingress->dns_primary], $service->details($user)['profile_addresses']);
        $this->assertSame([$origin->ingress_instance_id], array_column($service->registrationEndpoints($user)['endpoints'], 'id'));
        $policy = new \ReflectionMethod(SmartDnsService::class, 'policy');
        $this->assertSame([], $policy->invoke($service, $origin)['access']);
        $service->activate($user->token, '21.22.23.24', $origin->id, $origin->ingress_instance_id);
        $access = $policy->invoke($service, $origin)['access'];
        $this->assertSame(['21.22.23.24'], array_column($access, 'ip'));
        $this->assertNull($access[0]['token_hash']);
        $online = app(\App\Services\AccountOnlineStatus::class);
        foreach ([$origin, $origin->ingress] as $host) {
            $grants = $policy->invoke($service, $host)['access'];
            $this->assertNotEmpty($grants[0]['activity_key']);
            \App\Services\SmartDnsPresence::receive($host, $grants,
                ['at' => time(), 'seen' => [$grants[0]['activity_key'] => time()]]);
            $this->assertSame([191 => 1], $online->counts([191]));
        }
        $this->assertSame(['users' => 1, 'ips' => 1], $online->summary('rep'));
        $this->get('/s/'.$user->token)->assertOk()->assertSee('DNS پشتیبان')->assertSee('به‌روزرسانی IP فعلی');
        $origin->update(['configuration' => array_replace($origin->configuration, ['upstream' => null])]);
        config(['smartdns.gaming.services' => [$origin->id]]);
        $this->assertStringContainsString('ثبت دستی', $service->details($user)['gaming_notice']);
        $this->proveAddress($user, '21.22.23.24', $origin->ingress);
        $this->assertNull($service->details($user)['gaming_notice']);
        $this->assertSame([], $online->counts([191]));
        DB::table('v2_user')->where('id', 191)->increment('expired_at', 86400);
        $renewed = DB::table('v2_user')->find(191);
        $this->assertStringContainsString('تمدید شده', $service->details($renewed)['gaming_notice']);
        $this->proveAddress($renewed, '21.22.23.24', $origin->ingress);
        $this->assertNull($service->details($renewed)['gaming_notice']);
    }

    public function test_tunneled_output_transfer_continues_when_the_previous_output_is_unreachable(): void
    {
        config(['queue.default' => 'database']);
        \Illuminate\Support\Facades\Schema::table('speedbox_smart_dns_instances',
            fn ($table) => $table->longText('recovery_certificate')->nullable());
        $controller = app(SmartDnsController::class);
        $iran = ManagedServer::create(['name' => 'Iran', 'host' => '193.151.150.51']);
        $destination = ManagedServer::create(['name' => 'New output', 'host' => '155.117.5.209']);
        $service = app(SmartDnsService::class);
        $body = [
            'name' => 'Transfer', 'managed_server_id' => $this->instance->managed_server_id,
            'dns_primary' => $this->instance->dns_primary, 'ingress_server_id' => $iran->id, 'doh_host' => $this->instance->doh_host,
            'ingress_dns_secondary' => '193.151.150.55',
        ];
        VpnOperation::where('instance_id', $this->instance->id)->update(['status' => 'succeeded']);
        $controller->save(Request::create('/', 'PUT', $body), $service, $this->instance->id);
        $origin = $this->instance->fresh();
        $oldRoute = $origin->configuration['managed_tunnel'];
        $ingress = $origin->ingress;
        $domain = $origin->doh_host;
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $certificate = openssl_csr_sign(openssl_csr_new(['commonName' => $domain], $key), null, $key, 1);
        openssl_x509_export($certificate, $pem);
        openssl_pkey_export($key, $private);
        $ingress->recovery_certificate = ['domain' => $domain, 'cert_content' => $pem, 'key_content' => $private];
        $ingress->save();
        $user = $this->account(192, time() + 3600);
        $finishOperations = static function (): void {
            \App\Models\TunnelOperation::where('status', 'queued')->update(['status' => 'succeeded']);
            DB::table('speedbox_tunnel_leases')->delete();
        };
        $finishOperations();
        VpnOperation::where('instance_id', $origin->id)->update(['status' => 'succeeded']);
        $response = $controller->save(Request::create('/', 'PUT', array_replace($body, [
            'managed_server_id' => $destination->id, 'dns_primary' => $destination->host,
        ])), $service, $origin->id);
        $this->assertSame(202, $response->getStatusCode());
        $operation = VpnOperation::where('instance_id', $origin->id)->latest('id')->firstOrFail();
        $route = $operation->transfer_context['settings']['configuration']['managed_tunnel'];
        $candidate = (clone $origin->fresh())->fill($operation->transfer_context['settings'])->unsetRelations();
        $this->assertSame($domain, $candidate->doh_host);
        $this->assertNotNull($candidate->ingress?->recovery_certificate);
        $this->assertNotNull(\App\Services\ManagedServiceCertificate::backup($candidate->ingress->recovery_certificate, $domain));
        $this->assertNotSame($oldRoute['id'], $route['id']);
        $this->assertSame((int) $body['managed_server_id'], (int) $origin->fresh()->managed_server_id);
        $finishOperations();
        $version = \App\Services\ManagedVpnHost::smartDnsVersion();
        $source = $origin->server;
        foreach ([$iran, $destination, $source] as $host) {
            $serverVersion = hash('sha256', (string) $host->updated_at);
            \Illuminate\Support\Facades\Cache::put("smartdns:helper:$host->id:$version:$serverVersion", true, 600);
        }
        $ssh = \Mockery::mock(\App\Services\SshExecutor::class);
        $this->app->instance(\App\Services\SshExecutor::class, $ssh);
        $calls = [];
        $ssh->shouldReceive('run')->times(4)->andReturnUsing(function ($server, $command, $timeout, $input) use (&$calls, $route, $iran, $source) {
            $data = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
            $calls[] = [$server->id, $data['action']];
            if ($server->id === $source->id) throw new \RuntimeException('Previous output unavailable', 1001);
            if ($server->id === $iran->id && $data['action'] === 'apply') {
                $this->assertSame($route['port'], $data['policy']['relay_upstream']['port']);
                $this->assertSame('193.151.150.55', $data['policy']['secondary_dns_address']);
            }
            return '{"ok":true}';
        });
        $this->assertTrue(app(\App\Services\ManagedVpnTransfer::class)->execute($operation));
        $this->assertSame([[$source->id, 'stop'], [$destination->id, 'apply'], [$iran->id, 'apply'], [$iran->id, 'check_relay']], $calls);
        $this->assertSame('succeeded', $operation->fresh()->status);
        $this->assertStringContainsString('مبدأ در دسترس نیست', $operation->fresh()->log);
        $origin->refresh();
        $this->assertSame((int) $destination->id, (int) $origin->managed_server_id);
        $this->assertSame($ingress->id, $origin->ingress_instance_id);
        $this->assertSame('193.151.150.55', $origin->configuration['ingress_dns_secondary']);
        $this->assertSame($origin->id, (int) DB::table('v2_user')->where('id', $user->id)->value('smart_dns_instance_id'));
    }

    public function test_delivery_has_no_ip_at_purchase_and_rotation_uses_request_ip(): void
    {
        $user = $this->account(111, time() + 3600);
        $service = app(SmartDnsService::class);
        $details = $service->details($user);
        $this->assertNull($details['ip']);
        $this->assertTrue($details['active']);
        $this->assertMatchesRegularExpression('~^https://doh.example.test/dns-query/[a-f0-9]{64}$~D', $details['doh']);
        $this->assertStringContainsString('ترافیک کل: <b>نامحدود</b>', BotAccountMessages::created($user, 'https://panel.example.test/share'));
        $this->get('/s/'.$user->token)->assertOk()->assertSee('ثبت IP فعلی')->assertDontSee('حجم مصرفی')
            ->assertSee('class="stat-box stat-box--full"', false)->assertDontSee('دستگاه‌های آنلاین')
            ->assertSeeInOrder(['ثبت IP فعلی', 'DNS اصلی']);
        $this->post('/s/'.$user->token.'/smart-dns/activate', ['ip' => '13.14.15.16'], ['X-Forwarded-For' => '20.21.22.23'])
            ->assertRedirect();
        $this->assertSame('20.21.22.23', $service->details($user)['ip']);
        $service->activate($user->token, '21.22.23.24');
        $this->assertSame('21.22.23.24', $service->details($user)['ip']);
        $this->assertSame($details['doh'], $service->details($user)['doh']);
        $this->assertSame(1, DB::table('speedbox_smart_dns_accounts')->count());
        $this->assertTrue(SubscriptionServiceType::available($user));
        $transaction = (object) ['meta' => '{"service_type":"smartdns","account_count":1}'];
        app(TransactionServiceSnapshot::class)->attach([$transaction]);
        $this->assertSame('smartdns', $transaction->service_type);
    }

    public function test_dns_proof_registers_the_dns_source_instead_of_the_web_source(): void
    {
        $user = $this->account(113, time() + 3600);
        $other = $this->account(114, time() + 3600);
        $service = app(SmartDnsService::class);
        $query = $service->registrationQuery($this->instance->id, $user->token);
        [$expires, $account, $signature] = explode('.', $query);
        $this->assertGreaterThan(time(), (int) $expires);
        $this->assertLessThanOrEqual(time() + 300, (int) $expires);
        $key = hash_hmac('sha256', 'smartdns-registration-v1:'.$this->instance->id, config('app.key'));
        $this->assertSame(substr(hash_hmac('sha256', "query:$expires:$account", $key), 0, 32), $signature);
        $makeProof = fn ($expiry, $ip) => "sbip1:$expiry:$ip:".hash_hmac('sha256', "proof:$expiry:$account:$ip", $key);
        $proof = $makeProof($expires, '21.22.23.24');

        $this->get('/s/'.$user->token)->assertOk()->assertSee('id="smart-dns-registration"', false)
            ->assertDontSee('تأیید از مسیر DNS')->assertDontSee('پاسخ TXT');
        $this->postJson('/s/'.$user->token.'/smart-dns/activate', ['dns_challenge' => true])
            ->assertOk()->assertJsonStructure(['url']);
        $this->assertNull($service->details($user)['ip']);
        $this->post('/s/'.$other->token.'/smart-dns/activate', ['dns_proof' => $proof])
            ->assertRedirect()->assertSessionHas('smart_dns_status', 'کد تأیید DNS متعلق به این اشتراک نیست یا معتبر نیست.');
        $this->assertNull($service->details($other)['ip']);

        $path = '/s/'.$user->token.'/smart-dns/activate';
        foreach ([
            str_replace('21.22.23.24', '23.24.25.26', $proof),
            $makeProof(time() - 1, '21.22.23.24'),
        ] as $invalid) {
            $this->post($path, ['dns_proof' => $invalid])
                ->assertRedirect()->assertSessionHas('smart_dns_status');
            $this->assertNull($service->details($user)['ip']);
        }

        $this->post($path, ['dns_proof' => '"'.$proof.'"'], ['X-Forwarded-For' => '20.21.22.23'])
            ->assertRedirect()->assertSessionHas('smart_dns_status', 'IP ثبت شد. اعمال تغییر روی سرور DNS ممکن است تا یک دقیقه طول بکشد.');
        $this->assertSame('21.22.23.24', $service->details($user)['ip']);
    }

    public function test_sensitive_grant_is_bound_to_proof_generation_and_entrance(): void
    {
        $user = $this->account(552, time() + 3600);
        $dns = app(SmartDnsService::class);
        $dns->activate($user->token, '21.22.23.24');
        $this->assertFalse($dns->details($user)['registration']['verified']);
        $this->assertNull($dns->proxyGrant($this->instance, $user->id));
        $this->assertNull($dns->diagnosticSelector($this->instance, $user->id, 'doh'));
        $proof = $this->proveAddress($user, '21.22.23.24');
        $this->assertTrue($dns->details($user)['registration']['verified']);
        $this->assertNotEmpty($dns->proxyGrant($this->instance, $user->id)['generation']);
        $dns->activate($user->token, '21.22.23.25');
        $this->assertNull($dns->proxyGrant($this->instance, $user->id));
        $this->postJson('/s/'.$user->token.'/smart-dns/activate', ['dns_proof' => $proof])->assertStatus(422);
        $this->proveAddress($user, '21.22.23.25');
        $prior = $this->instance->dns_primary;
        $this->instance->update(['dns_primary' => '9.9.9.9']);
        $this->instance->update(['dns_primary' => $prior]);
        $this->assertNull($dns->proxyGrant($this->instance, $user->id));
    }

    public function test_manual_registration_uses_the_entered_public_ip_and_returns_inline_json(): void
    {
        $user = $this->account(113, time() + 3600);
        $service = app(SmartDnsService::class);
        $path = '/s/'.$user->token.'/smart-dns/activate';
        $address = '21.22.23.24';
        $this->assertSame($address, SmartDnsService::publicIp('::ffff:'.$address));
        $this->assertNull(SmartDnsService::publicIp('::ffff:127.0.0.1'));

        $this->postJson($path, ['manual_ip' => '127.0.0.1'])
            ->assertUnprocessable()->assertJsonPath('message', 'یک IP عمومی معتبر وارد کنید.');
        $this->assertNull($service->details($user)['ip']);

        $this->postJson($path, ['manual_ip' => $address], ['X-Forwarded-For' => '20.21.22.23'])
            ->assertOk()->assertJsonPath('ip', $address)->assertJsonPath('ingress_ip', null)
            ->assertJsonPath('message', 'IP ثبت شد. اعمال تغییر روی سرور DNS ممکن است تا یک دقیقه طول بکشد.');
        $this->assertSame($address, $service->details($user)['ip']);

        $other = $this->account(114, time() + 3600);
        $this->postJson('/s/'.$other->token.'/smart-dns/activate', ['manual_ip' => $address])->assertConflict();
        $this->assertNull($service->details($other)['ip']);
        $this->assertSame($address, $service->details($user)['ip']);
    }

    public function test_two_ingresses_bind_one_network_and_drain_old_receipts_before_handoff(): void
    {
        $user = $this->account(115, time() + 3600);
        $service = app(SmartDnsService::class);
        $server = ManagedServer::create(['name' => 'Second DNS ingress', 'host' => '8.8.4.4']);
        $response = app(SmartDnsController::class)->save(Request::create('/', 'POST', [
            'name' => 'Second DNS', 'managed_server_id' => $server->id, 'doh_host' => 'secondary.example.test',
        ]), $service);
        $ingress = \App\Models\SmartDnsInstance::findOrFail($response->getData(true)['data']['id']);
        $ingress->update(['status' => 'ready', 'last_synced_at' => now()]);
        VpnOperation::where('service_type', 'smartdns')->where('instance_id', $this->instance->id)
            ->update(['status' => 'succeeded']);
        $linked = app(SmartDnsController::class)->save(Request::create('/', 'PUT', [
            'name' => $this->instance->name, 'managed_server_id' => $this->instance->managed_server_id,
            'dns_primary' => $this->instance->dns_primary, 'doh_host' => $this->instance->doh_host,
            'ingress_instance_id' => $ingress->id,
        ]), $service, $this->instance->id);
        $this->assertSame($ingress->id, $linked->getData(true)['data']['ingress_instance_id']);
        $this->instance->refresh()->update(['status' => 'ready', 'last_synced_at' => now()]);
        $path = '/s/'.$user->token.'/smart-dns/activate';
        $this->get('/s/'.$user->token)->assertOk()
            ->assertSee('ثبت IP فعلی')->assertDontSee('تأیید از مسیر DNS')->assertDontSee('پاسخ TXT');
        $this->postJson($path, ['dns_challenge' => true])->assertOk()
            ->assertJsonPath('endpoints.0.id', $this->instance->id)
            ->assertJsonPath('endpoints.1.id', $ingress->id);
        $proof = function (int $id, string $address) use ($service, $user): string {
            [$expires, $account] = explode('.', $service->registrationQuery($id, $user->token));
            $key = hash_hmac('sha256', 'smartdns-registration-v1:'.$id, config('app.key'));
            return "sbip1:$expires:$address:".hash_hmac('sha256', "proof:$expires:$account:$address", $key);
        };
        $this->post($path, [], ['X-Forwarded-For' => '20.21.22.23'])
            ->assertRedirect()->assertSessionHas('smart_dns_status', 'IP باید از مسیر Smart DNS تأیید شود.');
        $this->post($path, ['dns_proofs' => [
            $this->instance->id => $proof($this->instance->id, '21.22.23.25'),
            $ingress->id => ['invalid'],
        ]])->assertRedirect()->assertSessionHas('smart_dns_status');
        $this->assertNull($service->details($user)['ip']);
        $this->postJson($path, ['dns_proofs' => [
            $this->instance->id => $proof($this->instance->id, '21.22.23.25'),
            $ingress->id => $proof($ingress->id, '22.23.24.26'),
        ]])->assertUnprocessable();
        $this->assertNull($service->details($user)['ip']);
        $this->postJson($path, ['dns_proofs' => [
            $this->instance->id => $proof($this->instance->id, '21.22.23.25'),
            $ingress->id => $proof($ingress->id, '21.22.23.25'),
        ]])->assertOk();
        $this->assertSame('21.22.23.25', $service->details($user)['ip']);
        $this->assertSame('21.22.23.25', $service->details($user)['ingress_ip']);
        $this->assertSame('8.8.4.4', $service->details($user)['secondary']);
        $this->get('/s/'.$user->token)->assertOk()->assertSee('به‌روزرسانی IP فعلی');

        $this->instance->update(['last_synced_at' => now()->subMinutes(4)]);
        $this->postJson($path, ['dns_challenge' => true])->assertOk()
            ->assertJsonPath('endpoints.0.id', $ingress->id)->assertJsonPath('partial', true);
        $this->postJson($path, ['dns_proofs' => [$ingress->id => $proof($ingress->id, '23.24.25.27')], 'dns_partial' => '1'])
            ->assertOk()->assertJsonPath('message', 'IP در مسیر در دسترس ثبت شد. ثبت در مسیر دیگر کامل نشد.')
            ->assertJsonPath('ip', null)->assertJsonPath('ingress_ip', '23.24.25.27');
        $this->assertNull($service->details($user)['ip']);
        $this->assertSame('23.24.25.27', $service->details($user)['ingress_ip']);
        $botDetails = BotAccountMessages::information($user, 'https://example.test/share', 'یک ساعت', null);
        $this->assertStringContainsString('IP ثبت‌شده: <code>23.24.25.27</code>', $botDetails);
        $this->assertStringContainsString('«به‌روزرسانی IP فعلی»', $botDetails);
        $expired = (object) array_replace((array) $user, ['expired_at' => time() - 1]);
        $expiredDetails = BotAccountMessages::information($expired, 'https://example.test/share', 'منقضی شده', null);
        $this->assertStringNotContainsString('IP فعلی»', $expiredDetails);
        $this->assertStringContainsString('https://example.test/share', $expiredDetails);

        $policy = new \ReflectionMethod(SmartDnsService::class, 'policy');
        $this->assertSame([], $policy->invoke($service, $this->instance->fresh())['access']);
        $this->assertSame([], $policy->invoke($service, $ingress)['access']);
        $binding = \App\Services\SmartDnsNetworkBinding::class;
        $binding::acknowledge($this->instance, $binding::pending($this->instance));
        $this->assertSame([], $policy->invoke($service, $ingress)['access']);
        $binding::acknowledge($ingress, [$user->id => str_repeat('0', 32)]);
        $this->assertSame([], $policy->invoke($service, $ingress)['access']);
        $binding::acknowledge($ingress, $binding::pending($ingress));
        $this->assertSame(['23.24.25.27'], array_column($policy->invoke($service, $ingress)['access'], 'ip'));
    }

    public function test_shared_hostname_registers_on_ingress_and_provisions_an_authenticated_tunnel(): void
    {
        $service = app(SmartDnsService::class);
        $user = $this->account(116, time() + 3600);
        $server = ManagedServer::create(['name' => 'Second DNS ingress', 'host' => '8.8.4.4']);
        $admin = app(SmartDnsController::class);
        $created = $admin->save(Request::create('/', 'POST', [
            'name' => 'Second DNS', 'managed_server_id' => $server->id, 'doh_host' => $this->instance->doh_host,
        ]), $service);
        $ingress = SmartDnsInstance::findOrFail($created->getData(true)['data']['id']);
        $ingress->update(['status' => 'ready', 'last_synced_at' => now()]);
        VpnOperation::where('service_type', 'smartdns')->where('instance_id', $this->instance->id)
            ->update(['status' => 'succeeded']);
        $input = ['name' => $this->instance->name, 'managed_server_id' => $this->instance->managed_server_id,
            'dns_primary' => $this->instance->dns_primary, 'doh_host' => $this->instance->doh_host,
            'ingress_instance_id' => $ingress->id];
        $linked = $admin->save(Request::create('/', 'PUT', $input + [
            'configuration' => ['relay_address' => '127.0.0.1', 'relay_port' => 54853],
        ]), $service, $this->instance->id);
        $this->assertSame(200, $linked->getStatusCode());
        $origin = $this->instance->refresh();
        $origin->update(['status' => 'ready', 'last_synced_at' => now()]);

        $path = '/s/'.$user->token.'/smart-dns/activate';
        $this->postJson($path, ['dns_challenge' => true])->assertOk()->assertJsonCount(1, 'endpoints')
            ->assertJsonPath('endpoints.0.id', $ingress->id)->assertJsonPath('partial', false);
        [$expires, $account] = explode('.', $service->registrationQuery($ingress->id, $user->token));
        $key = hash_hmac('sha256', 'smartdns-registration-v1:'.$ingress->id, config('app.key'));
        $ip = '21.22.23.24';
        $proof = "sbip1:$expires:$ip:".hash_hmac('sha256', "proof:$expires:$account:$ip", $key);
        $this->post($path, ['dns_proofs' => [$ingress->id => $proof]])->assertRedirect();
        $details = $service->details($user);
        $this->assertSame('8.8.4.4', $details['primary']);
        $this->assertNull($details['secondary']);
        $this->assertSame($ip, $details['ip']);
        $ip = '21.22.23.25';
        $this->postJson($path, ['manual_ip' => $ip])->assertOk()->assertJsonPath('ip', $ip);

        $policy = new \ReflectionMethod(SmartDnsService::class, 'policy');
        $originPolicy = $policy->invoke($service, $origin);
        $edgePolicy = $policy->invoke($service, $ingress);
        $upstream = $edgePolicy['relay_upstream'];
        $this->assertSame('127.0.0.1', $upstream['address']);
        $this->assertSame(54853, $upstream['port']);
        $this->assertSame($origin->doh_host, $upstream['hostname']);
        $this->assertSame(hash('sha256', $upstream['token']), $originPolicy['relay_token_hash']);
        $this->assertSame([$ip], array_column($edgePolicy['access'], 'ip'));
        $this->assertSame([], array_filter(array_column($originPolicy['access'], 'ip')));
        $this->assertArrayNotHasKey('relay_token_hash', $edgePolicy);
    }

    public function test_expired_accounts_cannot_activate_and_retirement_preserves_them(): void
    {
        $user = $this->account(112, time() + 3600);
        $service = app(SmartDnsService::class);
        $service->activate($user->token, '21.22.23.25');
        DB::table('v2_user')->where('id', $user->id)->update(['expired_at' => time() - 1]);
        try {
            $service->activate($user->token, '22.23.24.25');
            $this->fail('Expired account was allowed to activate DNS.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        app(VpnServiceRetirement::class)->retire('smartdns', $this->instance->id);
        $this->assertDatabaseHas('v2_user', ['id' => $user->id, 'smart_dns_instance_id' => null, 'token' => $user->token]);
        $this->assertDatabaseMissing('speedbox_smart_dns_accounts', ['user_id' => $user->id]);
        $this->assertDatabaseHas('panel_plan', ['v2_plan_id' => 20, 'enable' => 0]);
    }

    public function test_existing_ingress_certificate_reuse_is_preserved_and_new_selection_is_rejected(): void
    {
        \Illuminate\Support\Facades\Schema::table('speedbox_smart_dns_instances',
            fn ($table) => $table->longText('recovery_certificate')->nullable());
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $domain = $this->instance->doh_host;
        $csr = openssl_csr_new(['commonName' => $domain], $key);
        $cert = openssl_csr_sign($csr, null, $key, 1);
        $this->assertTrue(openssl_x509_export($cert, $pem));
        $this->assertTrue(openssl_pkey_export($key, $private));
        $material = ['cert_content' => $pem, 'key_content' => $private];
        $this->instance->recovery_certificate = ['domain' => $domain] + $material;
        $this->instance->save();
        $this->assertTrue($this->instance->certificate['reusable']);

        $edge = ManagedServer::create(['name' => 'Second DNS ingress', 'host' => '8.8.4.4']);
        $data = ['name' => 'Second DNS', 'managed_server_id' => $edge->id, 'doh_host' => $domain,
            'certificate' => ['mode' => 'reuse_smartdns', 'reuse_source_id' => $this->instance->id]];
        $admin = app(SmartDnsController::class);
        $service = app(SmartDnsService::class);
        try {
            $admin->save(Request::create('/', 'POST', $data), $service);
            $this->fail('A new certificate reuse selection was accepted.');
        } catch (HttpException $error) {
            $this->assertSame(422, $error->getStatusCode());
        }
        $legacy = SmartDnsInstance::create([
            'owner_id' => (string) Str::uuid(), 'name' => $data['name'], 'managed_server_id' => $edge->id,
            'dns_primary' => '8.8.4.4', 'doh_host' => $domain, 'enabled' => false,
            'certificate_config' => $data['certificate'], 'configuration' => [],
        ]);
        unset($data['certificate']);
        $saved = $admin->save(Request::create('/', 'PUT', $data), $service, $legacy->id)->getData(true)['data'];
        $this->assertSame($this->instance->id, $saved['certificate']['reuse_source_id']);
        $this->assertFalse($saved['certificate']['reusable']);
        $this->assertArrayNotHasKey('recovery_certificate', $saved);
        $this->assertArrayNotHasKey('certificate_config', $saved);
        $method = new \ReflectionMethod(SmartDnsService::class, 'certificateMaterial');
        $this->assertSame($material, $method->invoke($service, SmartDnsInstance::findOrFail($saved['id']), false));
    }

    public function test_form_edits_remove_old_domain_rules_and_preserve_the_existing_certificate(): void
    {
        VpnOperation::where('service_type', 'smartdns')->where('instance_id', $this->instance->id)
            ->update(['status' => 'succeeded']);
        $rule = ['name' => 'Video', 'domain' => 'video.example.test', 'address' => '9.9.9.9'];
        $this->instance->update(['enabled' => false, 'configuration' => [
            'upstream' => '1.1.1.1', 'upstream_port' => 53, 'domains' => [$rule],
        ], 'certificate_config' => ['mode' => 'http', 'http_port' => 80]]);

        $response = app(SmartDnsController::class)->save(Request::create('/', 'PUT', [
            'name' => 'Smart DNS edited', 'managed_server_id' => $this->instance->managed_server_id,
            'dns_primary' => '8.8.4.4', 'doh_host' => $this->instance->doh_host,
            'configuration' => ['upstream' => '1.1.1.1', 'upstream_port' => 53],
        ]), app(SmartDnsService::class), $this->instance->id);

        $saved = $response->getData(true)['data'];
        $this->assertSame('8.8.4.4', $saved['dns_primary']);
        $this->assertSame([], $saved['configuration']['domains']);
        $this->assertSame('http', $saved['certificate']['mode']);
    }

    public function test_existing_certificate_prefers_installed_issuer_and_publishes_its_acknowledged_chain(): void
    {
        \Illuminate\Support\Facades\Schema::table('speedbox_smart_dns_instances',
            fn ($table) => $table->longText('recovery_certificate')->nullable());
        $entry = $this->instance;
        $domain = $entry->doh_host;
        $pair = function (int $serial) use ($domain) {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            $request = openssl_csr_new(['commonName' => $domain], $key);
            openssl_x509_export(openssl_csr_sign($request, null, $key, 2, [], $serial), $cert);
            openssl_pkey_export($key, $private);
            return ['cert_content' => $cert, 'key_content' => $private];
        };
        $old = $pair(101);
        $fresh = $pair(102);
        $entry->certificate_config = ['mode' => 'existing'];
        $entry->recovery_certificate = ['domain' => $domain] + $old;
        $entry->save();
        $server = $entry->server;
        $helper = \App\Services\ManagedVpnHost::smartDnsVersion();
        \Illuminate\Support\Facades\Cache::put("smartdns:helper:$server->id:$helper:".hash('sha256', (string) $server->updated_at), true, 600);
        $ssh = \Mockery::mock(\App\Services\SshExecutor::class);
        $ssh->shouldReceive('run')->once()->andReturnUsing(function ($server, $cmd, $timeout, $input) use ($old, $fresh) {
            $policy = json_decode($input, true, flags: JSON_THROW_ON_ERROR)['policy'];
            $this->assertArrayNotHasKey('certificate', $policy);
            $this->assertSame($old['cert_content'], $policy['certificate_fallback']['cert_content']);
            return json_encode(['ok' => true, 'certificate' => $fresh], JSON_THROW_ON_ERROR);
        });
        $this->app->instance(\App\Services\SshExecutor::class, $ssh);
        $service = app(SmartDnsService::class);
        $service->applyHost($entry);
        $entry->refresh();
        $this->assertSame('102', openssl_x509_parse($entry->recovery_certificate['cert_content'])['serialNumber']);
        $output = new SmartDnsInstance(['doh_host' => $domain, 'configuration' => ['managed_tunnel' => ['id' => 1]],
            'recovery_certificate' => ['domain' => $domain] + $old]);
        $output->setRelation('ingress', $entry);
        $material = (new \ReflectionMethod($service, 'certificateMaterial'))->invoke($service, $output, false);
        $this->assertSame($fresh, $material);
    }

    public function test_unreachable_retirement_is_durable_and_the_scheduler_retries_direct_services(): void
    {
        $entry = $this->instance;
        $owner = $entry->owner_id;
        $server = $entry->server;
        $helper = \App\Services\ManagedVpnHost::smartDnsVersion();
        \Illuminate\Support\Facades\Cache::put("smartdns:helper:$server->id:$helper:".hash('sha256', (string) $server->updated_at), true, 600);
        $ssh = \Mockery::mock(\App\Services\SshExecutor::class);
        $online = false;
        $calls = 0;
        $ssh->shouldReceive('run')->andReturnUsing(function ($server, $cmd, $timeout, $input) use (&$online, &$calls, $owner) {
            $req = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(['action' => 'remove', 'policy' => ['owner' => $owner]], $req);
            $calls++;
            if (!$online) throw new \RuntimeException('fixture offline', 1001);
            return '{"ok":true}';
        });
        $this->app->instance(\App\Services\SshExecutor::class, $ssh);
        $service = app(SmartDnsService::class);
        VpnOperation::where('instance_id', $entry->id)->update(['status' => 'succeeded']);
        $service->queue($entry, 'delete');
        $operation = VpnOperation::where('action', 'delete')->latest('id')->firstOrFail();
        $service->synchronize($entry->id);
        $this->assertNull($entry->fresh());
        $this->assertSame('succeeded', $operation->refresh()->status);
        $pending = DB::table('speedbox_vpn_cleanup');
        $this->assertSame(1, $pending->count());
        $this->assertStringNotContainsString($entry->owner_id, (clone $pending)->value('payload'));
        Queue::fake();
        $pending->update(['due_at' => time()-1]);
        \App\Services\VpnCleanup::dispatchDue();
        \App\Services\VpnCleanup::dispatchDue();
        Queue::assertPushed(\App\Jobs\CleanupVpn::class, 1);
        $job = new \App\Jobs\CleanupVpn((clone $pending)->value('id'));
        $job->handle();
        $this->assertSame(1, (clone $pending)->value('attempts'));
        $this->assertGreaterThan(time(), (clone $pending)->value('due_at'));
        $online = true;
        $job->handle();
        $job->handle();
        $this->assertSame(0, $pending->count());
        $this->assertSame(3, $calls);
        $this->assertNull($entry->fresh());
        $this->assertSame('succeeded', $operation->fresh()->status);
    }

    public function test_retirement_keeps_each_host_acknowledgement_while_the_other_host_is_offline(): void
    {
        $exit = $this->instance;
        $edgeServer = ManagedServer::create(['name' => 'Retiring entry', 'host' => 'entry.example.test']);
        $edge = $exit->replicate()->fill(['managed_server_id' => $edgeServer->id, 'owner_id' => (string) Str::uuid()]);
        $edge->save();
        $exit->update(['ingress_instance_id' => $edge->id, 'configuration' => $exit->configuration +
            ['managed_tunnel' => ['owned' => false, 'id' => 91],
                'retiring_tunnels' => [['owned' => false, 'id' => 92, 'wait_for_repair' => true]]]]);
        $helper = \App\Services\ManagedVpnHost::smartDnsVersion();
        foreach ([$exit->server, $edgeServer] as $server) {
            \Illuminate\Support\Facades\Cache::put("smartdns:helper:$server->id:$helper:".hash('sha256', (string) $server->updated_at), true, 600);
        }
        $online = false;
        $attempts = [];
        $ssh = \Mockery::mock(\App\Services\SshExecutor::class);
        $ssh->shouldReceive('run')->andReturnUsing(function ($server, $cmd, $timeout, $input) use ($exit, $edge, &$online, &$attempts) {
            $target = $server->id === $exit->managed_server_id ? $exit : $edge;
            $this->assertSame(['action' => 'remove', 'policy' => ['owner' => $target->owner_id]], json_decode($input, true));
            $attempts[] = $target->id;
            if ($target->is($exit) && !$online) throw new \RuntimeException('fixture offline', 1001);
            return '{"ok":true}';
        });
        $this->app->instance(\App\Services\SshExecutor::class, $ssh);
        $service = app(SmartDnsService::class);
        VpnOperation::where('instance_id', $exit->id)->update(['status' => 'succeeded']);
        $service->queue($exit, 'delete');
        $operation = VpnOperation::where('action', 'delete')->latest('id')->firstOrFail();
        $service->synchronize($exit->id);
        $this->assertSame([$exit->id, $edge->id], $attempts);
        $this->assertNull($exit->fresh());
        $this->assertNull($edge->fresh());
        $this->assertSame(1, DB::table('speedbox_vpn_cleanup')->count());
        $online = true;
        \App\Services\VpnCleanup::retry(DB::table('speedbox_vpn_cleanup')->value('id'));
        $this->assertSame(0, DB::table('speedbox_vpn_cleanup')->count());
        $this->assertSame([$exit->id, $edge->id, $exit->id], $attempts);
        $this->assertSame('succeeded', $operation->refresh()->status);
    }

    public function test_former_host_cleanup_retries_and_never_removes_a_reassigned_host(): void
    {
        $active = $this->instance;
        $old = ManagedServer::create(['name' => 'Previous DNS', 'host' => 'former.example.test']);
        $record = ['owner' => $active->owner_id];
        $active->update(['configuration' => $active->configuration + ['retiring_hosts' => [$old->id => $record]]]);
        $helper = \App\Services\ManagedVpnHost::smartDnsVersion();
        \Illuminate\Support\Facades\Cache::put("smartdns:helper:$old->id:$helper:".hash('sha256', (string) $old->updated_at), true, 600);
        $ssh = \Mockery::mock(\App\Services\SshExecutor::class);
        $ssh->shouldReceive('withinBudget')->andReturnUsing(fn ($budget, $work) => $work());
        $online = false;
        $ssh->shouldReceive('run')->twice()->andReturnUsing(function ($server, $cmd, $timeout, $input) use ($old, $record, &$online) {
            $this->assertSame($old->id, $server->id);
            $this->assertSame(['action' => 'remove', 'policy' => $record], json_decode($input, true, flags: JSON_THROW_ON_ERROR));
            if (!$online) throw new \RuntimeException('fixture offline', 1001);
            return '{"ok":true}';
        });
        $this->app->instance(\App\Services\SshExecutor::class, $ssh);
        $service = app(SmartDnsService::class);
        $clean = new \ReflectionMethod($service, 'cleanupFormerHost');
        $clean->invoke($service, $active);
        $pending = $active->configuration['retiring_hosts'][$old->id];
        $this->assertSame('ssh_connection_failed', $pending['error']);
        $this->assertGreaterThan(time(), $pending['retry_at']);
        $clean->invoke($service, $active);
        $online = true;
        $config = $active->configuration;
        $config['retiring_hosts'][$old->id] = $record;
        $active->update(['configuration' => $config]);
        $clean->invoke($service, $active);
        $this->assertArrayNotHasKey('retiring_hosts', $active->configuration);
        $active->update(['configuration' => $active->configuration + ['retiring_hosts' => [$active->managed_server_id => $record]]]);
        $clean->invoke($service, $active);
        $this->assertArrayNotHasKey('retiring_hosts', $active->configuration);
    }

    public function test_renewal_sweep_reports_deferred_hosts_then_processes_them_first(): void
    {
        $first = $this->instance;
        $first->update(['enabled' => true, 'status' => 'ready', 'lease_attempt_at' => null, 'lease_ack_at' => time() - 120]);
        $server = ManagedServer::create(['name' => 'renewal test', 'host' => 'other.example.test']);
        $second = $first->replicate()->fill(['owner_id' => (string) Str::uuid(), 'managed_server_id' => $server->id]);
        $second->save();
        $ids = [$first->id, $second->id];
        $cmd = app(\App\Console\Commands\RefreshSmartDnsIngressAccess::class);
        $run = new \ReflectionMethod($cmd, 'sweep');
        $make = fn ($code) => new \Symfony\Component\Process\Process([PHP_BINARY, '-r', $code], timeout: 2);
        $result = $run->invoke($cmd, $ids, 1, .1, function ($id) use ($make) {
            SmartDnsInstance::whereKey($id)->update(['lease_attempt_at' => time(), 'lease_ack_at' => time(), 'lease_error' => null]);
            return $make('usleep(220000);');
        });
        $this->assertSame(1, $result);
        $report = \Illuminate\Support\Facades\Cache::get('smartdns:lease-sweep');
        $this->assertSame([2, 1, 1, 0], [$report['eligible'], $report['launched'], $report['deferred'], $report['failed']]);
        $this->assertSame('renewal_deferred', $second->fresh()->lease_error);
        $this->assertSame($second->id, app(SmartDnsService::class)->leaseHosts()->first()->id);
        $this->assertSame(1, $run->invoke($cmd, [$second->id], 1, 1, fn () => $make('exit(3);')));
        $this->assertSame('renewal_worker_failed', $second->fresh()->lease_error);
        $this->assertSame(0, $run->invoke($cmd, [$second->id], 1, 1, function ($id) use ($make) {
            SmartDnsInstance::whereKey($id)->update(['lease_error' => null, 'lease_ack_at' => time()]);
            return $make('exit(0);');
        }));
        $this->assertNull($second->fresh()->lease_error);
    }

    public function test_direct_transfer_stops_a_reachable_origin_and_preserves_the_account(): void
    {
        $user = $this->account(117, time() + 3600);
        $service = app(SmartDnsService::class);
        $service->activate($user->token, '21.22.23.24');
        $this->instance->update(['doh_host' => null]);
        VpnOperation::where('service_type', 'smartdns')->where('instance_id', $this->instance->id)->update(['status' => 'succeeded']);
        $target = ManagedServer::create(['name' => 'Replacement', 'host' => '8.8.4.4']);

        $response = app(SmartDnsController::class)->save(Request::create('/', 'PUT', [
            'name' => 'Moved DNS', 'managed_server_id' => $target->id,
        ]), $service, $this->instance->id);
        $this->assertSame(202, $response->getStatusCode());
        $operation = VpnOperation::where('action', 'transfer')->firstOrFail();
        $this->assertNotEquals($target->id, $this->instance->fresh()->managed_server_id);

        $source = $this->instance->server;
        $version = \App\Services\ManagedVpnHost::smartDnsVersion();
        $serverVersion = hash('sha256', (string) $source->updated_at);
        \Illuminate\Support\Facades\Cache::put("smartdns:helper:$source->id:$version:$serverVersion", true, 600);
        $stopped = false;
        $ssh = \Mockery::mock(\App\Services\SshExecutor::class);
        $ssh->shouldReceive('upload')->times(12);
        $ssh->shouldReceive('run')->andReturnUsing(function ($server, $command, $timeout, $input = null) use ($target, $source, &$stopped) {
            if ($server->id === $source->id) {
                $this->assertSame('stop', json_decode($input, true, flags: JSON_THROW_ON_ERROR)['action']);
                $stopped = true;
                return '{"ok":true}';
            }
            $this->assertSame($target->id, $server->id);
            if (str_starts_with($command, 'mktemp')) return '/tmp/speedbox-vpnhost.fixture';
            if ($input === null) return '';
            $request = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('apply', $request['action']);
            $this->assertSame('21.22.23.24', $request['policy']['access'][0]['ip']);
            return '{"ok":true}';
        });
        app()->instance(\App\Services\SshExecutor::class, $ssh);
        $this->assertTrue(app(\App\Services\ManagedVpnTransfer::class)->execute($operation));
        $this->assertTrue($stopped);
        $this->assertSame($this->instance->owner_id, $this->instance->fresh()->configuration['retiring_hosts'][$source->id]['owner']);
        $this->assertSame('succeeded', $operation->fresh()->status);
        $this->assertSame($target->id, $this->instance->fresh()->managed_server_id);
        $this->assertSame('21.22.23.24', $service->details($user)['ip']);
    }

    public function test_automatic_dns_addresses_and_doh_settings_are_saved(): void
    {
        $entry = ManagedServer::create(['name' => 'Smart DNS ingress', 'host' => '8.8.4.4']);
        $exit = ManagedServer::create(['name' => 'Service exit', 'host' => '9.9.9.9']);
        $tunnel = ServerTunnel::create([
            'name' => 'DNS destination', 'remote_name' => 'sb-dns-test', 'foreign_server_id' => $exit->id,
            'iran_server_id' => $entry->id, 'engine' => 'backpack', 'kind' => 'reverse', 'transport' => 'wss',
            'orientation' => 'normal', 'subnet' => 15, 'secret' => 'test-secret', 'status' => 'connected',
            'settings' => ['public_host' => $entry->host, 'enabled' => true],
        ]);
        $response = app(SmartDnsController::class)->save(Request::create('/', 'POST', [
            'name' => 'Smart DNS automatic setup', 'managed_server_id' => $entry->id, 'doh_host' => 'dns.example.test',
            'certificate' => ['mode' => 'http', 'email' => 'ops@example.test'],
            'configuration' => ['upstream' => '10.91.1.2', 'domains' => [['name' => 'Video', 'domain' => 'video.example.test', 'tunnel_id' => $tunnel->id]]],
        ]), app(SmartDnsService::class));
        $data = $response->getData(true)['data'];
        $this->assertSame($entry->host, $data['dns_primary']);
        $this->assertNull($data['dns_secondary']);
        $this->assertSame('10.91.1.2', $data['configuration']['upstream']);
        $this->assertSame(53, $data['configuration']['upstream_port']);
        $this->assertSame(443, $data['doh_port']);
        $this->assertSame([], $data['configuration']['domains']);
        $this->assertSame('http', $data['certificate']['mode']);
        $this->assertArrayNotHasKey('certificate_config', $data);
    }

    public function test_dns_renewal_requests_fresh_gaming_proof_and_separates_subscription_from_sync_health(): void
    {
        (require database_path('migrations/2026_06_18_000002_add_partner_access_to_tariff_groups.php'))->up();
        $dns = app(SmartDnsService::class);
        $host = $this->instance;
        $host->update(['configuration' => ['upstream' => null, 'upstream_port' => 53]]);
        config(['smartdns.gaming.services' => [$host->id]]);
        $user = $this->account(996, time() + 3600);
        $this->proveAddress($user, '21.22.23.24');
        $this->assertNull($dns->details($user)['gaming_notice']);
        $res = app(\App\Services\PanelAccountActionService::class)
            ->renewAccountForPanelUser(DB::table('panel_users')->find(1), $user->email, '1m', 1);
        $this->assertTrue($res['ok']);
        $renewed = DB::table('v2_user')->find($user->id);
        $this->assertGreaterThan($user->expired_at, $renewed->expired_at);
        $details = $dns->details($renewed);
        $this->assertSame($user->expired_at, $details['registration']['proof_expires']);
        $this->assertStringContainsString('اشتراک تمدید شده', $details['gaming_notice']);
        $this->get('/s/'.$user->token)->assertOk()->assertSee('اشتراک تمدید شده');
        DB::table('speedbox_smart_dns_accounts')->where('user_id', $user->id)->update(['proof_expires' => time() - 1]);
        $this->assertTrue($dns->details($renewed)['active']);
        $this->assertStringContainsString('تمام شده', $dns->details($renewed)['gaming_notice']);
        $this->assertNull($dns->proxyGrant($host, $user->id));
        $this->proveAddress($renewed, '21.22.23.24');
        $this->assertNotNull($dns->proxyGrant($host, $user->id));
        $this->assertNull($dns->details($renewed)['gaming_notice']);
        $host->update(['last_synced_at' => now()->subSeconds(200), 'lease_ack_at' => time(),
            'lease_deadline' => time()+180, 'ordinary_lease_deadline' => time()+3600]);
        $details = $dns->details($renewed);
        $this->assertFalse($details['active']);
        $this->assertNull($details['doh']);
        $this->assertFalse($details['registration_available']);
        $this->get('/s/'.$user->token)->assertViewHas('status', 'active')->assertSee('به‌روز نیست');
        DB::table('v2_user')->where('id', $user->id)->update(['banned' => 1]);
        $this->get('/s/'.$user->token)->assertViewHas('status', 'inactive')->assertDontSee('اشتراک اعتبار دارد');
    }

    public function test_periodic_ticks_coalesce_but_manual_sync_is_independent(): void
    {
        Queue::fake();
        $dns = app(SmartDnsService::class);
        for ($tick = 0; $tick < 5; $tick++) $dns->tick();
        Queue::assertPushed(\App\Jobs\PeriodicSmartDnsSync::class, 1);
        \App\Jobs\SyncSmartDns::dispatch($this->instance->id);
        Queue::assertPushed(\App\Jobs\SyncSmartDns::class, 1);
        $job = Queue::pushed(\App\Jobs\PeriodicSmartDnsSync::class)->first();
        (new \Illuminate\Bus\UniqueLock(app('cache')->store()))->release($job);
        $dns->tick();
        Queue::assertPushed(\App\Jobs\PeriodicSmartDnsSync::class, 2);
    }

    public function test_presence_is_scoped_to_the_latest_grant_and_partner_without_traffic_billing(): void
    {
        $user = $this->account(997, time()+3600);
        $dns = app(SmartDnsService::class);
        $host = $this->instance;
        $dns->activate($user->token, '21.22.23.24');
        $lease = (new \ReflectionMethod($dns, 'accessLease'))->invoke($dns, $host);
        $grants = $lease['access'];
        $key = $grants[0]['activity_key'];
        $this->assertArrayNotHasKey('generation', $grants[0]);
        $online = app(\App\Services\AccountOnlineStatus::class);
        $this->assertNull($online->onlineRows(collect([$user]))[0]['online_count']);
        $now = time();
        $receive = fn ($at, $seen) => \App\Services\SmartDnsPresence::receive($host, $grants, compact('at', 'seen'));
        $receive($now - 5, [$key => $now - 180]);
        $this->assertSame(0, $online->onlineRows(collect([$user]))[0]['online_count']);
        $this->assertSame($now - 180, (int) DB::table('v2_user')->find(997)->t);
        $receive($now - 4, [$key => $now - 12, 'invalid' => $now]);
        $receive($now - 5, []);
        $receive($now + 20, []);
        $this->assertSame(1, $online->onlineRows(collect([$user]))[0]['online_count']);
        $this->assertSame(['users' => 1, 'ips' => 1], $online->summary('rep'));
        $this->assertSame(['users' => 0, 'ips' => 0], $online->summary('other'));
        $this->assertSame([997], $online->presenceIndex('rep')['online']);
        $this->assertSame([], $online->presenceIndex('other')['online']);
        $this->assertSame([997 => 1], $online->counts([997]));
        $this->assertSame([], $online->counts([998]));
        $this->assertSame($now - 12, (int) DB::table('v2_user')->find(997)->t);
        $receive($now - 3, []);
        $request = Request::create('/', 'POST', ['ids' => [997]]);
        $request->setUserResolver(fn () => (object) ['role' => 2, 'code' => 'rep']);
        $partner = app(\App\Http\Controllers\Api\PartnerAccountReadController::class)->online($request, $online);
        $admin = app(\App\Http\Controllers\Api\Admin\AccountOperationsController::class)->online($request);
        foreach ([$partner, $admin] as $response) {
            $row = $response->getData(true)['data'][0];
            $this->assertSame($now - 12, $row['t']);
            $this->assertSame(0, $row['online_count']);
            $this->assertArrayNotHasKey('usage_bytes', $row);
        }
        $this->assertSame([], $online->counts([997]));
        $receive($now - 2, [$key => $now - 3]);
        DB::table('v2_user')->where('id', 997)->update(['banned' => 1]);
        $this->assertSame([], $online->counts([997]));
        DB::table('v2_user')->where('id', 997)->update(['banned' => 0, 'expired_at' => $now - 1]);
        $this->assertSame([], $online->counts([997]));
        DB::table('v2_user')->where('id', 997)->update(['expired_at' => $now + 600]);
        $this->assertSame([997 => 1], $online->counts([997]));
        $this->proveAddress($user, '21.22.23.24');
        $receive($now, [$key => $now]);
        $this->assertSame($now - 3, (int) DB::table('v2_user')->find(997)->t);
        $this->assertSame([], $online->counts([997]));
        $this->assertEquals(0, DB::table('v2_user')->where('id', 997)->value(DB::raw('u + d')));
    }

    public function test_large_presence_report_includes_last_registered_users_and_ignores_unknown_tags(): void
    {
        $host = $this->instance;
        $now = time();
        $ids = range(10001, 15000);
        $fixture = (array) $this->account(10000, $now + 3600);
        foreach (array_chunk($ids, 20) as $chunk) {
            $users = $accounts = [];
            foreach ($chunk as $id) {
                $users[] = ['id' => $id, 'email' => "$id@rep.com", 'uuid' => (string) Str::uuid(),
                    'token' => str_pad(dechex($id), 32, '0', STR_PAD_LEFT)] + $fixture;
                $accounts[] = ['user_id' => $id, 'instance_id' => $host->id, 'source_ip' => long2ip(ip2long('21.22.0.0') + $id)];
            }
            DB::table('v2_user')->insert($users);
            DB::table('speedbox_smart_dns_accounts')->insert($accounts);
        }
        $dns = app(SmartDnsService::class);
        $grants = (new \ReflectionMethod($dns, 'accessLease'))->invoke($dns, $host)['access'];
        $this->assertCount(5000, array_column($grants, 'activity_key'));
        $seen = array_fill_keys(array_column($grants, 'activity_key'), $now - 1);
        $seen[str_repeat('f', 24)] = $now;
        \App\Services\SmartDnsPresence::receive($host, $grants, ['at' => $now, 'seen' => $seen]);
        $this->assertCount(5000, \App\Services\SmartDnsPresence::counts($ids, null));
        $this->assertSame(5000, DB::table('v2_user')->where('t', $now - 1)->whereBetween('id', [10001, 15000])->count());
        $this->assertSame(0, (int) DB::table('v2_user')->find(10000)->t);
    }

    public function test_presence_batches_only_newer_verified_dns_timestamps(): void
    {
        $dns = app(SmartDnsService::class);
        $host = $this->instance;
        $now = time();
        foreach ([901, 902, 903, 904, 905] as $id) {
            $user = $this->account($id, $now + 3600);
            $dns->activate($user->token, '21.22.23.'.($id - 900));
        }
        $grants = (new \ReflectionMethod($dns, 'accessLease'))->invoke($dns, $host)['access'];
        $seen = [];
        foreach ($grants as $grant) $seen[$grant['activity_key']] = $now - ($grant['subject'] - 880);
        DB::table('v2_user')->where('id', 903)->update(['banned' => 1]);
        DB::table('v2_user')->where('id', 904)->update(['expired_at' => $now - 1]);
        DB::table('v2_user')->where('id', 905)->update(['t' => $now - 1]);
        DB::enableQueryLog();
        DB::flushQueryLog();
        foreach ([$now - 8, $now - 7, $now - 9] as $at) {
            \App\Services\SmartDnsPresence::receive($host, $grants, compact('at', 'seen'));
        }
        $writes = array_filter(DB::getQueryLog(), fn ($log) => str_starts_with(strtolower($log['query']), 'update'));
        DB::disableQueryLog();
        $this->assertCount(1, $writes);
        $this->assertSame([$now - 21, $now - 22, 0, 0, $now - 1],
            DB::table('v2_user')->whereBetween('id', [901, 905])->orderBy('id')->pluck('t')->map(fn ($t) => (int) $t)->all());
    }

    public function test_interrupted_presence_refresh_is_bounded_and_never_grants_access(): void
    {
        $dns = app(SmartDnsService::class);
        $online = app(\App\Services\AccountOnlineStatus::class);
        $user = $this->account(998, time()+600);
        $dns->activate($user->token, '21.22.23.24');
        $host = $this->instance;
        $lease = (new \ReflectionMethod($dns, 'accessLease'))->invoke($dns, $host);
        $tag = $lease['access'][0]['activity_key'];
        $key = (new \ReflectionMethod(\App\Services\SmartDnsPresence::class, 'cacheKey'))->invoke(null, $host);
        $now = time();
        $sample = fn ($at, $seen) => app('cache')->put($key, ['at' => $now - $at, 'seen' => [$tag => $now - $seen]], 120);
        $sample(5, 55);
        $this->assertSame([998 => 1], $online->counts([998]));
        $sample(5, 60);
        $this->assertSame([], $online->counts([998]));
        $sample(75, 90);
        $this->assertSame([], $online->counts([998]));
        $sample(72, 78);
        $this->assertSame([998 => 1], $online->counts([998]));
        $this->assertNull($dns->proxyGrant($host, 998));
        $sample(90, 92);
        $this->assertNull($online->onlineRows(collect([$user]))[0]['online_count']);
        $this->assertSame([998], $online->presenceIndex('rep')['unknown']);
        $this->assertSame([], $online->presenceIndex('other')['unknown']);
        config(['smartdns.presence' => false]);
        $off = (new \ReflectionMethod($dns, 'accessLease'))->invoke($dns, $host);
        $this->assertArrayNotHasKey('activity_key', $off['access'][0]);
        $this->assertSame('21.22.23.24', $off['access'][0]['ip']);
    }
}

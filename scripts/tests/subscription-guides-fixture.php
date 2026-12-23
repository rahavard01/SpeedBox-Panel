<?php

// An isolated HTTP and Blade fixture for subscription-guide.test.mjs.
$root = dirname(__DIR__, 2);
$temporary = sys_get_temp_dir().'/speedbox-subscription-guide-'.bin2hex(random_bytes(8));
foreach (['framework/views', 'framework/sessions', 'framework/cache/data', 'logs'] as $dir) {
    mkdir($temporary.'/storage/'.$dir, 0700, true);
}
foreach ([
    'APP_ENV' => 'testing', 'APP_URL' => 'https://fixture.example', 'APP_DEBUG' => 'false',
    'APP_KEY' => 'base64:'.base64_encode(str_repeat('g', 32)), 'DB_CONNECTION' => 'sqlite',
    'DB_DATABASE' => ':memory:', 'DB_URL' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array',
    'LOG_CHANNEL' => 'null', 'SANCTUM_STATEFUL_DOMAINS' => '',
    'APP_CONFIG_CACHE' => $temporary.'/config.php', 'APP_ROUTES_CACHE' => $temporary.'/routes.php',
] as $key => $value) {
    putenv("$key=$value");
    $_ENV[$key] = $_SERVER[$key] = $value;
}

$loader = require $root.'/vendor/autoload.php';
$loader->setPsr4('App\\', $root.'/app');
$app = require $root.'/bootstrap/app.php';
$app->addAbsoluteCachePathPrefix($temporary);
$app->useEnvironmentPath($temporary);
$app->useStoragePath($temporary.'/storage');

try {
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $schema = Illuminate\Support\Facades\Schema::class;
    $schema::create('v2_settings', function ($table) {
        $table->id();
        $table->string('name')->unique();
        $table->string('group')->nullable();
        $table->longText('value');
        $table->timestamps();
    });
    $schema::create('panel_users', function ($table) {
        $table->id();
        $table->string('email');
        $table->string('code')->nullable();
        $table->unsignedInteger('role')->default(2);
        $table->string('partner_plan_type')->default('time');
        $table->boolean('banned')->default(false);
    });
    if (isset($argv[1])) {
        config(['subscription-guides' => require $argv[1]]);
    }

    $assert = static function (bool $ok, string $test): void {
        if (!$ok) {
            throw new RuntimeException($test);
        }
    };
    (require $root.'/database/migrations/2026_06_06_000001_create_user_bot_tables.php')->up();
    (require $root.'/database/migrations/2026_06_06_130948_add_help_texts_to_user_bot_settings_table.php')->up();
    $botMigration = require $root.'/database/migrations/2026_12_12_000001_add_public_username_to_user_bot_settings.php';
    $botMigration->up();
    $botLinks = app(App\Services\UserBot\UserBotPublicLink::class);
    Illuminate\Support\Facades\DB::table('panel_users')->insert([
        ['id' => 11, 'email' => 'owner@fixture.example', 'code' => 'Central', 'role' => 1],
        ['id' => 12, 'email' => 'reseller@fixture.example', 'code' => 'Reseller', 'role' => 2],
        ['id' => 13, 'email' => 'disabled@fixture.example', 'code' => 'Disabled', 'role' => 2],
    ]);
    foreach ([
        ['admin', 11, '101:fixture-admin', true, 'FixtureAdminBot'],
        ['partner', 12, '102:fixture-partner', true, null],
        ['partner', 13, '103:fixture-disabled', false, 'DisabledFixtureBot'],
        ['admin', 12, '104:wrong-owner-type', true, 'WrongFixtureBot'],
    ] as [$type, $id, $token, $enabled, $username]) {
        App\Models\UserBotSetting::create([
            'owner_type' => $type, 'owner_id' => $id, 'bot_token' => $token,
            'is_enabled' => $enabled, 'bot_username' => $username,
        ]);
    }
    $http = Illuminate\Support\Facades\Http::class;
    $http::preventStrayRequests();
    $http::fake([
        'https://api.telegram.org/bot102:fixture-partner/getMe' => $http::response([
            'ok' => true, 'result' => ['is_bot' => true, 'username' => 'FixturePartnerBot'],
        ]),
        'https://api.telegram.org/bot105:bad-username/getMe' => $http::response([
            'ok' => true, 'result' => ['is_bot' => true, 'username' => 'bad/name?start=payload'],
        ]),
        'https://api.telegram.org/bot102:fixture-partner/sendMessage' => $http::response(['ok' => true]),
    ]);
    $assert($botLinks->forAccount('sample@CENTRAL.example') === 'https://t.me/FixtureAdminBot', 'Direct accounts use their admin bot');
    $assert($botLinks->forAccount('sample@reseller.example') === null, 'A missing username does not fall back to another bot');
    $assert($botLinks->forAccount('central@reseller.example') === null, 'Ambiguous ownership hides the bot link');
    $assert($botLinks->forAccount('sample@disabled.example') === null, 'A disabled owner bot is hidden');
    $assert($botLinks->forAccount('sample@unknown.example') === null, 'Unknown panel codes are not routed to the admin bot');
    $http::assertNothingSent();
    $assert(Illuminate\Support\Facades\Artisan::call('userbot:sync-public-usernames') === 0, 'The sync command registers and runs');
    $assert($botLinks->forAccount('reseller@legacy.example') === 'https://t.me/FixturePartnerBot', 'Legacy accounts use their reseller bot');
    $http::assertSentCount(1);
    $assert($botLinks->lookupUsername('105:bad-username') === null, 'An unsafe public username is rejected');
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $request = static function (string $method, string $uri, array $data = []) use ($kernel) {
        return $kernel->handle(Illuminate\Http\Request::create('https://fixture.example'.$uri, $method,
            server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            content: json_encode($data, JSON_THROW_ON_ERROR)));
    };
    $login = static function (int $role, ?string $email = null): void {
        $user = (new App\Models\User)->forceFill(['id' => $role, 'role' => $role, 'email' => $email ?? "role{$role}@fixture.example"]);
        $user->withAccessToken(new Laravel\Sanctum\PersonalAccessToken);
        auth()->guard('sanctum')->setUser($user);
    };
    $api = '/api/admin/subscription-guides';
    $assert($request('GET', $api)->getStatusCode() === 401, 'Unauthenticated guide administration is rejected');
    $login(2);
    $assert($request('GET', $api)->getStatusCode() === 403, 'Partner cannot list guide administration');
    $assert($request('PUT', $api.'/v2ray/ios')->getStatusCode() === 403, 'Partner cannot edit a guide');
    $assert($request('PATCH', $api.'/v2ray/ios/visibility', ['enabled' => false])->getStatusCode() === 403, 'Partner cannot hide a guide');
    $assert($request('DELETE', $api.'/v2ray/ios')->getStatusCode() === 403, 'Partner cannot delete a guide');
    $login(1);
    $catalog = $request('GET', $api);
    $assert($catalog->getStatusCode() === 200, 'Admin can open the guide editor');
    $initial = json_decode($catalog->getContent(), true, flags: JSON_THROW_ON_ERROR);
    $assert(count($initial['guides']) === 8, 'Catalog includes every subscription service type');
    $assert(array_sum(array_map('count', $initial['guides'])) === 23, 'All initial device guides are available');

    $db = Illuminate\Support\Facades\DB::class;
    $schema::create('panel_tariff_groups', function ($table) {
        $table->id(); $table->boolean('enable'); $table->string('group_type'); $table->string('partner_access_mode');
    });
    $schema::create('panel_tariff_group_partner_access', function ($table) {
        $table->unsignedBigInteger('tariff_group_id'); $table->unsignedBigInteger('partner_id');
    });
    $schema::create('v2_plan', function ($table) {
        $table->id(); $table->string('service_type'); $table->unsignedBigInteger('outline_instance_id')->nullable();
    });
    $schema::create('panel_plan', function ($table) {
        $table->id(); $table->unsignedBigInteger('tariff_group_id'); $table->unsignedBigInteger('v2_plan_id');
        $table->string('plan_key'); $table->boolean('enable');
    });
    $schema::create('speedbox_outline_instances', function ($table) {
        $table->id(); $table->boolean('enabled'); $table->string('status'); $table->timestamp('last_synced_at');
    });
    $db::table('panel_tariff_groups')->insert([
        ['id' => 1, 'enable' => true, 'group_type' => 'time', 'partner_access_mode' => 'all_partners'],
        ['id' => 2, 'enable' => true, 'group_type' => 'time', 'partner_access_mode' => 'selected_partners'],
    ]);
    $db::table('v2_plan')->insert([
        ['id' => 1, 'service_type' => 'v2ray', 'outline_instance_id' => null],
        ['id' => 2, 'service_type' => 'outline', 'outline_instance_id' => 1],
    ]);
    $db::table('panel_plan')->insert([
        ['tariff_group_id' => 1, 'v2_plan_id' => 1, 'plan_key' => '1m', 'enable' => true],
        ['tariff_group_id' => 2, 'v2_plan_id' => 2, 'plan_key' => '1m', 'enable' => true],
    ]);
    $db::table('speedbox_outline_instances')->insert(['id' => 1, 'enabled' => true, 'status' => 'ready', 'last_synced_at' => now()]);
    App\Models\UserBotSetting::query()->where('owner_type', 'admin')->where('owner_id', 11)
        ->update(['help_ios' => 'Legacy admin iOS', 'help_android' => 'Legacy admin Android', 'help_windows' => 'Legacy admin Windows']);
    App\Models\UserBotSetting::query()->where('owner_type', 'partner')->where('owner_id', 12)
        ->update(['help_ios' => 'Legacy partner iOS', 'webhook_secret' => 'fixture-secret']);
    $defaultApi = '/api/admin/user-bot/connection-guides';
    $botApi = '/api/user-bot/connection-guides';
    $body = fn ($response) => json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    $login(1, 'owner@fixture.example');
    $defaults = $body($request('GET', $defaultApi))['services'];
    $assert(count($defaults) === 8 && isset($defaults['smartdns']['platforms']['ps5']), 'Admin defaults include inactive services and device categories');
    $assert($defaults['v2ray']['defaults']['windows'] === 'Legacy admin Windows', 'Legacy Windows guide seeds the default');
    $assert(array_keys($body($request('GET', $botApi))['services']) === ['v2ray', 'outline'], 'Admin bot settings show only active services');
    $assert($request('PUT', $defaultApi.'/outline', ['guides' => ['android' => 'Outline Android']])->getStatusCode() === 200, 'Admin writes a per-service default');
    $assert($request('PUT', $defaultApi.'/smartdns', ['guides' => ['ps5' => 'Future PlayStation guide']])->getStatusCode() === 200, 'Admin can prepare an inactive service');
    $assert($request('PUT', $defaultApi.'/outline', ['guides' => ['ps5' => 'Invalid device']])->getStatusCode() === 422, 'Invalid platform keys cannot be written');
    $login(2, 'reseller@fixture.example');
    $assert($request('GET', $defaultApi)->getStatusCode() === 403, 'Partners cannot manage general defaults');
    $assert($request('PUT', $botApi.'/outline', ['guides' => ['android' => 'Unauthorized']])->getStatusCode() === 404, 'Inaccessible services cannot be edited by guessing the API');
    $mine = $body($request('GET', $botApi))['services'];
    $assert(array_keys($mine) === ['v2ray'] && $mine['v2ray']['overrides']['ios'] === 'Legacy partner iOS', 'Only visible services and existing partner edits are exposed');
    $assert($mine['v2ray']['defaults']['android'] === 'Legacy admin Android', 'Partner fields inherit the corresponding admin guide');
    $assert($request('PUT', $botApi.'/v2ray', ['guides' => ['ios' => '', 'windows' => 'Custom Windows']])->getStatusCode() === 200, 'A partner can clear a legacy override');
    $mine = $body($request('GET', $botApi))['services'];
    $assert($mine['v2ray']['overrides'] === ['windows' => 'Custom Windows'], 'The cleared field returns to inheritance');

    $message = static function (string $text) use ($request, $http, $assert): array {
        $reply = $request('POST', '/api/user-bot/webhook/partner/12/fixture-secret', ['message' => [
            'text' => $text, 'chat' => ['id' => 4242, 'type' => 'private'], 'from' => ['id' => 4242],
        ]]);
        $assert($reply->getStatusCode() === 200, 'Telegram help flow should accept the webhook');
        return $http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage'))->last()[0]->data();
    };
    $assert(str_contains($message('📘 راهنمای اتصال')['text'], 'ابتدا باید وارد شوید'), 'Existing login gate applies to bot help');
    App\Models\UserBotSetting::query()->where('owner_type', 'partner')->where('owner_id', 12)
        ->update(['active_users_only' => false]);
    $message('/start');
    $assert($message('📘 راهنمای اتصال')['reply_markup']['keyboard'][0] === ['V2Ray'], 'The service picker is shown even for a single service');
    $assert($message('V2Ray')['reply_markup']['keyboard'][0] === ['📱 iOS', '🤖 Android'], 'Existing device buttons follow the service picker');
    $assert(str_contains($message('📱 iOS')['text'], 'Legacy admin iOS'), 'The cleared partner override delivers the inherited guide');

    $db::table('panel_tariff_group_partner_access')->insert(['tariff_group_id' => 2, 'partner_id' => 12]);
    $assert($message('📘 راهنمای اتصال')['reply_markup']['keyboard'][0] === ['V2Ray', 'Outline'], 'Newly available services are visible in Telegram');
    $assert($message('Outline')['reply_markup']['keyboard'][0] === ['🤖 Android'], 'Only devices with content are offered');
    $assert($message('⬅️ بازگشت')['reply_markup']['keyboard'][0] === ['V2Ray', 'Outline'], 'Going back from devices returns to services');
    $message('Outline');
    $db::table('speedbox_outline_instances')->where('id', 1)->update(['enabled' => false]);
    $assert($message('🤖 Android')['reply_markup']['keyboard'][0] === ['V2Ray'], 'A stale selection cannot open a disabled service');
    $db::table('panel_tariff_groups')->where('id', 1)->update(['enable' => false]);
    $assert(str_contains($message('📘 راهنمای اتصال')['text'], 'در دسترس نیست'), 'An empty guide catalog returns to the main keyboard');
    $login(1);

    $draft = [
        'title' => 'Ignored custom title', 'enabled' => true, 'app' => 'Fixture Client',
        'download_url' => 'https://fixture.example/download',
        'steps' => [
            ['text' => 'مرحلهٔ تازه <b>به صورت متن</b>', 'url' => 'https://fixture.example/help', 'link_label' => 'پیوند راهنما'],
            ['text' => 'اتصال را برقرار کنید.'],
        ],
        'notes' => ['نکتهٔ آزمایشی'],
    ];
    $updated = $request('PUT', $api.'/v2ray/ios', $draft);
    $assert($updated->getStatusCode() === 200, 'A built-in V2Ray guide is editable: '.$updated->getContent());
    $saved = json_decode($updated->getContent(), true, flags: JSON_THROW_ON_ERROR)['guide'];
    $assert($saved['title'] === 'راهنمای اتصال آیفون', 'The title is derived from the platform');
    $assert($saved['app'] === $draft['app'] && $saved['steps'][0]['url'] === $draft['steps'][0]['url'], 'Guide links and app persist');
    $assert($request('PUT', $api.'/wireguard/linux', $draft)->getStatusCode() === 200, 'Admin can add a new supported platform');
    $assert($request('PUT', $api.'/wireguard/android', array_replace($draft, ['enabled' => false]))->getStatusCode() === 200, 'Admin can hide a default guide');
    $assert($request('PUT', $api.'/outline/android', array_replace($draft, ['download_url' => 'http://fixture.example/file']))->getStatusCode() === 422, 'Download links require HTTPS');
    $assert($request('PUT', $api.'/outline/unknown', $draft)->getStatusCode() === 404, 'Unknown platforms are rejected');

    $guides = app(App\Services\SubscriptionConnectionGuides::class);
    $assert(count($guides->forSubscription('wireguard')) === 3 && isset($guides->forSubscription('wireguard')['linux']), 'Added and hidden platform changes affect only their service');
    $assert($guides->forSubscription('outline')['ios']['app'] === 'Outline', 'Edits do not replace other service guides');
    $assert($guides->forAdmin()['wireguard']['android']['enabled'] === false, 'Hidden platform remains editable');
    $assert($guides->forSubscription('v2ray')['ios'] === $saved, 'The view reads the saved V2Ray override');

    $base = [
        'usage_percent' => 10, 'remaining_days' => 12, 'username' => 'fixture',
        'status' => 'active', 'data_limit' => '100 GB', 'data_used' => '10 GB', 'data_remaining' => '90 GB',
        'expired_date' => '1405/10/20', 'online_count' => 0, 'device_limit' => 2, 'reset_day' => null,
        'subscription_url' => 'https://fixture.example/s/'.str_repeat('a', 32), 'qr_code' => '',
        'ipsec_connection' => null, 'anyconnect_connection' => null, 'outline_keys' => collect(),
        'wireguard_profiles' => [], 'openvpn_profiles' => [], 'smart_dns' => null,
    ];
    $render = static fn ($service, $botUrl = null) => view('client.subscribe', $base + [
        'service_type' => $service, 'connection_guides' => $guides->forSubscription($service),
        'telegram_bot_url' => $botUrl,
    ])->render();
    $savedView = $render('v2ray');
    $uploadIcon = static function (array $guide, string $name, string $content) use ($kernel, $api, $temporary) {
        $path = tempnam($temporary, 'app-icon-');
        file_put_contents($path, $content);
        $file = new Illuminate\Http\UploadedFile($path, $name, 'image/png', null, true);

        return $kernel->handle(Illuminate\Http\Request::create('https://fixture.example'.$api.'/v2ray/ios', 'POST',
            ['_method' => 'PUT', 'guide' => json_encode($guide, JSON_THROW_ON_ERROR)], files: ['icon' => $file],
            server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'multipart/form-data']));
    };
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p1sAAAAASUVORK5CYII=', true);
    $disk = Illuminate\Support\Facades\Storage::disk('public');
    $assert($uploadIcon($draft, 'icon.png', '<svg></svg>')->getStatusCode() === 422, 'The upload must contain an allowed image');
    $assert($uploadIcon($draft, 'large.png', str_pad($png, 1048577))->getStatusCode() === 422, 'Icons over 1 MB are rejected');
    $assert($disk->allFiles('subscription-guides/icons') === [], 'Rejected uploads leave no files behind');
    $login(2);
    $assert($uploadIcon($draft, 'icon.png', $png)->getStatusCode() === 403, 'Only admins can upload subscription guide icons');
    $login(1);
    $withIcon = $uploadIcon(array_replace($draft, ['notes' => []]), 'icon.png', $png);
    $assert($withIcon->getStatusCode() === 200, 'Admin can save an icon with a guide and an empty notes list: '.$withIcon->getContent());
    $iconUrl = $body($withIcon)['guide']['app_icon_url'];
    $iconPath = substr($iconUrl, strlen('/storage/'));
    $assert(str_starts_with($iconUrl, '/storage/subscription-guides/icons/') && $disk->exists($iconPath), 'Only the generated public image URL is exposed');
    $assert($body($request('PUT', $api.'/v2ray/ios', $draft))['guide']['app_icon_url'] === $iconUrl, 'Editing guide text keeps the saved icon');
    $assert($guides->forSubscription('v2ray')['android']['app_icon_url'] === '', 'The icon is specific to one service and device');
    $assert($request('PATCH', $api.'/v2ray/ios/visibility', ['enabled' => false])->getStatusCode() === 200, 'Guide with icon can be hidden');
    $assert(!isset($guides->forSubscription('v2ray')['ios']) && $disk->exists($iconPath), 'Hiding the guide keeps its icon file');
    $assert($request('PATCH', $api.'/v2ray/ios/visibility', ['enabled' => true])->getStatusCode() === 200, 'Guide with icon can be shown');
    $withIconView = $render('v2ray');
    $replacement = $uploadIcon($draft, 'replacement.png', $png);
    $replacementUrl = $body($replacement)['guide']['app_icon_url'];
    $replacementPath = substr($replacementUrl, strlen('/storage/'));
    $assert($replacementUrl !== $iconUrl && !$disk->exists($iconPath) && $disk->exists($replacementPath), 'Replacing an icon cleans up the old file');
    $removeIcon = $request('PUT', $api.'/v2ray/ios', $draft + ['remove_icon' => true]);
    $assert($body($removeIcon)['guide']['app_icon_url'] === '' && !$disk->exists($replacementPath), 'Explicit removal restores the default and deletes the file');
    $assert($uploadIcon($draft, 'icon.png', $png)->getStatusCode() === 200, 'Can re-attach after removal');
    $assert($request('DELETE', $api.'/v2ray/ios')->getStatusCode() === 204 && $disk->allFiles('subscription-guides/icons') === [], 'Deleting a guide also removes its icon');
    $legacySteps = [
        $draft['steps'][0],
        ['text' => 'برنامه را از لینک زیر دانلود کنید :', 'url' => $draft['download_url'], 'use_download' => true],
        ['text' => 'فایل آموزشی را از لینک زیر دریافت کنید.', 'url' => 'https://fixture.example/handout'],
    ];
    $legacy = array_replace($draft, ['steps' => $legacySteps]);
    App\Services\RuntimeSetting::set('subscription_guide.v2ray.ios', $legacy, 'subscription_guides');
    $legacyView = $render('v2ray');
    $assert($request('PUT', $api.'/v2ray/ios', $legacy)->getStatusCode() === 200, 'Older clients can save a guide with the legacy placement field');
    $assert(!array_key_exists('use_download', $guides->forAdmin()['v2ray']['ios']['steps'][1]), 'The retired placement field is discarded');
    $modern = [
        'app' => 'Fixture Client',
        'download_url' => 'https://fixture.example/download',
        'steps' => [
            ['text' => 'ببینید (https://fixture.example/help?a=1&b=2)، یا https://fixture.example/faq. <b>متن</b>'],
            ['text' => 'ابتدا از https://fixture.example/download استفاده کنید.'],
        ],
        'notes' => ['نکتهٔ آزمایشی'],
        'notes_title' => 'راهنمای تکمیلی نمونه',
    ];
    $visibility = $api.'/v2ray/ios/visibility';
    $assert($request('PATCH', $visibility, ['enabled' => false])->getStatusCode() === 200, 'Admin can hide an existing guide');
    $assert(!isset($guides->forSubscription('v2ray')['ios']) && isset($guides->forAdmin()['v2ray']['ios']), 'A hidden guide stays available in admin only');
    $assert($request('PUT', $api.'/v2ray/ios', $modern)->getStatusCode() === 200, 'New format saves inline links and a custom notes title');
    $assert(!$guides->forAdmin()['v2ray']['ios']['enabled'], 'Editing a hidden guide does not enable it');
    $assert($request('PATCH', $visibility, ['enabled' => true])->getStatusCode() === 200, 'Admin can show a hidden guide');
    $assert($guides->forSubscription('v2ray')['ios']['notes_title'] === $modern['notes_title'], 'Showing a guide preserves its edits');
    $modernView = $render('v2ray');
    $assert($request('DELETE', $api.'/v2ray/ios')->getStatusCode() === 204, 'Admin can delete a built-in guide');
    $assert(!isset($guides->forAdmin()['v2ray']['ios']) && !isset($guides->forSubscription('v2ray')['ios']), 'A deleted default does not reappear');
    $assert($request('PATCH', $visibility, ['enabled' => true])->getStatusCode() === 404, 'Visibility does not recreate a deleted guide');
    $assert($request('PUT', $api.'/v2ray/ios', $modern)->getStatusCode() === 200 && isset($guides->forSubscription('v2ray')['ios']), 'Admin can recreate a deleted device guide');
    $assert($request('PUT', $api.'/v2ray/macos', $draft)->getStatusCode() === 200, 'A fourth guide can be added');
    $assert($request('PUT', $api.'/v2ray/linux', $draft)->getStatusCode() === 200, 'A fifth guide can be added');
    $fiveView = $render('v2ray');
    Illuminate\Support\Facades\DB::table('v2_settings')->where('group', 'subscription_guides')->delete();
    $views = [];
    foreach (array_keys($initial['services']) as $service) {
        $views[$service] = $render($service);
    }
    echo json_encode(['catalog' => $initial, 'views' => $views, 'saved' => $savedView,
        'legacy' => $legacyView, 'modern' => $modernView, 'five' => $fiveView, 'withIcon' => $withIconView,
        'telegram' => $render('wireguard', $botLinks->forAccount('sample@reseller.example')),
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} finally {
    (new Illuminate\Filesystem\Filesystem)->deleteDirectory($temporary);
}

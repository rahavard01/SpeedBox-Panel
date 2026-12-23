<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PanelAccountOwnership;
use App\Services\SubscriptionTheme;
use App\Services\VpnCountries;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

final class SubscriptionThemeTest extends ReservationTestCase
{
    private const MIGRATION = 'migrations/2026_12_22_000003_add_subscription_theme_to_panel_users.php';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('panel_users', fn (Blueprint $table) => $table->boolean('banned')->default(false));
        (require database_path(self::MIGRATION))->up();
    }

    public function test_only_the_logged_in_owner_can_change_their_theme(): void
    {
        $this->getJson('/api/subscription-theme')->assertUnauthorized();
        $this->getJson('/api/subscription-theme/preview/snow')->assertUnauthorized();
        $this->putJson('/api/subscription-theme', ['theme' => 'snow'])->assertUnauthorized();
        Sanctum::actingAs(User::findOrFail(1));
        $this->getJson('/api/subscription-theme')->assertOk()->assertJsonPath('theme', 'classic');
        $this->putJson('/api/subscription-theme', ['theme' => 'unknown'])->assertUnprocessable();
        $this->putJson('/api/subscription-theme', ['theme' => 'snow', 'id' => 2])->assertOk();
        $this->assertSame('snow', PanelAccountOwnership::owner('Example@REP.com')->subscription_theme);
        $this->assertSame('snow', PanelAccountOwnership::owner('rep@old.example')->subscription_theme);
        $this->assertNull(PanelAccountOwnership::owner('admin@rep.com'));
        $this->assertNull(PanelAccountOwnership::owner('unknown@unassigned.com'));
        $this->assertNull(User::findOrFail(2)->subscription_theme);
        Sanctum::actingAs(User::findOrFail(2));
        $this->putJson('/api/subscription-theme', ['theme' => 'binary'])->assertOk();
        $this->assertSame('binary', User::findOrFail(2)->subscription_theme);
        $this->assertSame('snow', User::findOrFail(1)->subscription_theme);
        $this->putJson('/api/subscription-theme', ['theme' => 'classic'])->assertOk();
        $this->assertNull(User::findOrFail(2)->subscription_theme);
        $this->assertSame('classic', SubscriptionTheme::resolve('unrecognized'));
        (require database_path(self::MIGRATION))->down();
        $this->assertFalse(Schema::hasColumn('panel_users', 'subscription_theme'));
        $this->assertSame(1, PanelAccountOwnership::owner('owner@rep.com')->id);
    }

    public function test_previews_always_use_v2ray_example_data_and_do_not_save(): void
    {
        Sanctum::actingAs(User::findOrFail(1));
        $this->getJson('/api/subscription-theme/preview/other')->assertNotFound();
        $this->assertSame(array_keys(SubscriptionTheme::OPTIONS), array_keys(SubscriptionTheme::EDGE_COLORS));
        foreach (SubscriptionTheme::OPTIONS as $id => $label) {
            [$top, $bottom] = SubscriptionTheme::EDGE_COLORS[$id];
            $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/i', $top);
            $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/i', $bottom);
            $this->get('/api/subscription-theme/preview/'.$id.'?service_type=wireguard')
                ->assertOk()->assertViewHas('service_type', 'v2ray')->assertViewHas('theme', $id)
                ->assertSee('<meta name="theme-color" content="'.$top.'">', false)
                ->assertSee('--edge-top: '.$top.';', false)->assertSee('--edge-bottom: '.$bottom.';', false)
                ->assertSee('id="copyButton"', false)->assertSee('Aria-2048')
                ->assertSee('data-theme="'.$id.'"', false)->assertDontSee('rep@example.test');
            $this->assertFileExists(public_path('speedbox/themes/thumbs/'.$id.'.webp'));
        }
        $this->assertNull(User::findOrFail(1)->subscription_theme);
    }

    public function test_seasonal_themes_can_be_saved_and_only_load_the_selected_artwork(): void
    {
        Sanctum::actingAs(User::findOrFail(1));
        $greetings = [
            'halloween' => '<span>Happy</span>Halloween',
            'yalda' => 'یلدا مبارک',
            'ramadan' => 'رمضان کریم',
            'nowruz' => 'نوروز مبارک',
            'christmas' => 'Merry</span>Christmas',
        ];
        $this->assertSame(SubscriptionTheme::SEASONAL, array_keys($greetings));
        foreach ($greetings as $theme => $greeting) {
            $this->putJson('/api/subscription-theme', ['theme' => $theme])
                ->assertOk()->assertJsonPath('theme', $theme);
            Sanctum::actingAs(User::findOrFail(1));
            $this->getJson('/api/subscription-theme')->assertJsonPath('theme', $theme);
            $this->assertSame($theme, User::findOrFail(1)->subscription_theme);
            $this->assertFileExists(public_path("speedbox/themes/images/{$theme}.webp"));
            $preview = $this->get('/api/subscription-theme/preview/'.$theme)
                ->assertOk()->assertSee('/themes/seasonal.js', false)->assertSee('/themes/seasonal.css', false)
                ->assertSee('/themes/images/'.$theme.'.webp', false)->assertSee('aria-valuenow="36"', false);
            $preview->assertSee($greeting, false)->assertDontSee('Ramadan Kareem');
            $this->assertSame($theme === 'christmas', str_contains($preview->getContent(), 'class="season-hat"'));
            $this->assertSame(1, substr_count($preview->getContent(), 'class="season-greeting"'));
            $this->assertSame(1, substr_count($preview->getContent(), '/themes/images/'));
        }
        $this->get('/api/subscription-theme/preview/emerald')->assertOk()
            ->assertDontSee('season-greeting')->assertDontSee('/themes/seasonal.', false)->assertDontSee('id="season-sky"', false);
        $this->assertSame('christmas', User::findOrFail(1)->subscription_theme);
    }

    public function test_country_picker_depends_on_entitlement_and_not_profile_count(): void
    {
        foreach (['wireguard', 'openvpn', 'outline'] as $type) {
            $account = (object) ['service_type' => $type, $type.'_instance_id' => 7, 'device_limit' => 2];
            $this->assertSame([], VpnCountries::names($account));
            $this->view('client.partials.country-picker', ['countries' => VpnCountries::names($account)])
                ->assertDontSee('<select', false);

            $account->vpn_countries = '[7,9]';
            $account->device_limit = 1;
            $this->assertSame([7, 9], VpnCountries::ids($account));
            $this->assertSame(9, VpnCountries::choose($account, 9)->{$type.'_instance_id'});
        }
        $this->view('client.partials.country-picker', [
            'countries' => [7 => 'آلمان', 9 => 'هلند'], 'selectedCountry' => null, 'custom' => true,
        ])->assertSee('<select class="sb-country" aria-label="کشور" data-country-picker>', false)
            ->assertSee('آلمان')->assertSee('هلند');

        $this->view('client.partials.country-picker', [
            'countries' => [7 => 'آلمان', 9 => 'هلند'], 'selectedCountry' => 9, 'custom' => true,
        ])->assertSee('value="9" selected', false)->assertDontSee('country-prompt', false);
    }

    public function test_copy_field_keeps_the_full_value_separate_from_its_label(): void
    {
        $key = 'ss://'.str_repeat('z', 150).'@example.test:443/?plugin=a&name=DE';
        $this->view('client.partials.connection-field', ['label' => 'دستگاه ۱', 'value' => $key])
            ->assertSeeInOrder(['دستگاه ۱', 'class="connection-value" dir="ltr"', '<code dir="ltr">'.e($key).'</code>', 'data-copy-value="'.e($key).'"'], false);
    }

    public function test_existing_links_follow_the_owner_and_raw_output_is_unchanged(): void
    {
        (require database_path('migrations/2026_10_10_000003_create_connection_admission_leases.php'))->up();
        (require database_path('migrations/2026_12_03_000001_add_wireguard_peer_activity.php'))->up();
        $token = Str::random(32);
        DB::table('v2_user')->insert([
            'id' => 109, 'email' => 'alice@rep.com', 'password' => 'fixture',
            'uuid' => (string) Str::uuid(), 'token' => $token, 'plan_id' => 10, 'group_id' => 0,
            'service_type' => 'v2ray', 'device_limit' => 2, 'u' => 0, 'd' => 0,
            'transfer_enable' => 0, 'expired_at' => time() - 3600, 'account_group_type' => 'time',
            'created_at' => time(), 'updated_at' => time(),
        ]);
        $url = '/api/v1/client/subscribe?token='.$token;
        $headers = ['Accept' => 'text/html', 'Sec-Fetch-Dest' => 'document'];
        $raw = $this->get($url.'&raw=1')->assertOk()->getContent();
        $original = $this->get($url, $headers)->assertOk()->assertViewHas('theme', 'classic');
        DB::table('panel_users')->where('id', 1)->update(['subscription_theme' => 'matrix']);
        $this->get($url.'&theme=snow', $headers)->assertOk()->assertViewHas('theme', 'matrix')
            ->assertViewHas('subscription_url', $original->viewData('subscription_url'))
            ->assertViewHas('qr_code', $original->viewData('qr_code'))->assertSee('غیرفعال');
        $this->assertSame($raw, $this->get($url.'&raw=1')->assertOk()->getContent());
    }
}

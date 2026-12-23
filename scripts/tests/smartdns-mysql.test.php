<?php

declare(strict_types=1);

use App\Models\SmartDnsInstance;
use App\Services\{SmartDnsGamingEvidence, SmartDnsService};
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\{Artisan, DB, Queue, Schema};

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
});

function check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$connection = DB::connection();
check(getenv('SPEEDBOX_CI_SMARTDNS_MYSQL') === '1' && app()->environment('testing')
    && $connection->getDriverName() === 'mysql' && $connection->getDatabaseName() === 'speedbox_smartdns_ci'
    && $connection->getConfig('host') === '127.0.0.1' && !$connection->getConfig('unix_socket')
    && Schema::getTables() === [], 'Requires an empty disposable loopback MySQL database.');
$version = DB::selectOne('SELECT VERSION() AS version, @@version_comment AS edition');
check((bool) preg_match('/^8\./', $version->version) && !str_contains($version->version, 'MariaDB'), 'Requires MySQL 8.');
printf("Database %s (%s)\n", $version->version, $version->edition);
config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'smartdns.ordinary_lease_seconds' => 3600]);
Queue::fake();

function migrations(string $command, array $files): void
{
    $result = Artisan::call($command, ['--path' => $files, '--realpath' => true, '--force' => true]);
    check($result === 0, Artisan::output());
}

$files = glob(database_path('migrations/*.php'));
$previous = array_values(array_filter($files, fn ($f) => basename($f) < '2026_12_10_000001'));
$upgrade = array_values(array_filter($files, fn ($f) => preg_match('/^2026_12_10_00000[1-5]_smart_dns_/', basename($f))
    || basename($f) === '2026_12_11_000001_add_smart_dns_domain_routes.php'));
check(count($upgrade) === 6, 'Incomplete upgrade set.');
migrations('migrate', $previous);
printf("Previous schema installed through %s (%d migrations)\n", basename(end($previous)), count($previous));

$instances = 'speedbox_smart_dns_instances';
$accounts = 'speedbox_smart_dns_accounts';
$ingress = 'speedbox_smart_dns_ingress_accounts';
$trials = 'speedbox_smart_dns_trials';
$comparisons = 'speedbox_smart_dns_comparisons';
$artifacts = 'speedbox_smart_dns_ownership_artifacts';
$routes = 'speedbox_smart_dns_domain_routes';
$service = ['id' => 1, 'name' => 'Migration lab', 'managed_server_id' => 1, 'owner_id' => (string) \Illuminate\Support\Str::uuid(),
    'dns_primary' => '192.0.2.53', 'configuration' => '{}', 'enabled' => true, 'status' => 'ready', 'last_synced_at' => now()];
DB::table($instances)->insert($service);
$token = bin2hex(random_bytes(16));
$now = time();
DB::table('v2_user')->insert(['id' => 902, 'email' => 'fixture@example.test', 'password' => 'unused-lab-hash',
    'uuid' => (string) \Illuminate\Support\Str::uuid(), 'token' => $token, 'expired_at' => $now + 900,
    'created_at' => $now, 'updated_at' => $now, 'service_type' => 'smartdns', 'smart_dns_instance_id' => 1]);
$ip = '9.8.7.6';
DB::table($accounts)->insert(['user_id' => 902, 'instance_id' => 1, 'source_ip' => $ip]);
DB::table($ingress)->insert(['user_id' => 903, 'instance_id' => 1, 'source_ip' => '9.8.7.5']);
// A historical account could register different networks at two independent entries.
$extraHost = fn (int $id) => array_replace($service, ['id' => $id, 'managed_server_id' => $id,
    'owner_id' => (string) \Illuminate\Support\Str::uuid()]);
DB::table($instances)->insert($extraHost(4));
DB::table($instances)->insert($extraHost(3) + ['ingress_instance_id' => 4]);
$dual = (array) DB::table('v2_user')->where('id', 902)->first();
DB::table('v2_user')->insert(array_replace($dual, ['id' => 904, 'email' => 'dual@example.test', 'uuid' => (string) \Illuminate\Support\Str::uuid(),
    'token' => bin2hex(random_bytes(16)), 'smart_dns_instance_id' => 3]));
DB::table($accounts)->insert(['user_id' => 904, 'instance_id' => 3, 'source_ip' => '9.8.7.4']);
DB::table($ingress)->insert(['user_id' => 904, 'instance_id' => 4, 'source_ip' => '9.8.7.3']);
$rows = [];
for ($i = 0; $i < 206; $i++) {
    $sample = ['name' => 'game'.$i.'.example.test', 'type' => 'A', 'asn' => 64500, 'scenario' => 'custom', 'phase' => 'feature'];
    if ($i < 205) $sample['network_scope'] = str_repeat('a', 64);
    $rows[] = ['service_id' => 1, 'session_id' => str_repeat('a', 32), 'fingerprint' => hash('sha256', (string) $i),
        'observation' => json_encode($sample, JSON_THROW_ON_ERROR), 'recorded_at' => $now];
}
DB::table($trials)->insert($rows);
$columns = [];
foreach ([$instances => 'id', $accounts => 'user_id', $ingress => 'user_id', $trials => 'id', 'v2_user' => 'id'] as $t => $order) {
    $columns[$t] = [$order, Schema::getColumnListing($t)];
}
$snapshot = function () use ($columns): string {
    $rows = [];
    foreach ($columns as $t => [$order, $fields]) $rows[$t] = DB::table($t)->select($fields)->orderBy($order)->get();
    return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
};
$original = $snapshot();

$verify = function () use ($instances, $accounts, $ingress, $artifacts, $comparisons, $trials, $ip): void {
    foreach ([$accounts, $ingress] as $table) {
        $row = DB::table($table)->first();
        check($row->registration_method === 'legacy' && $row->verified_at === null
            && $row->verified_endpoint === null && $row->grant_generation === null, 'Legacy proof changed.');
    }
    check(Schema::hasColumn($instances, 'ordinary_lease_deadline') && Schema::hasTable($artifacts)
        && DB::table($instances)->value('ordinary_lease_deadline') === null, 'Unexpected initial lease or artifacts schema.');
    $binding = 'speedbox_smart_dns_networks';
    $unchanged = DB::table($binding)->where('user_id', 902)->first();
    $handoff = DB::table($binding)->where('user_id', 904)->first();
    check($unchanged && $unchanged->address === $ip && (int) $unchanged->deadline === 0, 'Legacy primary should remain reachable.');
    $oldHosts = array_keys(json_decode($handoff->hosts, true, flags: JSON_THROW_ON_ERROR));
    $waiting = json_decode($handoff->waiting, true, flags: JSON_THROW_ON_ERROR);
    sort($oldHosts);
    sort($waiting);
    check($handoff->address === '9.8.7.4' && count($oldHosts) === 2 && $waiting === $oldHosts && $handoff->deadline > time()
        && $handoff->deadline <= time() + 3610 && ctype_xdigit($handoff->generation) && strlen($handoff->generation) === 32,
        'Divergent legacy registration was not fenced.');
    check(collect(Schema::getIndexes($binding))->contains(fn ($i) => $i['columns'] === ['deadline']), 'Missing handoff deadline index.');
    $index = collect(Schema::getIndexes($trials))->firstWhere('name', 'smart_dns_scope_trials');
    check(($index['columns'] ?? null) === ['service_id', 'evidence_scope', 'id'], 'Incorrect index ordering.');
    foreach (DB::table($trials)->cursor() as $r) {
        check($r->evidence_scope === SmartDnsGamingEvidence::scope(json_decode($r->observation, true, flags: JSON_THROW_ON_ERROR)),
            'Scoped evidence failed across backfill batch boundary.');
    }
    $fk = collect(Schema::getForeignKeys($comparisons))->firstWhere('foreign_table', $instances);
    check(($fk['columns'] ?? null) === ['service_id'] && strtolower($fk['on_delete']) === 'cascade', 'Incorrect comparison FK.');
    $dns = app(SmartDnsService::class);
    $host = SmartDnsInstance::findOrFail(1);
    $lease = (new ReflectionMethod($dns, 'accessLease'))->invoke($dns, $host);
    $old = collect($lease['access'])->firstWhere('subject', 902);
    check($old && $old['ip'] === $ip && !isset($old['generation']) && !$dns->proxyGrant($host, 902)
        && !$dns->diagnosticSelector($host, 902, 'ip'), 'Legacy access isolation failed.');
};

migrations('migrate', $upgrade);
$verify();
check($snapshot() === $original, 'Upgrade altered pre-existing data.');
DB::table($routes)->insert(['service_id' => 1, 'domain' => 'example.test', 'route' => 'direct', 'decision' => '{}', 'expires_at' => $now + 60]);
migrations('migrate:rollback', $upgrade);
check(!Schema::hasTable($routes) && !Schema::hasTable('speedbox_smart_dns_networks') && !Schema::hasTable($comparisons) && !Schema::hasTable($artifacts) && !Schema::hasColumn($trials, 'evidence_scope')
    && !Schema::hasColumn($accounts, 'verified_at') && !Schema::hasColumn($instances, 'ordinary_lease_deadline'), 'Incomplete rollback.');
check($snapshot() === $original, 'Rollback altered pre-existing data.');
migrations('migrate', $upgrade);
$verify();
check(DB::table($routes)->count() === 0, 'Domain routes were not recreated empty.');
check($snapshot() === $original, 'Re-upgrade altered pre-existing data.');

$case = ['id' => str_repeat('a', 32), 'service_id' => 2, 'step' => 1, 'expires_at' => $now + 60, 'plan' => '{}'];
try {
    DB::table($comparisons)->insert($case);
    throw new RuntimeException('Orphan accepted.');
} catch (QueryException $e) {
    check((int) ($e->errorInfo[1] ?? 0) === 1452, 'Unexpected FK error.');
}
DB::table($instances)->insert(array_replace($service, ['id' => 2, 'managed_server_id' => 2, 'owner_id' => (string) \Illuminate\Support\Str::uuid()]));
DB::table($comparisons)->insert($case);
DB::table($routes)->insert(['service_id' => 2, 'domain' => 'example.test', 'route' => 'proxy', 'decision' => '{}', 'expires_at' => $now + 60]);
DB::table($instances)->where('id', 2)->delete();
check(!DB::table($comparisons)->exists(), 'Cascade did not delete comparison.');
check(!DB::table($routes)->exists(), 'Cascade did not delete the service domain route.');

$dns = app(SmartDnsService::class);
$host = SmartDnsInstance::findOrFail(1);
[$stamp, $challenge] = explode('.', $dns->registrationQuery(1, $token));
$key = hash_hmac('sha256', 'smartdns-registration-v1:1', config('app.key'));
$proof = "sbip1:$stamp:$ip:".hash_hmac('sha256', "proof:$stamp:$challenge:$ip", $key);
$dns->activateFromDns($token, $proof, 1);
check(!empty($dns->proxyGrant($host, 902)['generation']) && $dns->diagnosticSelector($host, 902, 'ip') !== null, 'Confirmed IP missing grant.');
$dns->activate($token, $ip);
check($dns->proxyGrant($host, 902) === null && $dns->diagnosticSelector($host, 902, 'ip') === null, 'Manual IP retained sensitive grant.');
echo "PASS six migrations, 206 observations, index/FK/cascade, preservation, rollback/re-upgrade, proof and ordinary DNS.\n";

// These feature fixtures expect a new database for each test. Use an isolated
// child schema exactly as SQLite :memory: isolates the default PHPUnit suite.
if (in_array('--features', $argv, true)) {
    $process = \Symfony\Component\Process\Process::class;
    $suite = 'tests/Feature/SmartDnsSubscriptionsTest.php';
    $list = new $process([PHP_BINARY, 'vendor/bin/phpunit', '--list-tests', $suite], base_path());
    $list->mustRun();
    preg_match_all('/^\s*-\s+Tests\\\\Feature\\\\SmartDnsSubscriptionsTest::([A-Za-z0-9_]+)\s*$/m',
        $list->getOutput(), $matches);
    check(count($matches[1]) > 0, 'PHPUnit listed no Smart DNS feature tests.');
    foreach ($matches[1] as $test) {
        $schema = 'speedbox_dns_case_'.bin2hex(random_bytes(8));
        DB::statement("CREATE DATABASE $schema");
        try {
            $case = new $process([PHP_BINARY, 'vendor/bin/phpunit', '--filter', $test.'$', $suite],
                base_path(), ['DB_DATABASE' => $schema, 'APP_KEY' => config('app.key'), 'CACHE_STORE' => 'array',
                    'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'], timeout: 120);
            $case->mustRun();
            echo "PASS $test\n";
        } finally {
            DB::statement("DROP DATABASE $schema");
        }
    }
    printf("PASS %d Smart DNS PHP feature tests on MySQL %s.\n", count($matches[1]), $version->version);
}

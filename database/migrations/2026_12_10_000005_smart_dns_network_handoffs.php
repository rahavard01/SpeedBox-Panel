<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $table = 'speedbox_smart_dns_networks';
        if (!Schema::hasTable($table)) {
            Schema::create($table, function (Blueprint $t) {
                $t->unsignedBigInteger('user_id')->primary();
                $t->string('address', 45);
                $t->json('hosts');
                $t->json('waiting');
                $t->char('generation', 32);
                $t->unsignedBigInteger('deadline')->index();
            });
        }
        // Keep legacy registrations and their ownership proofs intact. Select one
        // network for old dual-entry accounts before either entry can renew it.
        DB::table('v2_user as u')->join('speedbox_smart_dns_instances as s', 's.id', '=', 'u.smart_dns_instance_id')
            ->leftJoin('speedbox_smart_dns_instances as e', 'e.id', '=', 's.ingress_instance_id')
            ->leftJoin('speedbox_smart_dns_accounts as a', fn ($j) => $j->on('a.user_id', '=', 'u.id')->on('a.instance_id', '=', 's.id'))
            ->leftJoin('speedbox_smart_dns_ingress_accounts as b', fn ($j) => $j->on('b.user_id', '=', 'u.id')->on('b.instance_id', '=', 'e.id'))
            ->where('u.service_type', 'smartdns')->where(fn ($q) => $q->whereNotNull('a.source_ip')->orWhereNotNull('b.source_ip'))
            ->select('u.id', 'a.source_ip as primary_ip', 'b.source_ip as ingress_ip', 's.configuration', 's.dns_secondary', 's.doh_host', 'e.doh_host as edge_doh',
                's.owner_id', 's.managed_server_id', 'e.owner_id as edge_owner', 'e.managed_server_id as edge_server')
            ->chunkById(250, function ($rows) use ($table) {
                $records = [];
                foreach ($rows as $row) {
                    $config = json_decode($row->configuration ?? '{}', true);
                    $managed = !empty($config['managed_tunnel']);
                    $shared = $row->edge_owner && !empty($config['relay_address']) && $row->doh_host === $row->edge_doh;
                    $ip = ($managed || $shared) ? ($row->ingress_ip ?? $row->primary_ip) : ($row->primary_ip ?? $row->ingress_ip);
                    if (!$ip) continue;
                    $hosts = [$row->owner_id.':'.$row->managed_server_id];
                    if ($row->edge_owner && ($managed ? !$row->dns_secondary : $shared) && !$row->primary_ip) $hosts = [];
                    if ($row->edge_owner) $hosts[] = $row->edge_owner.':'.$row->edge_server;
                    $conflict = $row->primary_ip && $row->ingress_ip && $row->primary_ip !== $row->ingress_ip;
                    $records[] = ['user_id' => $row->id, 'address' => $ip, 'hosts' => json_encode(array_fill_keys($hosts, 0)),
                        'waiting' => json_encode($conflict ? $hosts : []), 'generation' => bin2hex(random_bytes(16)),
                        'deadline' => $conflict ? time() + 3610 : 0];
                }
                if ($records) DB::table($table)->insertOrIgnore($records);
            }, 'u.id', 'id');
    }

    public function down(): void
    {
        Schema::dropIfExists('speedbox_smart_dns_networks');
    }
};

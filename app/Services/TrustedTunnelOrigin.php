<?php

namespace App\Services;

use App\Models\{ManagedServer, ProxyServer, ServerTunnel};
use App\Support\WatTunnelRules;
use Illuminate\Support\Facades\Schema;

/** Keep identity policy tied to the committed, paired tunnel configuration. */
final class TrustedTunnelOrigin
{
    private const PRIVATE_PROXY_CARRIERS = ['tcp', 'tcpmux', 'wsmux', 'wssmux', 'stealth', 'quic', 'pck', 'kcp', 'naive', 'xhttp', 'reality', 'xdi', 'sudoku', 'ledger'];

    public static function udpOnlyBackpack(ServerTunnel $tunnel, ?array $settings = null): bool
    {
        return $tunnel->engine==='backpack' && ($tunnel->kind??'')==='reverse' && ($tunnel->orientation??'')==='normal'
            && (($tunnel->transport??'')==='udp' || (($settings ?? $tunnel->settings)['port_protocol'] ?? '') === 'udp');
    }
    public static function tcpSecurity(array $settings): string
    {
        $mode=array_key_exists('source_identity_tcp_security',$settings)?$settings['source_identity_tcp_security']:'tls';
        if(!is_string($mode)||!in_array($mode,['tls','hmac-stream-v1'],true))throw new \RuntimeException('حالت احراز اصالت TCP تونل معتبر نیست.');
        return $mode;
    }

    public static function upgrade(ServerTunnel $tunnel, array $settings): array
    {
        if ($tunnel->engine !== 'wattunnel') {
            $settings['preserve_client_ip']=$settings['preserve_client_ip']??$tunnel->settings['preserve_client_ip']??true;
            $preserve=self::preservesClientIp($settings);
            if(!array_key_exists('source_identity_tcp_security',$settings))$settings['source_identity_tcp_security']=array_key_exists('source_identity_tcp_security',$tunnel->settings)?self::tcpSecurity($tunnel->settings):'hmac-stream-v1';
            self::tcpSecurity($settings);
            $entries = $preserve ? self::entries($tunnel, $settings) : [];
            if ($tunnel->engine==='gost') {
                unset($settings['source_identity_gost_local'], $settings['source_identity_gost_peer']);
                if ($entries && ($settings['protocol']??'udp')!=='udp') {
                    $peer=self::numericEndpoint($settings['peer_host']??'');
                    $local=($settings['local_endpoint']??'') ?: ($tunnel->iran?->host??'');
                    $local=self::numericEndpoint($local, $peer);
                    if ($local && $peer) {
                        $settings['source_identity_gost_local']=$local;
                        $settings['source_identity_gost_peer']=$peer;
                    }
                }
            }
            $settings['source_identity_policy_version']=3;
            $settings['source_identity'] = $entries !== [];
            $settings['source_identity_targets'] = array_values(array_unique(array_column($entries, 'target_port')));
            // Keep the Origin UDP path when selecting a native TCP header.
            $settings['source_identity_mode'] = match (true) {
                self::privateProxy($tunnel, $settings, $entries), self::gostProxy($tunnel, $settings, $entries) => 'proxy-v2',
                self::routed($tunnel, $settings, $entries) => 'routed',
                default => 'origin',
            };
            if ($entries || $tunnel->engine==='gost') $settings['source_identity_port'] = app(TunnelOriginRemote::class)->allocate($tunnel, $settings, $entries);
            else unset($settings['source_identity_port']);
            $settings['source_identity_runtime_version']=3;
            $settings['source_identity_topology']=self::topology($tunnel,$settings);
            return $settings;
        }
        $settings['version'] = WatTunnelRules::VERSION;
        $settings['source_identity'] = (bool) ManagedServer::find($tunnel->foreign_server_id)?->machine_id;
        return $settings;
    }

    public static function topology(ServerTunnel $t,array $settings): string
    {
        if($t->engine!=='wattunnel' && !self::preservesClientIp($settings))return hash('sha256','source-identity-off');
        $server=ManagedServer::find($t->foreign_server_id);$nodes=[];
        if($server?->machine_id)foreach(ProxyServer::where('machine_id',$server->machine_id)->get() as $n)
            if(empty($n->parent_id)&&self::coversHost($server->host,$settings,(int)$n->server_port))$nodes[(int)$n->id]=[(int)$n->server_port,(bool)$n->enabled,(string)($n->type??'')];
        ksort($nodes,SORT_NUMERIC);return hash('sha256',json_encode($nodes,JSON_THROW_ON_ERROR));
    }

    private static function privateProxy(ServerTunnel $tunnel, array $settings, array $entries): bool
    {
        return $tunnel->engine === 'backpack'
            && ($tunnel->kind ?? '') === 'reverse'
            && ($tunnel->orientation ?? '') === 'normal'
            && in_array($tunnel->transport ?? '', self::PRIVATE_PROXY_CARRIERS, true)
            && ($settings['connection_mode'] ?? 'direct') === 'direct'
            && empty($settings['accept_udp'])
            && empty($settings['allowed_sources'])
            && $entries !== []
            && array_column($entries, 'public_port') === array_map('intval', array_column($settings['mappings'] ?? [], 'public_port'));
    }

    private static function numericEndpoint(string $host, ?string $peer=null): ?string
    {
        $family=$peer===null?0:(str_contains($peer,':')?FILTER_FLAG_IPV6:FILTER_FLAG_IPV4);
        if (filter_var($host,FILTER_VALIDATE_IP,$family)) return $host;
        if (!filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)) return null;
        $records=dns_get_record($host, match ($family) {
            FILTER_FLAG_IPV6 => DNS_AAAA,
            FILTER_FLAG_IPV4 => DNS_A,
            default => DNS_A|DNS_AAAA,
        });
        foreach ($records?:[] as $record) {
            $address=$record['ip']??$record['ipv6']??null;
            if ($address && filter_var($address,FILTER_VALIDATE_IP,$family)) return $address;
        }
        return null;
    }

    private static function gostProxy(ServerTunnel $tunnel, array $settings, array $entries): bool
    {
        if ($tunnel->engine!=='gost' || ($settings['version']??'')!=='3.3.3'
            || !in_array($settings['protocol']??'', ['tcp','both'], true) || empty($entries)
            || ($settings['connection_mode']??'direct')!=='direct'
            || !empty($settings['allowed_sources']) || !empty($settings['failover'])
            || !in_array($settings['transport']??'', ['tcp','grpc'], true)) return false;
        $local=$settings['source_identity_gost_local']??$settings['local_endpoint']??'';
        $peer=$settings['source_identity_gost_peer']??$settings['peer_host']??'';
        return filter_var($local,FILTER_VALIDATE_IP) && filter_var($peer,FILTER_VALIDATE_IP)
            && (str_contains($local,':')===str_contains($peer,':')) && $local!==$peer
            && array_column($entries,'public_port')===array_map('intval',array_column($settings['mappings']??[],'public_port'));
    }

    private static function routed(ServerTunnel $tunnel, array $settings, array $entries): bool
    {
        if (!$entries || ($settings['connection_mode'] ?? 'direct') !== 'direct' || !empty($settings['allowed_sources'])) return false;
        if ($tunnel->engine === 'gre') {
            return (int)($settings['gre_key'] ?? 0) > 0
                && ($settings['nat'] ?? 'none') === 'none'
                && empty($settings['failover'])
                && filter_var(explode('/', $settings['inner_foreign'] ?? '')[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                && filter_var(explode('/', $settings['inner_iran'] ?? '')[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
        }
        if ($tunnel->engine !== 'backpack') return false;
        if (($tunnel->kind ?? '') === 'reverse') {
            return ($tunnel->orientation ?? '') === 'swapped'
                && in_array($tunnel->transport, ['tcp','tcpmux','stealth','pck','ws','wss','wsmux','wssmux','kcp','quic','udp','xdi','sudoku','ledger'], true);
        }
        return ($tunnel->kind ?? '') === 'direct' && (in_array($tunnel->transport, ['xdi','sni','udp','quic'], true)
            || ($tunnel->orientation === 'normal' && in_array($tunnel->transport, ['pck','gre','ip6gre'], true)));
    }

    private static function routedEndpoints(ServerTunnel $tunnel, array $settings): array
    {
        if ($tunnel->engine === 'backpack') {
            $index = (int)$tunnel->subnet;
            $octet = intdiv($index * 4, 256);
            $first = ($index * 4) % 256 + 1;
            return ['interface'=>'sbp'.substr($tunnel->remote_name,3,11),
                'iran'=>"10.203.$octet.$first", 'foreign'=>"10.203.$octet.".($first + 1),
                'table'=>100000+$index, 'mark'=>0xB0000000+$index];
        }
        $index = (int)$tunnel->subnet;
        return ['interface'=>'', 'iran'=>explode('/', $settings['inner_iran'])[0], 'foreign'=>explode('/', $settings['inner_foreign'])[0],
            'table'=>200000+$index, 'mark'=>0xB0010000+$index];
    }

    public static function ports(array $settings): array
    {
        if (empty($settings['source_identity'])) return [];
        if (isset($settings['source_identity_targets'])) return array_values(array_map('intval', $settings['source_identity_targets']));
        $ports = [];
        foreach ($settings['mappings'] ?? [] as $map) {
            foreach (range((int) $map['target_port'], (int) ($map['target_end'] ?? $map['target_port'])) as $port) $ports[$port] = $port;
        }
        sort($ports, SORT_NUMERIC);
        return array_values($ports);
    }

    public static function required(ProxyServer $node): bool
    {
        if (!$node->machine_id || !Schema::hasTable('speedbox_tunnels')) return false;
        // Scope the host lookup to this policy evaluation. Multiple tunnels
        // may share a machine, but each must match its own destination host.
        $hosts = ManagedServer::where('machine_id', $node->machine_id)->pluck('host', 'id')->all();
        if (!$hosts) return false;
        $required=false;
        foreach (ServerTunnel::where('status', '!=', 'deleted')->whereIn('foreign_server_id', array_keys($hosts))->get() as $tunnel) {
            $settings = $tunnel->settings;
            if(!($settings['enabled']??true))continue;
            $host = $hosts[$tunnel->foreign_server_id];
            // A native loopback forward may share this node with authenticated
            // forwards. Registered connections still resolve through the broker;
            // only an explicitly opted-out route permits the legacy fallback.
            if($tunnel->engine!=='wattunnel' && !self::preservesClientIp($settings)
                && self::coversHost($host,$settings,(int)$node->server_port))return false;
            if (in_array((int) $node->server_port, self::ports($settings), true)) $required=true;
            // New nodes fail closed while their paired enrollment is queued.
            if(($settings['enabled']??true) && ($settings['source_identity_policy_version']??0)>=3
                && self::coversHost($host,$settings,(int)$node->server_port))$required=true;
        }
        return $required;
    }

    public static function preservesClientIp(array $settings): bool
    {
        $value=$settings['preserve_client_ip']??true;
        if(!is_bool($value))throw new \RuntimeException('وضعیت حفظ آی‌پی واقعی معتبر نیست.');
        return $value;
    }

    /** Node policy also changes when an ordinary forward replaces an adapter. */
    public static function policyPorts(ServerTunnel $t,array $settings): array
    {
        $server=ManagedServer::find($t->foreign_server_id);$ports=[];
        if($server?->machine_id)foreach(ProxyServer::where('machine_id',$server->machine_id)->get() as $node)
            if(empty($node->parent_id) && self::coversHost($server->host,$settings,(int)$node->server_port))$ports[]=(int)$node->server_port;
        $ports=array_values(array_unique($ports));sort($ports,SORT_NUMERIC);return $ports;
    }

    public static function covers(ServerTunnel $tunnel,array $settings,int $port): bool
    {
        $server = ManagedServer::find($tunnel->foreign_server_id);
        return $server?->machine_id && self::coversHost($server->host, $settings, $port);
    }

    private static function coversHost(string $host, array $settings, int $port): bool
    {
        $local=['127.0.0.1','localhost','::1',$host,explode('/',$settings['inner_foreign']??'')[0]];
        foreach($settings['mappings']??[] as $m){
            $length=(int)($m['public_end']??$m['public_port'])-(int)$m['public_port'];
            foreach($m['destinations']??[['address'=>$host,'port'=>$m['target_port']]] as $d)
                if(in_array($d['address'],$local,true)&&$port>=(int)$d['port']&&$port<=(int)$d['port']+$length)return true;
            if(empty($m['destinations'])&&$port>=(int)$m['target_port']&&$port<=(int)$m['target_port']+$length)return true;
        }
        return false;
    }

    /** Only destinations actually owned by this pair's node agent are aliases. */
    public static function entries(ServerTunnel $tunnel, array $settings): array
    {
        $server = ManagedServer::find($tunnel->foreign_server_id);
        if (!$server?->machine_id) return [];
        $ports = ProxyServer::where('machine_id', $server->machine_id)
            ->where(fn($q) => $q->whereNull('parent_id')->orWhere('parent_id', 0))->pluck('server_port')->map(fn($v)=>(int)$v)->all();
        $local = ['127.0.0.1', 'localhost', '::1', $server->host, explode('/', $settings['inner_foreign'] ?? '')[0]];
        $entries=[];
        foreach ($settings['mappings'] ?? [] as $map) {
            $destinations=$map['destinations'] ?? [];
            if ($destinations && (count($destinations)!==1 || !in_array($destinations[0]['address'],$local,true))) {
                $length=(int)($map['public_end']??$map['public_port'])-(int)$map['public_port'];
                foreach($destinations as $d)foreach($ports as $p)if(in_array($d['address'],$local,true) && $p>=(int)$d['port']&&$p<=(int)$d['port']+$length)
                    throw new \RuntimeException('مسیر چندمقصدیِ نود برای بازیابی آی‌پی پشتیبانی نمی‌شود؛ مقصد نود را در مسیر جدا تنظیم کنید. تنظیمات فعلی تغییر نکرد.');
                continue;
            }
            $target=(int)($destinations[0]['port'] ?? $map['target_port']);
            for($n=0;$n<=(int)($map['public_end']??$map['public_port'])-(int)$map['public_port'];$n++)
                if(in_array($target+$n,$ports,true))$entries[]=['public_port'=>(int)$map['public_port']+$n,'target_port'=>$target+$n];
        }
        return $entries;
    }

    public static function plan(ServerTunnel $tunnel, array $settings, string $side): ?array
    {
        if ($tunnel->engine==='wattunnel' || (empty($settings['source_identity'])&&$tunnel->engine!=='gost')) return null;
        if(empty($settings['source_identity_port']) && empty($settings['source_identity']))return null;
        $entries=self::preservesClientIp($settings)?self::entries($tunnel,$settings):[];
        if((!$entries && $tunnel->engine!=='gost') || empty($settings['source_identity_port']))throw new \RuntimeException('تنظیمات بازیابی آی‌پی واقعی نیازمند اعمال مجدد است.');
        $udpOnly=self::udpOnlyBackpack($tunnel, $settings);
        $protocol=$tunnel->engine==='backpack'?($udpOnly?'udp':'tcp'):($settings['protocol']??'tcp');
        $port=(int)$settings['source_identity_port'];
        $inner=explode('/',(string)($settings['inner_foreign']??''))[0];
        if($tunnel->engine==='gre' && !filter_var($inner,FILTER_VALIDATE_IP))throw new \RuntimeException('آدرس داخلی GRE برای بازیابی مبدأ معتبر نیست.');
        $old=$tunnel->settings;
        $selected=$settings['source_identity_mode']??'origin';
        $mode=match(true) {
            $selected==='proxy-v2' && (self::privateProxy($tunnel,$settings,$entries)||self::gostProxy($tunnel,$settings,$entries)) => 'proxy-v2',
            $selected==='routed' && self::routed($tunnel,$settings,$entries) => 'routed',
            default => 'origin',
        };
        $staged=$mode==='proxy-v2' || ($old['source_identity_mode']??'origin')!==$mode
            || empty($old['source_identity']) || !($old['enabled']??true)
            || self::ports($old)!==self::ports($settings) || empty($old['source_identity_port'])
            || self::tcpSecurity($old)!==self::tcpSecurity($settings);
        $server=ManagedServer::find($tunnel->foreign_server_id);$probe=[];
        if($server?->machine_id)foreach(ProxyServer::where('machine_id',$server->machine_id)->get() as $node)
            if(empty($node->parent_id)&&$node->enabled&&!in_array($node->type??'',['hysteria','tuic'],true)&&in_array((int)$node->server_port,array_column($entries,'target_port'),true))$probe[]=(int)$node->server_port;
        return ['version'=>2,'side'=>$side,'port'=>$port,'secret'=>$tunnel->secret,'entries'=>$entries,'mode'=>$mode,
            ...($mode==='proxy-v2' && $tunnel->engine==='backpack' ? ['proxy_receiver'=>'go'] : []),
            ...($mode==='proxy-v2' && $tunnel->engine==='gost' ? ['gost_proxy'=>[
                'iran'=>$settings['source_identity_gost_local']??$settings['local_endpoint'],
                'foreign'=>$settings['source_identity_gost_peer']??$settings['peer_host'],
                'peer_guard'=>true,'transport'=>$settings['transport'],
                'carrier_port'=>$settings['transport']==='grpc'?(int)$settings['tunnel_port']:$port]] : []),
            ...($mode==='routed'?['routed'=>self::routedEndpoints($tunnel,$settings)]:[]),
            'tcp_security'=>self::tcpSecurity($settings),
            'probe_targets'=>array_values(array_unique($probe)),
            'health_only'=>$entries===[],
            'staged'=>$staged,
            'tcp'=>$protocol!=='udp','udp'=>$tunnel->engine==='backpack'?($udpOnly||(bool)($settings['accept_udp']??false)):$protocol!=='tcp',
            'backend'=>$tunnel->engine==='gre'?((str_contains($inner,':')?'['.$inner.']':$inner).':'.$port):'127.0.0.1:'.$port,
            'allowed'=>$settings['allowed_sources']??[], 'mark'=>$tunnel->engine==='gre'?((int)$tunnel->subnet<<12)+4095:0];
    }
}

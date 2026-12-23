<?php
/** Pure ORM fixture around the production policy; no server or database writes. */
namespace {
    final class Rows implements \IteratorAggregate {
        public function __construct(public array $rows){}
        public function map($fn){return new self(array_map($fn,$this->rows));}
        public function all(){return $this->rows;}
        public function getIterator(): \Traversable{return new \ArrayIterator($this->rows);}
    }
    final class Query {
        private array $tests=[];
        public function __construct(private array $rows){}
        public function where($field,$op=null,$value=null){
            if($field instanceof \Closure){$q=new self([]);$field($q);$this->tests[]=['and',fn($r)=>$q->matches($r)];return $this;}
            if(func_num_args()===2){$value=$op;$op='=';}
            $this->tests[]=['and',fn($r)=>$op==='!='?($r->$field??null)!=$value:($r->$field??null)==$value];return $this;
        }
        public function whereNull($field){$this->tests[]=['and',fn($r)=>($r->$field??null)===null];return $this;}
        public function orWhere($field,$value){$this->tests[]=['or',fn($r)=>($r->$field??null)==$value];return $this;}
        public function whereIn($field,$values){$values=$values instanceof Rows?$values->all():$values;$this->tests[]=['and',fn($r)=>in_array($r->$field??null,$values,true)];return $this;}
        private function matches($row){$out=true;foreach($this->tests as [$op,$fn])$out=$op==='or'?($out||$fn($row)):($out&&$fn($row));return $out;}
        public function get(){return new Rows(array_values(array_filter($this->rows,fn($r)=>$this->matches($r))));}
        public function pluck($field,$key=null){
            if($key===null)return $this->get()->map(fn($r)=>$r->$field);
            $values=[];
            foreach($this->get() as $row)$values[$row->$key]=$row->$field;
            return new Rows($values);
        }
    }
    function app($class){return new $class;}
    $checks=0;
    function check($value,$message){global $checks;if(!$value)throw new \RuntimeException($message);$checks++;}
}
namespace Illuminate\Support\Facades {final class Schema {public static function hasTable($t){return true;}}}
namespace App\Support {final class WatTunnelRules {const VERSION='wat-current-fixture';}}
namespace App\Models {
    class Model {
        public static array $rows=[];
        public function __construct(array $row){foreach($row as $k=>$v)$this->$k=$v;}
        public static function where(...$args){return (new \Query(static::$rows))->where(...$args);}
        public static function whereIn(...$args){return (new \Query(static::$rows))->whereIn(...$args);}
    }
    #[\AllowDynamicProperties] final class ManagedServer extends Model {
        public static array $rows=[];
        public static int $findCalls=0;
        public static function find($id){self::$findCalls++;foreach(self::$rows as $r)if($r->id===$id)return $r;return null;}
    }
    #[\AllowDynamicProperties] final class ProxyServer extends Model {public static array $rows=[];}
    #[\AllowDynamicProperties] final class ServerTunnel extends Model {public static array $rows=[];}
}
namespace App\Services {final class TunnelOriginRemote {public function allocate($t,$s,$e){return $s['source_identity_port']??25001;}}}
namespace {
    require dirname(__DIR__,2).'/app/Services/TrustedTunnelOrigin.php';
    use App\Models\{ManagedServer,ProxyServer,ServerTunnel};
    use App\Services\TrustedTunnelOrigin as Origin;
    ManagedServer::$rows=[new ManagedServer(['id'=>1,'machine_id'=>1,'host'=>'192.0.2.1']),new ManagedServer(['id'=>15,'machine_id'=>15,'host'=>'192.0.2.2'])];
    ProxyServer::$rows=[new ProxyServer(['id'=>8,'machine_id'=>15,'enabled'=>true,'parent_id'=>null,'server_port'=>7798]),new ProxyServer(['id'=>9,'machine_id'=>15,'enabled'=>true,'parent_id'=>8,'server_port'=>7799]),new ProxyServer(['id'=>10,'machine_id'=>15,'enabled'=>false,'parent_id'=>null,'server_port'=>7800])];
    $base=['enabled'=>true,'accept_udp'=>true,'inner_foreign'=>'10.226.0.2/30','mappings'=>[['public_port'=>7798,'target_port'=>7798],['public_port'=>8443,'target_port'=>443]]];
    foreach(['backpack','gost','gre','wattunnel'] as $engine){
        $t=new ServerTunnel(['id'=>3,'engine'=>$engine,'foreign_server_id'=>15,'iran_server_id'=>1,'remote_name'=>'sb-'.str_repeat('a',32),'secret'=>str_repeat('b',64),'subnet'=>33000,'status'=>'connected','settings'=>$base]);ServerTunnel::$rows=[$t];
        $settings=Origin::upgrade($t,$base);check($settings['source_identity']===true,"$engine enables identity");
        $node=ProxyServer::$rows[0];check(!Origin::required($node),"$engine uncommitted plan does not alter admission");
        if($engine==='wattunnel'){check(Origin::plan($t,$settings,'iran')===null,'Wat keeps its native broker wire format');check(Origin::ports($settings)===[443,7798],'Wat target coverage unchanged');}
        else {
            check(Origin::ports($settings)===[7798],"$engine ignores non-node targets");
            foreach(['iran','foreign'] as $side){$p=Origin::plan($t,[...$settings,'protocol'=>'both','inner_foreign'=>'2001:db8::2/126'],$side);check($p['side']===$side&&$p['tcp']&&$p['udp'],"$engine dual-protocol plan");check($p['entries']===[['public_port'=>7798,'target_port'=>7798]],"$engine whitelist");check($p['staged']===true,"$engine remains staged before policy reload");}
        }
        $t->settings=$settings;check(Origin::required($node),"$engine committed node requires origin");
        $unmapped=new ProxyServer(['machine_id'=>15,'server_port'=>2044]);check(!Origin::required($unmapped),"$engine leaves unrelated direct node unchanged");
        $t->settings=[...$settings,'enabled'=>false];check(!Origin::required($node),"$engine stopped mapping has no active alias policy");
        $t->settings=$settings;
        if($engine!=='wattunnel'){check(Origin::plan($t,$settings,'iran')['staged']===false,"$engine existing policy does not require disruptive reload");$paused=[...$settings,'enabled'=>false];$t->settings=$paused;check(Origin::plan($t,$settings,'iran')['staged']===true,"$engine start reloads previously disabled origin policy");}
    }
    $t->engine='backpack';$t->settings=$base;
    $settings=[...$base,'mappings'=>[['public_port'=>7797,'public_end'=>7800,'target_port'=>7797,'target_end'=>7800]]];
    check(Origin::entries($t,$settings)===[['public_port'=>7798,'target_port'=>7798],['public_port'=>7800,'target_port'=>7800]],'child aliases are excluded; disabled nodes keep protection for later re-enable');
    $t->engine='gost';$settings['mappings']=[['public_port'=>7798,'target_port'=>7798,'destinations'=>[['address'=>'192.0.2.2','port'=>7798],['address'=>'192.0.2.3','port'=>7798]]]];
    try{Origin::entries($t,$settings);throw new \RuntimeException('mixed managed targets were silently rewritten');}catch(\RuntimeException $e){check(str_contains($e->getMessage(),'چندمقصدی'),'mixed route fails before any deployment');}
    $settings['mappings'][0]=['public_port'=>7797,'public_end'=>7799,'target_port'=>7797,'target_end'=>7799,'destinations'=>[['address'=>'192.0.2.2','port'=>7797],['address'=>'192.0.2.9','port'=>8444]]];
    try{Origin::entries($t,$settings);throw new \RuntimeException('range offset escaped guard');}catch(\RuntimeException $e){check(str_contains($e->getMessage(),'چندمقصدی'),'mixed range offset is guarded');}
    $t->engine='backpack';$t->kind='reverse';$t->transport='udp';$t->orientation='normal';$t->settings=$base;
    $up=Origin::upgrade($t,$base);$p=Origin::plan($t,[...$up,'accept_udp'=>false],'iran');check(!$p['tcp']&&$p['udp'],'normal reverse UDP-only never requires TCP or an optional UDP flag');
    $t->orientation='swapped';check(Origin::plan($t,$up,'iran')['tcp'],'swapped UDP carrier still transports inner TCP');
    $settings=[...$base,'mappings'=>[['public_port'=>7798,'public_end'=>7801,'target_port'=>7798,'target_end'=>7801]]];$t->settings=Origin::upgrade($t,$settings);ServerTunnel::$rows=[$t];$before=$t->settings['source_identity_topology'];
    $new=new ProxyServer(['id'=>11,'machine_id'=>15,'enabled'=>true,'parent_id'=>null,'server_port'=>7801]);ProxyServer::$rows[]=$new;
    check(Origin::required($new),'new node in old range fails closed before paired enrollment');
    check(Origin::topology($t,$settings)!==$before,'new node changes enrollment signature');
    $new->enabled=false;$disabled=Origin::topology($t,$settings);$new->enabled=true;check(Origin::topology($t,$settings)!==$disabled,'enablement changes enrollment signature');
    $before=Origin::topology($t,$settings);$new->type='hysteria';check(Origin::topology($t,$settings)!==$before,'protocol change updates health enrollment');$p=Origin::plan($t,$t->settings,'foreign');check(!in_array(7801,$p['probe_targets'],true),'UDP-only node does not require TCP listener');check(in_array(7801,array_column($p['entries'],'target_port'),true),'UDP-only node retains origin protection');
    $t->engine='gost';$empty=[...$base,'mappings'=>[['public_port'=>8443,'target_port'=>443]]];$up=Origin::upgrade($t,$empty);$p=Origin::plan($t,$up,'foreign');check(!$up['source_identity']&&$p['health_only']&&$p['entries']===[],'unmanaged GOST gets authenticated health without node origin policy');
    $t->engine='backpack';$t->kind='direct';$t->transport='pck';
    $t->settings=Origin::upgrade($t,[...$base,'source_identity_tcp_security'=>'tls']);
    $legacy=$t->settings;unset($legacy['source_identity_tcp_security']);
    check(Origin::tcpSecurity($legacy)==='tls','legacy plans default to TLS');
    $t->settings=$legacy;$upgraded=Origin::upgrade($t,$base);check($upgraded['source_identity_tcp_security']==='hmac-stream-v1','legacy tunnel switches during paired apply only');
    check(Origin::plan($t,$upgraded,'iran')['staged'],'legacy TLS to HMAC transition stages ingress');
    $t->settings=[...$legacy,'source_identity_tcp_security'=>'tls'];
    $next=Origin::upgrade($t,[...$t->settings,'source_identity_tcp_security'=>'hmac-stream-v1']);
    foreach(['iran','foreign'] as $side){$p=Origin::plan($t,$next,$side);check($p['tcp_security']==='hmac-stream-v1',"$side receives the selected security mode");check($p['staged'],'mode change stages ingress before authenticated probe');}
    $t->settings=$next;
    $preserved=Origin::upgrade($t,$base);check($preserved['source_identity_tcp_security']==='hmac-stream-v1','ordinary edits preserve the selected mode');
    $back=Origin::upgrade($t,[...$next,'source_identity_tcp_security'=>'tls']);
    check(Origin::plan($t,$back,'iran')['staged'],'returning to TLS also stages ingress');
    foreach(['plain','',null,false,[]] as $bad){$rejected=false;try{Origin::upgrade($t,[...$next,'source_identity_tcp_security'=>$bad]);}catch(\RuntimeException){$rejected=true;}check($rejected,'invalid mode cannot silently downgrade');}
    // Explicit opt-out survives edits and removes only managed identity routes.
    foreach(['backpack','gost','gre'] as $engine){
        $t->engine=$engine;$t->kind='reverse';$t->transport='tcp';$t->orientation='normal';$t->settings=$base;
        $off=Origin::upgrade($t,[...$base,'preserve_client_ip'=>false]);
        check($off['preserve_client_ip']===false && !$off['source_identity'] && Origin::ports($off)===[],"$engine opt-out has no registered node ports");
        foreach(['iran','foreign'] as $side){
            $p=Origin::plan($t,$off,$side);
            check($engine==='gost' ? ($p['health_only'] && $p['entries']===[] && $p['probe_targets']===[]) : $p===null,"$engine off uses native data path on $side");
        }
        $t->settings=$off;ServerTunnel::$rows=[$t];
        check(!Origin::required(ProxyServer::$rows[0]),"$engine opt-out allows ordinary node forwarding");
        $again=Origin::upgrade($t,$base);check(!$again['preserve_client_ip'] && !$again['source_identity'],"$engine edits do not silently re-enable identity");
        $on=Origin::upgrade($t,[...$off,'preserve_client_ip'=>true]);
        check($on['source_identity'] && Origin::plan($t,$on,'iran')['staged'],"$engine re-enable stages authenticated ingress");
        $t->settings=$off;$signature=Origin::topology($t,$off);
        $extra=new ProxyServer(['id'=>99,'machine_id'=>15,'enabled'=>true,'parent_id'=>null,'server_port'=>2044]);ProxyServer::$rows[]=$extra;
        check(Origin::topology($t,$off)===$signature,"$engine off does not trigger identity enrollment when nodes change");array_pop(ProxyServer::$rows);
    }
    $t->engine='backpack';$t->settings=Origin::upgrade($t,[...$base,'preserve_client_ip'=>true]);
    $native=clone $t;$native->id=22;$native->settings=Origin::upgrade($native,[...$base,'preserve_client_ip'=>false]);
    foreach([[$t,$native],[$native,$t]] as $rows){ServerTunnel::$rows=$rows;check(!Origin::required(ProxyServer::$rows[0]),'mixed native and registered routes allow native fallback regardless of query order');}
    $native->settings['enabled']=false;ServerTunnel::$rows=[$t,$native];check(Origin::required(ProxyServer::$rows[0]),'stopped native route does not relax another active identity route');
    $native->settings['enabled']=true;$native->settings['mappings']=[['public_port'=>9999,'target_port'=>9999]];
    check(Origin::required(ProxyServer::$rows[0]),'unrelated native route cannot relax this node port');
    // Distinct managed hosts on one machine must not share destination matches.
    $savedTunnels=ServerTunnel::$rows;
    $extraHost=new ManagedServer(['id'=>45,'machine_id'=>15,'host'=>'192.0.2.45']);
    ManagedServer::$rows[]=$extraHost;
    $paired=clone $t;
    $paired->foreign_server_id=45;
    $paired->settings=['enabled'=>true,'source_identity_policy_version'=>3,'mappings'=>[
        ['public_port'=>9000,'target_port'=>7798,'destinations'=>[['address'=>'192.0.2.45','port'=>7798]]],
    ]];
    $unrelated=clone $paired;
    $unrelated->foreign_server_id=15;
    $unrelated->settings=[...$paired->settings,'preserve_client_ip'=>false];
    ServerTunnel::$rows=[$unrelated,$paired];
    ManagedServer::$findCalls=0;
    check(Origin::required(ProxyServer::$rows[0]),'each mapping uses its own managed host');
    check(ManagedServer::$findCalls===0,'policy does not look up individual tunnel hosts');
    check(Origin::policyPorts($paired,$paired->settings)===[7798],'port coverage uses destination host');
    Origin::topology($paired,$paired->settings);
    check(ManagedServer::$findCalls===2,'ports and topology each fetch the destination once');
    $extraHost->host='192.0.2.46';
    check(!Origin::required(ProxyServer::$rows[0]),'next policy evaluation sees changed hosts');
    array_pop(ManagedServer::$rows);
    ServerTunnel::$rows=$savedTunnels;
    $t->engine='wattunnel';$wat=Origin::upgrade($t,[...$base,'preserve_client_ip'=>false]);check($wat['source_identity'] && Origin::plan($t,$wat,'iran')===null,'WatTunnel behavior is independent of this opt-out');
    foreach(['false',0,1,[]] as $bad){$t->engine='backpack';$rejected=false;try{Origin::upgrade($t,[...$base,'preserve_client_ip'=>$bad]);}catch(\RuntimeException){$rejected=true;}check($rejected,'non-boolean internal opt-out is rejected');}
    $t->engine='backpack';$t->kind='reverse';$t->transport='stealth';$t->orientation='normal';$t->settings=$base;
    $tcp=[...$base,'accept_udp'=>false,'mappings'=>[$base['mappings'][0]]];
    foreach(['stealth','quic','pck','kcp','naive','xhttp','reality'] as $carrier){
        $t->transport=$carrier;
        $chosen=Origin::upgrade($t,$tcp);
        check($chosen['source_identity_mode']==='proxy-v2',"$carrier opts into the private header for managed TCP");
        foreach(['iran','foreign'] as $side){
            $plan=Origin::plan($t,$chosen,$side);
            check($plan['mode']==='proxy-v2' && $plan['staged'] && $plan['tcp'] && !$plan['udp'],"$carrier $side stages the private TCP path");
        }
        $t->settings=$chosen;
        check(Origin::plan($t,[...$chosen,'source_identity_mode'=>'origin'],'iran')['staged'],"$carrier fallback stages the adapter before activation");
        $t->settings=$base;
    }
    foreach([
        [...$tcp,'accept_udp'=>true],
        [...$tcp,'connection_mode'=>'cdn'],
        [...$tcp,'allowed_sources'=>['198.18.0.0/15']],
        [...$tcp,'mappings'=>$base['mappings']],
        [...$tcp,'preserve_client_ip'=>false],
    ] as $fallback){
        check(Origin::upgrade($t,$fallback)['source_identity_mode']==='origin','incompatible mapping stays on Origin');
    }
    $t->orientation='swapped';
    check(Origin::upgrade($t,$tcp)['source_identity_mode']==='origin','swapped path retains Origin');
    $t->orientation='normal';$t->transport='tcp';
    check(Origin::upgrade($t,$tcp)['source_identity_mode']==='proxy-v2','ordinary TCP selects native PROXY');
    $t->subnet=3000;
    $t->orientation='swapped';
    foreach(['tcp','tcpmux','stealth','pck','ws','wss','wsmux','wssmux','kcp','quic','udp'] as $carrier){
        $t->transport=$carrier;$chosen=Origin::upgrade($t,$base);
        $p=Origin::plan($t,$chosen,'foreign');
        check($p['mode']==='routed' && $p['tcp'] && $p['udp'],"$carrier swapped uses routed TCP and UDP");
    }
    $t->kind='direct';
    foreach(['xdi','sni','udp','quic','pck','gre','ip6gre','paqet'] as $carrier){
        $t->transport=$carrier;
        foreach(['normal','swapped'] as $orientation){
            $t->orientation=$orientation;
            $expected=$carrier==='paqet'||($orientation==='swapped'&&in_array($carrier,['pck','gre','ip6gre'],true))?'origin':'routed';
            check(Origin::upgrade($t,$base)['source_identity_mode']===$expected,"$carrier direct $orientation selects $expected");
        }
    }
    $t->engine='gre';$t->subnet=33000;
    $gre=[...$base,'gre_key'=>123,'inner_iran'=>'10.226.0.1/30','protocol'=>'both','nat'=>'none'];
    foreach(['gre','gretap','ip6gre','ip6gretap'] as $carrier){
        $t->transport=$carrier;
        $p=Origin::plan($t,Origin::upgrade($t,$gre),'iran');
        check($p['mode']==='routed' && $p['routed']['foreign']==='10.226.0.2',"$carrier routes over the configured inner addresses");
    }
    foreach(['snat','masquerade'] as $nat){
        check(Origin::upgrade($t,[...$gre,'nat'=>$nat])['source_identity_mode']==='origin',"$nat retains authenticated source metadata");
    }
    $t->engine='backpack';$t->kind='reverse';$t->transport='tcpmux';$t->orientation='normal';
    $protected=Origin::upgrade($t,[...$tcp,'peer_host'=>'10.78.0.1','tunnel_port'=>9443]);
    $selected=Origin::plan($t,$protected,'foreign');
    check($selected['mode']==='proxy-v2' && !isset($selected['proxy_wireguard'])
        && !$selected['udp'],'TCPMux does not require the WireGuard path');
    $t->engine='gost';
    $gost=[...$tcp,'version'=>'3.3.3','local_endpoint'=>'10.78.0.1','peer_host'=>'10.78.0.2','tunnel_port'=>9444];
    foreach(['tcp','grpc'] as $transport) {
        foreach (['tcp','both','udp'] as $protocol) {
            $choice=Origin::upgrade($t,[...$gost,'protocol'=>$protocol,'transport'=>$transport]);
            $p=Origin::plan($t,$choice,'iran');
            check($p['mode']===($protocol==='udp'?'origin':'proxy-v2'),"GOST $transport $protocol chooses the matching identity path");
            check($p['udp']===($protocol!=='tcp'),"GOST $transport $protocol keeps UDP support");
        }
    }
    $ordinary=Origin::upgrade($t,[...$gost,'transport'=>'tcp','protocol'=>'tcp','peer_host'=>'203.0.113.20']);
    check($ordinary['source_identity_mode']==='proxy-v2','GOST on a public peer selects native PROXY');
    echo "TUNNEL ORIGIN PLAN: $checks checks passed\n";
}

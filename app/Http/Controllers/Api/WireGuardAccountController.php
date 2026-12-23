<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\{WireGuardInstance,WireGuardPeer};
use App\Services\{PanelAccountOwnership,WireGuardService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
final class WireGuardAccountController extends Controller {
    private function account(Request $r,int $id,bool $lock=false): object {
        $q=DB::table('v2_user')->where('id',$id)->where('service_type','wireguard');
        if((int)$r->user()->role!==1) {abort_if(trim((string)$r->user()->code)==='',403);PanelAccountOwnership::scope($q,(string)$r->user()->code);}
        if ($lock) $q->lockForUpdate();
        $u=$q->first();abort_unless($u,404);return $u;
    }
    public function index(Request $r,int $id) {
        $u=$this->account($r,$id);
        $countries = \App\Services\VpnCountries::names($u);
        if ($countries && !$r->has('country')) {
            return response()->json(['data'=>[], 'countries'=>(object)$countries])->header('Cache-Control','private, no-store');
        }
        if ($r->has('country')) $u = \App\Services\VpnCountries::choose($u, $r->integer('country'));
        $service=app(WireGuardService::class);
        $peers=$service->profiles($u)->map(function($peer)use($service,$u){
            return ['id'=>$peer->id,'name'=>'دستگاه '.$service->profileNumber($peer),'enabled'=>true,'filename'=>$service->filename($u,$peer)];
        });
        return response()->json(['data'=>$peers,'service_type'=>$u->service_type])->header('Cache-Control','no-store');
    }
    public function create(Request $r,int $id) {
        $d=$r->validate(['name'=>'required|string|max:80']);
        $p=DB::transaction(function()use($r,$id,$d){$u=$this->account($r,$id,true);$i=WireGuardInstance::whereKey($u->wireguard_instance_id)->lockForUpdate()->firstOrFail();return app(WireGuardService::class)->newPeer($i,$u,$d['name']);});
        \App\Jobs\SyncWireGuard::dispatch($p->instance_id);
        return response()->json(['data'=>$p]);
    }
    public function update(Request $r,int $id,int $peer) {
        $d=$r->validate(['enabled'=>'required|boolean']);
        $p=DB::transaction(function()use($r,$id,$peer,$d){
            $u=$this->account($r,$id,true);
            WireGuardInstance::whereKey($u->wireguard_instance_id)->lockForUpdate()->firstOrFail();
            $p=WireGuardPeer::where('user_id',$id)->where('instance_id',$u->wireguard_instance_id)->findOrFail($peer);
            if ($d['enabled']) abort_if(app(WireGuardService::class)->profileNumber($p)>max(1,min(16,(int)$u->device_limit)),422,'پروفایل خارج از ظرفیت فعلی حساب است.');
            $p->update($d);return $p;
        });\App\Jobs\SyncWireGuard::dispatch($p->instance_id);
        return response()->json(['data'=>$p]);
    }
    public function config(Request $r,int $id,int $peer) {
        $u=$this->account($r,$id);$p=WireGuardPeer::where('user_id',$id)->findOrFail($peer);
        return response(app(WireGuardService::class)->config($u,$p))->header('Content-Type','application/x-wireguard-profile')->header('Content-Disposition','attachment; filename="'.app(WireGuardService::class)->filename($u,$p).'"')->header('Cache-Control','no-store')->header('X-Content-Type-Options','nosniff');
    }
}

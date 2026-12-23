<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OpenVpnProfile;
use App\Services\{AccountIdentityOperations, OpenVpnService, PanelAccountOwnership};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class OpenVpnAccountController extends Controller
{
    private function account(Request $request, int $id): object
    {
        $query = DB::table('v2_user')->where('id',$id)->where('service_type','openvpn');
        if ((int)$request->user()->role !== 1) {
            $code = trim((string)$request->user()->code);
            abort_if($code === '',403);
            PanelAccountOwnership::scope($query,$code);
        }
        abort_unless($user = $query->first(),404);
        return $user;
    }

    public function index(Request $request, int $id, OpenVpnService $service)
    {
        $user = $this->account($request,$id);
        $countries = \App\Services\VpnCountries::names($user);
        if ($countries && !$request->has('country')) {
            return response()->json(['data'=>[], 'countries'=>(object)$countries])->header('Cache-Control','private, no-store');
        }
        if ($request->has('country')) $user = \App\Services\VpnCountries::choose($user, $request->integer('country'));
        return response()->json(['data'=>$service->profiles($user)->map(fn ($p)=>[
            'id'=>$p->id,'device'=>$p->device,'filename'=>$service->filename($user,$p),
        ])])->header('Cache-Control','no-store');
    }

    public function download(Request $request, int $id, int $profile, OpenVpnService $service)
    {
        return $service->profileFile($this->account($request,$id),OpenVpnProfile::where('user_id',$id)->findOrFail($profile));
    }

    public function rotate(Request $request, int $id, int $profile, OpenVpnService $service)
    {
        $user = $this->account($request,$id);
        $service->rotate($user,$profile);
        AccountIdentityOperations::audit($user,$request->user(),'rotate_openvpn_profile',[]);
        return response()->json(['message'=>'فایل جدید صادر شد و فایل قبلی باطل شد.']);
    }
}

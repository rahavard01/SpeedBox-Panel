<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\{OutlineService, PanelAccountOwnership};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class OutlineAccountController extends Controller
{
    public function show(Request $request, int $id, OutlineService $service)
    {
        $accounts = DB::table('v2_user')->where('id', $id)->where('service_type', 'outline');
        if ((int) $request->user()->role !== 1) {
            $code = trim((string) $request->user()->code);
            abort_if($code === '', 403);
            PanelAccountOwnership::scope($accounts, $code);
        }
        $user = $accounts->first();
        abort_unless($user, 404);
        $countries = \App\Services\VpnCountries::names($user);
        if ($countries && !$request->has('country')) {
            return response()->json(['data'=>[], 'countries'=>(object)$countries])->header('Cache-Control','private, no-store');
        }
        if ($request->has('country')) $user = \App\Services\VpnCountries::choose($user, $request->integer('country'));
        return response()->json(['data' => $service->credentials($user)])->header('Cache-Control', 'private, no-store');
    }

    public function key(string $token, int $device, OutlineService $service)
    {
        $user = DB::table('v2_user')->where('token', $token)->where('service_type', 'outline')->first();
        abort_unless($user, 404);
        if (request()->has('country')) $user = \App\Services\VpnCountries::choose($user,request()->integer('country'));
        return response()->json($service->key($user, $device))->withHeaders([
            'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        ]);
    }
}

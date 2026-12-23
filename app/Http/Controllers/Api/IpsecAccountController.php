<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\IpsecInstance;
use App\Services\{AccountIdentityOperations, IpsecService, PanelAccountOwnership};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class IpsecAccountController extends Controller
{
    public function show(Request $request, int $id, IpsecService $service)
    {
        return $this->response($service->credentials($this->account($request, $id)));
    }

    public function rotate(Request $request, int $id, IpsecService $service)
    {
        $password = $request->validate(['password' => ['required', 'string', 'min:4',
            static function ($attribute, $value, $fail) {
                if (is_string($value) && (strlen($value) > 72 || str_contains($value, "\0"))) {
                    $fail('رمز عبور باید حداکثر ۷۲ بایت و بدون نویسهٔ تهی باشد.');
                }
            },
        ]])['password'];
        $credentials = DB::transaction(function () use ($request, $id, $service, $password) {
            $account = $this->account($request, $id, true);
            abort_unless($account->ipsec_instance_id, 422, 'دروازهٔ اشتراک در دسترس نیست.');
            $service->rotate($account, $password);
            AccountIdentityOperations::audit($account, $request->user(), 'change_ipsec_password', []);
            return $service->credentials($account);
        }, 3);
        return $this->response($credentials);
    }

    private function response(?array $credentials)
    {
        return response()->json(['data' => $credentials])->header('Cache-Control', 'private, no-store');
    }

    private function account(Request $request, int $id, bool $lock = false): object
    {
        $query = DB::table('v2_user')->where('id', $id)->whereIn('service_type', IpsecInstance::PROTOCOLS);
        if ((int) $request->user()->role !== 1) {
            $code = trim((string) $request->user()->code);
            abort_if($code === '', 403);
            PanelAccountOwnership::scope($query, $code);
        }
        $account = $query->when($lock, fn ($query) => $query->lockForUpdate())->first();
        abort_unless($account, 404);
        return $account;
    }
}

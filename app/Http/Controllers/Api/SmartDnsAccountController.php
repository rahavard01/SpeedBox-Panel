<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\{PanelAccountOwnership, SmartDnsIosProfile, SmartDnsService};
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class SmartDnsAccountController extends Controller
{
    public function show(Request $request, int $id, SmartDnsService $service)
    {
        $query = DB::table('v2_user')->where('id', $id)->where('service_type', 'smartdns');
        if ((int) $request->user()->role !== 1) {
            $code = trim((string) $request->user()->code);
            abort_if($code === '', 403);
            PanelAccountOwnership::scope($query, $code);
        }
        $user = $query->first();
        abort_unless($user, 404);
        return response()->json(['data' => $service->details($user)])->header('Cache-Control', 'private, no-store');
    }

    public function profile(Request $request, SmartDnsService $service)
    {
        $ticket = $request->post('ticket');
        abort_unless(is_string($ticket) && preg_match('/^([1-9][0-9]{0,18})\.([0-9]{10})\.[a-f0-9]{64}$/D', $ticket, $parts)
            && (int) $parts[2] > time() && (int) $parts[2] <= time() + 900, 403);
        $user = DB::table('v2_user')->where('id', $parts[1])->where('service_type', 'smartdns')->first();
        $details = $user ? $service->details($user, profileDelivery: true, profileTicket: $ticket) : null;
        abort_unless(!empty($details['ios_profile']) && hash_equals(
            SmartDnsIosProfile::ticket($user, $details['profile_server'], $details['profile_addresses'], (int) $parts[2]), $ticket), 403);
        return response(SmartDnsIosProfile::content($user, $details), 200, [
            'Content-Type' => SmartDnsIosProfile::TYPE, 'Content-Disposition' => 'attachment; filename="'.SmartDnsIosProfile::FILENAME.'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer',
        ]);
    }

    public function activate(Request $request, string $token, SmartDnsService $service)
    {
        if ($request->boolean('dns_challenge')) {
            $user = DB::table('v2_user')->where('token', $token)->where('service_type', 'smartdns')->first();
            abort_unless($user, 404);
            $challenge = $service->registrationEndpoints($user);
            abort_if(empty($challenge['endpoints']), 422);
            return response()->json($challenge + ['url' => $challenge['endpoints'][0]['url']])
                ->header('Cache-Control', 'private, no-store');
        }

        $message = 'IP ثبت شد. اعمال تغییر روی سرور DNS ممکن است تا یک دقیقه طول بکشد.';
        try {
            if ($request->has('manual_ip') || $request->has('dns_proofs')) {
                $manualIp = null;
                if ($request->has('manual_ip')) {
                    $input = $request->input('manual_ip');
                    $manualIp = is_string($input) ? SmartDnsService::publicIp(trim($input)) : null;
                    abort_unless($manualIp, 422, 'یک IP عمومی معتبر وارد کنید.');
                    $user = DB::table('v2_user')->where('token', $token)->where('service_type', 'smartdns')->first();
                    abort_unless($user, 404);
                    $registration = $service->registrationEndpoints($user);
                    abort_if(empty($registration['endpoints']), 422, 'مسیر ثبت IP در دسترس نیست.');
                    $proofs = array_fill_keys(array_column($registration['endpoints'], 'id'), null);
                    $partial = $registration['partial'];
                } else {
                    $proofs = $request->input('dns_proofs');
                    abort_unless(is_array($proofs) && count($proofs) >= 1 && count($proofs) <= 2, 422, 'تأیید IP انجام نشد.');
                    foreach ($proofs as $id => $proof) {
                        abort_unless(ctype_digit((string) $id) && is_string($proof) && strlen($proof) <= 160, 422, 'تأیید IP انجام نشد.');
                    }
                    $addresses = [];
                    foreach ($proofs as $proof) {
                        if (preg_match('/^sbip1:[0-9]{10}:([a-f0-9:.]{1,45}):[a-f0-9]{64}$/D', $proof, $match)) {
                            $addresses[] = SmartDnsService::publicIp($match[1]);
                        }
                    }
                    abort_if(count(array_unique($addresses)) > 1, 422,
                        'دو ورودی IP متفاوتی دیده‌اند. یک شبکه را انتخاب کنید و همان IP را ثبت کنید.');
                    $partial = $request->boolean('dns_partial');
                }
                $registered = 0;
                $failure = null;
                foreach ($proofs as $id => $proof) {
                    try {
                        if ($manualIp !== null) {
                            $service->activate($token, $manualIp, (int) $user->smart_dns_instance_id, (int) $id);
                        } else {
                            $service->activateFromDns($token, $proof, (int) $id);
                        }
                        $registered++;
                    } catch (HttpExceptionInterface $error) {
                        if (!in_array($error->getStatusCode(), [403, 409, 422], true)) throw $error;
                        $failure = $error;
                    }
                }
                if (!$registered && $failure) throw $failure;
                if ($failure || $partial) {
                    $message = 'IP در مسیر در دسترس ثبت شد. ثبت در مسیر دیگر کامل نشد.';
                }
            } elseif ($request->has('dns_proof')) {
                $proof = $request->input('dns_proof');
                abort_unless(is_string($proof) && strlen($proof) <= 160, 422, 'تأیید IP انجام نشد. دوباره تلاش کنید.');
                $service->activateFromDns($token, $proof);
            } else {
                $service->activate($token, $request->ip());
            }
        } catch (HttpExceptionInterface $error) {
            if (!in_array($error->getStatusCode(), [403, 409, 422], true)) throw $error;
            if ($request->expectsJson()) {
                return response()->json(['message' => $error->getMessage()], $error->getStatusCode())
                    ->header('Cache-Control', 'private, no-store');
            }
            return redirect()->to(Helper::getSubscribeUrl($token))->with('smart_dns_status', $error->getMessage());
        }

        if ($request->expectsJson()) {
            $user = DB::table('v2_user')->where('token', $token)->where('service_type', 'smartdns')->first();
            $details = $user ? $service->details($user) : null;
            return response()->json(['message' => $message, 'ip' => $details['ip'] ?? null, 'ingress_ip' => $details['ingress_ip'] ?? null,
                'gaming_notice' => $details['gaming_notice'] ?? null, 'sync_notice' => $details['sync_notice'] ?? null])
                ->header('Cache-Control', 'private, no-store');
        }

        return redirect()->to(Helper::getSubscribeUrl($token))->with('smart_dns_status', $message);
    }
}

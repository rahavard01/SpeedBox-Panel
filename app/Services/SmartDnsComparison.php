<?php

namespace App\Services;

use App\Jobs\SyncSmartDns;
use App\Models\SmartDnsInstance;
use Illuminate\Support\Facades\{Cache, DB};
use Illuminate\Validation\ValidationException;

final class SmartDnsComparison
{
    public const TABLE = 'speedbox_smart_dns_comparisons';
    public const DOMAIN_ROUTES = 'speedbox_smart_dns_domain_routes';

    public function __construct(
        private readonly SmartDnsLab $lab,
        private readonly SmartDnsProxyPilot $pilot,
        private readonly SmartDnsGaming $gaming,
    ) {
    }

    public function start(array $input): array
    {
        $id = bin2hex(random_bytes(16));
        $input['subject'] = $this->lab->subject($input);
        $input['target'] = strtolower(rtrim($input['target'], '.'));
        if (!SmartDnsGaming::selected($input['service_id']) || SmartDnsGaming::qaOnly($input['service_id'])
                || $this->gaming->paused($input['service_id'])) {
            $this->reject('مقایسهٔ مسیر برای سرویس فعال Gaming در دسترس است.');
        }
        $capture = DB::table(SmartDnsLab::SESSIONS)->where('id', $input['capture'])
            ->where('subject', $input['subject'])->where('service_id', $input['service_id'])->firstOrFail();
        $report = $this->lab->report($capture->id);
        if (empty($report['configuration']['stopped_at'])) $this->reject('ابتدا ثبت درخواست‌ها را پایان دهید.');
        $sample = collect($report['items'])->last(fn ($item) => $item['name'] === $input['target'] && $item['type'] === 'A'
            && empty($item['background_hint']) && !empty($item['resolver']) && in_array($item['route'] ?? null, ['local', 'remote'], true));
        $scope = $report['configuration'];
        if (!$sample || !$this->gaming->verifiedTarget($input['target'], $sample)) {
            $this->reject('یک دامنهٔ اختصاصی Gaming با مدرک مالکیت معتبر و پاسخ A از گزارش انتخاب کنید.');
        }
        $variant = ['target' => $input['target'], 'type' => 'A', 'resolver' => $sample['resolver'],
            'route' => $sample['route'], 'ecs' => (bool) $sample['ecs']];
        $plan = array_intersect_key($input, array_flip(['service_id', 'subject', 'target']));
        $plan += ['scenario' => $scope['scenario'], 'phase' => $sample['phase'], 'game' => $scope['game'] ?? null,
            'variant' => $variant, 'trials' => [], 'created_at' => time()];
        DB::table(self::TABLE)->insert(['id' => $id, 'service_id' => $plan['service_id'], 'step' => 0,
            'expires_at' => time() + SmartDnsGamingEvidence::PAIR_SECONDS, 'plan' => json_encode($plan, JSON_THROW_ON_ERROR)]);
        try {
            return $this->open($id, 0, $plan);
        } catch (\Throwable $error) {
            DB::table(self::TABLE)->where('id', $id)->delete();
            throw $error;
        }
    }

    private function open(string $id, int $step, array $plan): array
    {
        $result = ['comparison' => $id, 'domain' => $plan['target']];
        if (isset($plan['terminal'])) return $result + ['state' => $plan['terminal']];
        $session = $this->lab->start($plan + ['minutes' => 5, 'transport' => 'ip', 'force_direct' => $step === 0],
            $this->sessionId($id, $step));
        return $result + ['window' => $step + 1, 'pilot' => $plan['pilot'] ?? null,
            'state' => $step === 0 ? 'measure_forced_direct' : 'measure_reviewed_proxy'] + $session;
    }

    public function result(string $id, int $window, bool $success): array
    {
        return Cache::lock('smartdns:comparison:'.$id, 180)->block(1, function () use ($id, $window, $success) {
            $row = DB::table(self::TABLE)->where('id', $id)->first();
            abort_unless($row && $row->expires_at > time(), 410);
            $plan = json_decode($row->plan, true, flags: JSON_THROW_ON_ERROR);
            abort_unless(isset($plan['variant']), 410);
            $step = (int) $row->step;
            if (isset($plan['terminal']) || $window <= $step) return $this->open($id, $step, $plan);
            if ($step === 0 && isset($plan['pilot'])) {
                abort_unless($window === 1 && !$success, 409, 'نتیجهٔ آزمون مستقیم قبلاً ثبت شده است.');
                $this->lab->stop($this->sessionId($id, 0));
                $windowState = $this->open($id, 1, $plan);
                $this->record($id, 1, $plan);
                return $windowState;
            }
            abort_unless($window === $step + 1 && $window <= 2, 409);
            $session = $this->sessionId($id, $step);
            $sample = collect($this->lab->report($session)['items'])->first(fn ($item) =>
                $item['name'] === $plan['target'] && $item['phase'] === $plan['phase'] && $item['type'] === 'A'
                && (bool) ($item['proxy'] ?? false) === ($step === 1) && ($step === 0 || !$success || !empty($item['proxy_path'])));
            if (!$sample && ($step === 0 || $success)) {
                $this->reject($step === 0 ? 'هنوز درخواست DNS این دامنه در آزمون مستقیم ثبت نشده است.'
                    : 'هنوز عبور اتصال از رله برای همین دامنه ثبت نشده است.');
            }
            if ($step === 0 || $success) {
                $observation = ['sample' => $sample['sample'], 'method' => 'device', 'same_network' => true,
                    'attempts' => 1, 'successes' => (int) $success, 'failure' => $success ? 'none' : 'service',
                    'reference' => $step === 0 ? 'none' : 'previous-variant', 'reference_attempts' => 0, 'reference_successes' => 0];
                if ($step === 1) $observation['reference_trial'] = $plan['trials'][0];
                $plan['trials'][$step] = $this->lab->observe($session, $observation);
            }
            if ($step === 0 && !$success) {
                $armed = $this->pilot->arm(['session' => $session, 'sample' => $sample['sample'], 'mode' => 'reviewed',
                    'minutes' => 10, 'comparison' => $id], singleComparison: true);
                $plan['pilot'] = $armed['revision'];
                DB::table(self::TABLE)->where('id', $id)->update(['plan' => json_encode($plan, JSON_THROW_ON_ERROR)]);
                // The host accepts one capture at a time. Release the direct window before arming the next.
                $this->lab->stop($session);
                $windowState = $this->open($id, 1, $plan);
                $this->record($id, $window, $plan);
                return $windowState;
            }
            $plan['terminal'] = $success ? ($step === 0 ? 'direct_sufficient' : 'proxy_selected') : 'inconclusive';
            if ($success) $plan['decision'] = $this->decision($plan, $step);
            $this->lab->stop($session);
            $this->record($id, $window, $plan);
            if (isset($plan['pilot'])) $this->pilot->stopRevision($plan['service_id'], $plan['pilot']);
            return $this->open($id, $window, $plan);
        });
    }

    private function decision(array $plan, int $step): array
    {
        $trial = DB::table(SmartDnsRuleBank::TRIALS)->where('id', $plan['trials'][0])->firstOrFail();
        $direct = json_decode($trial->observation, true, flags: JSON_THROW_ON_ERROR);
        $label = $this->gaming->reviewable($plan['target'], $direct);
        $targets = $step ? $this->pilot->destinations($direct['destinations'] ?? [], null) : [];
        if (!$label || !$direct['isolated'] || empty($direct['network_scope'])
                || (int) $direct['successes'] !== ($step === 0 ? 1 : 0) || ($step && !$targets)) {
            $this->reject('هویت دامنه یا اعتبار اتصال آزمایشی تغییر کرده است.');
        }
        return ['domain' => $plan['target'], 'identity' => $label['identity'], 'owner' => $label['owner'],
            'purpose' => $label['purpose'], 'targets' => $targets, 'expires' => (int) $trial->recorded_at + SmartDnsGamingEvidence::WINDOW,
            'trial' => $plan['trials'][0], 'route' => $step ? 'proxy' : 'direct'];
    }

    private function record(string $id, int $window, array $plan): void
    {
        DB::transaction(function () use ($id, $window, $plan) {
            SmartDnsInstance::whereKey($plan['service_id'])->lockForUpdate()->firstOrFail();
            if ($decision = $plan['decision'] ?? null) {
                DB::table(self::DOMAIN_ROUTES)->updateOrInsert(['service_id' => $plan['service_id'], 'domain' => $plan['target']],
                    ['route' => $decision['route'], 'decision' => json_encode($decision, JSON_THROW_ON_ERROR), 'expires_at' => $decision['expires']]);
                SyncSmartDns::dispatch((int) $plan['service_id'])->afterCommit();
            }
            DB::table(self::TABLE)->where('id', $id)->update(['step' => $window, 'plan' => json_encode($plan, JSON_THROW_ON_ERROR)]);
        });
    }

    public function stop(string $id): array
    {
        return Cache::lock('smartdns:comparison:'.$id, 180)->block(1, function () use ($id) {
            $row = DB::table(self::TABLE)->where('id', $id)->firstOrFail();
            $plan = json_decode($row->plan, true, flags: JSON_THROW_ON_ERROR);
            if (isset($plan['pilot'])) $this->pilot->stopRevision($plan['service_id'], $plan['pilot']);
            if (!isset($plan['terminal']) && $row->expires_at > time()) {
                foreach ([0, 1] as $step) {
                    $session = $this->sessionId($id, $step);
                    if (DB::table(SmartDnsLab::SESSIONS)->where('id', $session)->exists()) $this->lab->stop($session);
                }
            }
            $plan['terminal'] ??= 'inconclusive';
            DB::table(self::TABLE)->where('id', $id)->update(['plan' => json_encode($plan, JSON_THROW_ON_ERROR)]);
            return $this->open($id, (int) $row->step, $plan);
        });
    }

    private function sessionId(string $id, int $step): string
    {
        return substr(hash_hmac('sha256', "comparison:$id:$step", (string) config('app.key')), 0, 32);
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['comparison' => $message]);
    }
}

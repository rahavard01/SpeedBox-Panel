<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\{SmartDnsComparison, SmartDnsGaming, SmartDnsInventory, SmartDnsLab, SmartDnsKnowledge, SmartDnsProxyPilot, SmartDnsPublisherRegistry, SmartDnsRuleBank};
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Validation\Rule;

final class SmartDnsLabController extends Controller
{
    public function state(SmartDnsLab $lab, SmartDnsRuleBank $bank, SmartDnsProxyPilot $proxy): JsonResponse
    {
        return $this->result(['sessions' => $lab->sessions(), 'catalog' => config('smartdns.resolver.catalog'),
            'gaming_services' => SmartDnsGaming::selectedIds(),
            'proxy_pilot' => $proxy->state()] + $bank->state());
    }

    public function knowledge(Request $request, SmartDnsPublisherRegistry $registry, SmartDnsKnowledge $knowledge): JsonResponse
    {
        $query = $request->validate(['q' => 'nullable|string|max:180', 'offset' => 'nullable|integer|between:0,8192']);
        $current = $registry->current();
        $records = array_filter($current['records'], fn ($row, $name) => str_contains($name, strtolower($query['q'] ?? '')), ARRAY_FILTER_USE_BOTH);
        return $this->result(['version' => $current['version'], 'records' => array_slice($records, (int) ($query['offset'] ?? 0), 60, true),
            'count' => count($records), 'catalog' => array_diff_key($knowledge->catalog(), ['entries' => true, 'license_text' => true])]);
    }

    public function inventory(Request $request, SmartDnsInventory $inventory): JsonResponse
    {
        $filters = $request->validate(['service_id' => 'required|integer|exists:speedbox_smart_dns_instances,id',
            'kind' => 'nullable|in:all,domain,rule', 'offset' => 'nullable|integer|between:0,1600000', 'limit' => 'nullable|integer|in:20,40,50,100,500',
            'q' => 'nullable|string|max:180', 'path' => 'nullable|in:all,direct,proxy,review',
            'domain' => 'nullable|string|max:180', 'game' => 'nullable|string|max:80', 'publisher' => 'nullable|string|max:80',
            'source' => 'nullable|string|max:512', 'purpose' => 'nullable|string|max:40', 'status' => 'nullable|string|max:40']);
        return $this->result(isset($filters['path']) || array_key_exists('q', $filters) ? $inventory->search($filters) : $inventory->browse($filters));
    }

    public function archiveKnowledge(Request $request, SmartDnsPublisherRegistry $registry): JsonResponse
    {
        $input = $request->validate(['domain' => 'required|string|max:180', 'source' => 'required|string|max:512', 'body' => 'required|string|max:32768']);
        try {
            return $this->result(['evidence_sha256' => $registry->archive($input['domain'], $input['source'], $input['body'])]);
        } catch (\InvalidArgumentException) {
            abort(422, 'نام دامنه، منبع یا متن مدرک معتبر نیست.');
        }
    }

    public function stageKnowledge(Request $request, SmartDnsPublisherRegistry $registry): JsonResponse
    {
        $input = $request->validate(['records' => 'required|array|list|min:1|max:512',
            'records.*' => 'required|array:domain,publisher,game,category,source,review']);
        try {
            return $this->result(['draft' => $registry->stage(['schema' => 1] + $input)]);
        } catch (\InvalidArgumentException | \TypeError) {
            abort(422, 'اطلاعات دامنه یا مدرک بازبینی معتبر نیست.');
        }
    }

    public function draft(string $digest, SmartDnsPublisherRegistry $registry): JsonResponse
    {
        $current = $registry->current();
        $row = \Illuminate\Support\Facades\DB::table(SmartDnsPublisherRegistry::VERSIONS)->where('digest', $digest)
            ->where('parent', $current['version'])->whereNull('reviewed_at')->firstOrFail(['records']);
        $changed = array_filter(json_decode($row->records, true, flags: JSON_THROW_ON_ERROR),
            fn ($r, $domain) => $r != ($current['records'][$domain] ?? null), ARRAY_FILTER_USE_BOTH);
        return $this->result(['changes' => array_values($changed)]);
    }

    public function publishKnowledge(Request $request, string $digest, SmartDnsPublisherRegistry $registry): JsonResponse
    {
        $request->validate(['reviewed' => 'accepted', 'rollback' => 'sometimes|boolean']);
        try {
            $registry->publish($digest, $request->boolean('rollback'));
        } catch (\InvalidArgumentException | \RuntimeException) {
            abort(409, 'نسخه یا زنجیرهٔ بازبینی تغییر کرده است.');
        }
        return $this->result(['version' => $digest]);
    }

    public function engine(int $service, SmartDnsLab $lab, SmartDnsInventory $inventory): JsonResponse
    {
        $engine = $lab->engine($service);
        $engine['bank_count'] = $inventory->bankCount();
        return $this->result($engine);
    }

    public function connection(Request $request, int $service, SmartDnsLab $lab, SmartDnsGaming $gaming): JsonResponse
    {
        $domain = $request->validate(['domain' => 'required|string|max:180'])['domain'];
        return $this->result($lab->connection($service, $domain, $gaming));
    }

    public function subscriptions(Request $request, int $service, SmartDnsLab $lab): JsonResponse
    {
        $search = $request->validate(['q' => 'nullable|string|max:80'])['q'] ?? '';
        return $this->result(['subscriptions' => $lab->subscriptions($service, $search)]);
    }

    public function compare(Request $request, SmartDnsComparison $comparison): JsonResponse
    {
        $data = $request->validate(['service_id' => 'required|integer|min:1',
            'username' => 'required|string|max:255', 'capture' => 'required|regex:/^[a-f0-9]{32}$/D',
            'target' => 'required|string|max:180']);
        return $this->result($comparison->start($data));
    }

    public function window(Request $request, string $id, int $window, SmartDnsComparison $comparison): JsonResponse
    {
        $request->validate(['success' => 'required|boolean']);
        return $this->result($comparison->result($id, $window, $request->boolean('success')));
    }

    public function stopComparison(string $id, SmartDnsComparison $comparison): JsonResponse
    {
        return $this->result($comparison->stop($id));
    }

    public function controls(Request $request, int $service, SmartDnsGaming $gaming): JsonResponse
    {
        $data = $request->validate(['enabled' => 'sometimes|boolean', 'qa_only' => 'sometimes|boolean', 'qa_scope' => 'sometimes|array:domain,targets,until,participants',
            'qa_scope.domain' => 'required_with:qa_scope|string|max:180', 'qa_scope.targets' => 'required_with:qa_scope|array|min:1|max:3',
            'qa_scope.targets.*' => 'required|ipv4|distinct', 'qa_scope.participants' => 'sometimes|array|list|size:2',
            'qa_scope.participants.*' => 'required|array:username,asn', 'qa_scope.participants.*.username' => 'required|string|max:255|distinct',
            'qa_scope.participants.*.asn' => 'required|integer|between:1,4294967295', 'qa_scope.until' => 'required_with:qa_scope|integer', 'limits' => 'sometimes|array', 'limits.*' => 'integer|min:1']);
        try {
            return $this->result($gaming->configure($service, $data['enabled'] ?? null, $data['limits'] ?? null, $data['qa_only'] ?? null, $data['qa_scope'] ?? null));
        } catch (\InvalidArgumentException $error) {
            abort(422, $error->getMessage());
        }
    }

    public function armProxy(Request $request, SmartDnsProxyPilot $proxy): JsonResponse
    {
        $data = $request->validate(['session' => 'required|regex:/^[a-f0-9]{32}$/D', 'sample' => 'required|regex:/^[a-f0-9]{64}$/D',
            'mode' => 'required|in:canary,reviewed',
            'minutes' => 'required|integer|between:5,60', 'consent' => 'accepted']);
        return $this->result($proxy->arm($data));
    }

    public function stopProxy(int $service, SmartDnsProxyPilot $proxy): JsonResponse
    {
        return $this->result($proxy->stop($service));
    }

    public function proxyStatus(Request $request, int $service, SmartDnsProxyPilot $proxy, SmartDnsGaming $gaming): JsonResponse
    {
        if ($request->boolean('gaming')) return $this->result(['gaming' => $gaming->status($service)]);
        return $this->result($proxy->status($service));
    }

    public function start(Request $request, SmartDnsLab $lab): JsonResponse
    {
        return $this->result($lab->start($request->validate([
            'service_id' => 'required|integer|min:1', 'subject' => 'required_without:username|integer|min:1', 'username' => 'required_without:subject|string|max:255',
            'consent' => 'accepted', 'game' => 'nullable|string|max:80', 'platform' => 'nullable|string|max:40', 'minutes' => 'required|integer|between:2,20',
            'scenario' => ['required', Rule::in(SmartDnsLab::SCENARIOS)], 'transport' => 'required|in:ip,doh',
            'phase' => ['required', Rule::in(SmartDnsLab::PHASES)],
            'force_direct' => 'sometimes|boolean', 'observe_name' => 'nullable|string|max:180',
            'variant' => 'nullable|array:resolver,route,ecs,target,type|required_array_keys:resolver,route,ecs',
            'variant.resolver' => 'required_with:variant|string|max:32',
            'variant.route' => 'required_with:variant|in:local,remote', 'variant.ecs' => 'required_with:variant|boolean',
            'variant.target' => 'nullable|string|max:180|regex:/^(?:[a-z0-9](?:[a-z0-9-]{0,48}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,30}\.?$/iD',
            'variant.type' => 'required_with:variant.target|in:A,AAAA,HTTPS,SVCB,CNAME',
        ])));
    }

    public function phase(Request $request, string $session, SmartDnsLab $lab): JsonResponse
    {
        return $this->result($lab->phase($session, $request->validate(['phase' => ['required', Rule::in(SmartDnsLab::PHASES)]])['phase']));
    }

    public function report(string $session, SmartDnsLab $lab, SmartDnsGaming $gaming): JsonResponse
    {
        $report = $lab->report($session);
        foreach ($report['items'] as &$item) {
            $item['discoverable'] = SmartDnsLab::discoverable($item);
            $item['comparable'] = $item['type'] === 'A' && !empty($item['resolver']) && !$item['background_hint']
                && $gaming->verifiedTarget($item['name'], $item) !== null;
        }
        return $this->result($report);
    }

    public function rememberDomain(Request $request, string $session, SmartDnsLab $lab): JsonResponse
    {
        $domain = $request->validate(['domain' => 'required|string|max:180'])['domain'];
        return $this->result($lab->rememberDomain($session, $domain));
    }

    public function stop(string $session, SmartDnsLab $lab): JsonResponse
    {
        return $this->result($lab->stop($session));
    }

    public function observe(Request $request, string $session, SmartDnsLab $lab): JsonResponse
    {
        $data = $request->validate([
            'sample' => 'required|regex:/^[a-f0-9]{64}$/D', 'method' => 'required|in:device,https,dns',
            'attempts' => 'required|integer|between:1,100', 'successes' => 'required|integer|between:0,100|lte:attempts',
            'reference' => 'required|in:none,electro,previous-variant', 'reference_attempts' => 'required|integer|between:0,100',
            'reference_successes' => 'required|integer|between:0,100|lte:reference_attempts', 'same_network' => 'required|boolean',
            'reference_trial' => 'nullable|integer|min:1',
            'failure' => 'required|in:none,dns,transport,service,account-or-region,unknown',
        ]);
        if ($data['reference'] === 'none') $data['reference_attempts'] = $data['reference_successes'] = 0;
        return $this->result(['id' => $lab->observe($session, $data)]);
    }

    public function propose(Request $request, SmartDnsRuleBank $bank): JsonResponse
    {
        $data = $request->validate([
            'service_id' => 'required|integer|exists:speedbox_smart_dns_instances,id', 'asn' => 'required|integer|between:1,4294967295',
            'service' => 'required|string|max:80', 'scenario' => ['required', Rule::in(SmartDnsLab::SCENARIOS)],
            'phase' => ['required', Rule::in(array_diff(SmartDnsLab::PHASES, ['idle']))],
            'traffic' => 'required|in:authentication,api,images,video,download,gameplay,unknown',
            'domain' => ['required', 'string', 'max:180', 'regex:/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}\.?$/iD'],
            'match' => 'required|in:exact,wildcard,suffix', 'apex' => 'sometimes|boolean', 'type' => 'required|in:A,AAAA,HTTPS,SVCB,CNAME',
            'resolver' => ['required', Rule::in(array_column(config('smartdns.resolver.catalog'), 'id'))],
            'route' => 'required|in:local,remote', 'ecs' => 'required|boolean',
            'valid_days' => 'required|integer|between:1,30', 'proxy_assessment' => 'required|in:unknown,candidate,unnecessary',
            'trial_ids' => 'present|array|max:32', 'trial_ids.*' => 'integer|exists:speedbox_smart_dns_trials,id',
        ]);
        $data['expires'] = time() + (int) $data['valid_days'] * 86400;
        unset($data['valid_days']);
        return $this->result(['id' => $bank->propose($data)]);
    }

    public function review(Request $request, int $rule, SmartDnsRuleBank $bank): JsonResponse
    {
        return $this->result(['version' => $bank->review($rule,
            $request->validate(['status' => 'required|in:experimental,approved,withdrawn'])['status'])]);
    }

    public function rollback(Request $request, int $version, SmartDnsRuleBank $bank): JsonResponse
    {
        $scope = $request->validate(['service_id' => 'sometimes|required|integer|exists:speedbox_smart_dns_instances,id']);
        return $this->result(['version' => $bank->rollback($version, isset($scope['service_id']) ? (int) $scope['service_id'] : null)]);
    }

    private function result(array $payload): JsonResponse
    {
        return response()->json($payload)->header('Cache-Control', 'no-store');
    }
}

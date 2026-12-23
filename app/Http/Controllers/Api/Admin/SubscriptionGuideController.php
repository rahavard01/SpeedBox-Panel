<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\SubscriptionConnectionGuides;
use App\Services\SubscriptionServiceType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class SubscriptionGuideController extends Controller
{
    public function index(SubscriptionConnectionGuides $guides): JsonResponse
    {
        return response()->json([
            'services' => SubscriptionServiceType::LABELS,
            'platforms' => SubscriptionConnectionGuides::PLATFORMS,
            'guides' => $guides->forAdmin(),
        ])->header('Cache-Control', 'no-store');
    }

    public function update(
        Request $request, string $service, string $platform, SubscriptionConnectionGuides $guides
    ): JsonResponse {
        $this->validateDevice($service, $platform);

        if ($request->has('guide') && !$request->isJson()) {
            $payload = $request->validate(['guide' => 'required|json'])['guide'];
            $fields = json_decode($payload, true);
            abort_unless(is_array($fields), 422);
            $request->merge($fields);
        }

        $guide = $request->validate([
            'enabled' => 'sometimes|boolean',
            'app' => 'nullable|string|max:120',
            'icon' => 'nullable|bail|image|mimes:png,jpg,jpeg,webp|max:1024',
            'remove_icon' => 'sometimes|boolean',
            'download_url' => 'nullable|string|url:https|max:2048',
            'steps' => 'required|array|list|min:1|max:30',
            'steps.*' => 'required|array:text,url,link_label,use_download',
            'steps.*.text' => 'required|string|max:4096',
            'steps.*.url' => 'nullable|string|url:https|max:2048',
            'steps.*.link_label' => 'nullable|string|max:120',
            'steps.*.use_download' => 'sometimes|boolean',
            'notes' => 'present|array|list|max:20',
            'notes_title' => 'nullable|string|max:120',
            'notes.*' => 'required|string|max:600',
        ], [
            'steps.required' => 'حداقل یک مرحلهٔ اتصال وارد کنید.',
            'steps.*.text.required' => 'متن مرحلهٔ اتصال را وارد کنید.',
            'download_url.url' => 'لینک دریافت برنامه باید با HTTPS شروع شود.',
            'steps.*.url.url' => 'لینک هر مرحله باید با HTTPS شروع شود.',
            'icon.image' => 'آیکون برنامه باید PNG، JPEG یا WebP باشد.',
            'icon.mimes' => 'آیکون برنامه باید PNG، JPEG یا WebP باشد.',
            'icon.max' => 'حجم آیکون برنامه نباید بیشتر از ۱ مگابایت باشد.',
        ]);

        return response()->json(['guide' => $guides->save($service, $platform, $guide, $request->file('icon'))]);
    }

    public function visibility(
        Request $request, string $service, string $platform, SubscriptionConnectionGuides $guides
    ): JsonResponse {
        $this->validateDevice($service, $platform);
        $data = $request->validate(['enabled' => 'required|boolean']);
        $guide = $guides->setVisibility($service, $platform, (bool) $data['enabled']);
        abort_if($guide === null, 404);

        return response()->json(['guide' => $guide]);
    }

    public function destroy(string $service, string $platform, SubscriptionConnectionGuides $guides): Response
    {
        $this->validateDevice($service, $platform);
        $guides->delete($service, $platform);

        return response()->noContent();
    }

    private function validateDevice(string $service, string $platform): void
    {
        abort_unless(isset(SubscriptionServiceType::LABELS[$service], SubscriptionConnectionGuides::PLATFORMS[$platform]), 404);
    }
}

<?php

namespace App\Services;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final class SubscriptionConnectionGuides
{
    public const PLATFORMS = [
        'ios' => 'آیفون',
        'android' => 'اندروید',
        'windows' => 'ویندوز',
        'android_tv' => 'Android TV',
        'macos' => 'مک',
        'linux' => 'لینوکس',
        'ps5' => 'پلی‌استیشن ۵',
    ];

    private const GROUP = 'subscription_guides';
    private const PREFIX = 'subscription_guide.';
    private const ICON_DIRECTORY = 'subscription-guides/icons';

    public function forSubscription(string $service): array
    {
        return array_filter($this->read([$service])[$service] ?? [], fn (array $guide) => $guide['enabled']);
    }

    public function forAdmin(): array
    {
        return $this->read(array_keys(SubscriptionServiceType::LABELS));
    }

    public function save(string $service, string $platform, array $guide, ?UploadedFile $icon = null): array
    {
        $newIcon = $icon?->store(self::ICON_DIRECTORY, 'public');
        if ($newIcon === false) {
            throw new RuntimeException('The subscription guide icon could not be stored.');
        }

        try {
            return $this->change($service, $platform, function (?array $current) use ($service, $platform, $guide, $newIcon): array {
                $iconPath = $newIcon ?? (empty($guide['remove_icon']) ? $this->storedIcon($current) : null);
                $guide['enabled'] ??= $current['enabled'] ?? true;
                $guide = $this->format($service, $platform, $guide);
                $stored = array_intersect_key($guide, array_flip(['enabled', 'app', 'download_url', 'steps', 'notes', 'notes_title']));

                return $iconPath === null ? $stored : $stored + ['app_icon_path' => $iconPath];
            });
        } catch (Throwable $failure) {
            $this->discardIcon($newIcon);
            throw $failure;
        }
    }

    public function setVisibility(string $service, string $platform, bool $enabled): ?array
    {
        return $this->change($service, $platform, fn (?array $current) => $current === null
            ? null
            : array_replace($current, ['enabled' => $enabled]));
    }

    public function delete(string $service, string $platform): void
    {
        $this->change($service, $platform, static fn () => ['deleted' => true]);
    }

    private function change(string $service, string $platform, callable $change): ?array
    {
        $name = self::PREFIX.$service.'.'.$platform;

        // Serialize visibility and content changes for the same guide. Retry a concurrent first insert.
        return retry(3, fn () => DB::transaction(function () use ($service, $platform, $name, $change) {
            $value = DB::table('v2_settings')->where('name', $name)->lockForUpdate()->value('value');
            $current = $this->entry($value, config('subscription-guides')[$service][$platform] ?? null);
            $updated = $change($current);
            if ($updated !== null) {
                $oldIcon = $this->storedIcon($current);
                if ($oldIcon && $oldIcon !== $this->storedIcon($updated)) {
                    DB::afterCommit(fn () => $this->discardIcon($oldIcon));
                }
                RuntimeSetting::set($name, $updated, self::GROUP);
            }

            return $updated !== null && empty($updated['deleted']) ? $this->format($service, $platform, $updated) : null;
        }, 3), 0, static fn ($error) => $error instanceof UniqueConstraintViolationException);
    }

    private function storedIcon(?array $guide): ?string
    {
        $path = $guide['app_icon_path'] ?? null;

        return is_string($path) && str_starts_with($path, self::ICON_DIRECTORY.'/')
            && preg_match('/\A[a-zA-Z0-9]{40}\.(?:png|jpe?g|webp)\z/', substr($path, strlen(self::ICON_DIRECTORY) + 1))
            ? $path : null;
    }

    private function discardIcon(?string $path): void
    {
        if ($path === null) {
            return;
        }

        try {
            Storage::disk('public')->delete($path);
        } catch (Throwable $error) {
            report($error);
        }
    }

    private function entry(?string $value, ?array $default): ?array
    {
        $entry = json_decode($value ?? 'null', true);

        return is_array($entry) ? (empty($entry['deleted']) ? $entry : null) : $default;
    }

    private function read(array $services): array
    {
        $defaults = config('subscription-guides', []);
        $keys = [];
        foreach ($services as $service) {
            foreach (array_keys(self::PLATFORMS) as $platform) {
                $keys[] = self::PREFIX.$service.'.'.$platform;
            }
        }

        $stored = Schema::hasTable('v2_settings')
            ? DB::table('v2_settings')->whereIn('name', $keys)->pluck('value', 'name')
            : collect();

        $guides = [];
        foreach ($services as $service) {
            $guides[$service] = [];
            foreach (array_keys(self::PLATFORMS) as $platform) {
                $entry = $this->entry($stored[self::PREFIX.$service.'.'.$platform] ?? null, $defaults[$service][$platform] ?? null);
                if ($entry !== null) {
                    $guides[$service][$platform] = $this->format($service, $platform, $entry);
                }
            }
        }

        return $guides;
    }

    private function format(string $service, string $platform, array $guide): array
    {
        $platformLabel = self::PLATFORMS[$platform];
        $app = trim($guide['app'] ?? '');
        $downloadUrl = trim($guide['download_url'] ?? '');
        $iconPath = $this->storedIcon($guide);
        $steps = array_map(static function ($step) use ($downloadUrl): array {
            if (is_string($step)) {
                $step = ['text' => $step];
            }

            $text = trim($step['text']);
            $url = trim($step['url'] ?? '');
            // Guides edited before the download button moved may still contain the old default wording.
            if ($downloadUrl !== '' && ($url === '' || $url === $downloadUrl)) {
                $text = preg_replace(
                    '/^\h*برنامه را از (?:لینک|پیوند) زیر (?:دانلود|دریافت) کنید\h*[:：.]?\h*$/mu',
                    'از دکمهٔ «دانلود برنامه» در بالای راهنما استفاده کنید.',
                    $text,
                );
            }

            return [
                'text' => $text,
                'url' => $url,
                'link_label' => trim($step['link_label'] ?? ''),
            ];
        }, $guide['steps']);

        return [
            'platform' => $platform,
            'platform_label' => $platformLabel,
            'title' => 'راهنمای اتصال '.$platformLabel,
            'app' => $app,
            'app_icon_url' => $iconPath === null ? '' : '/storage/'.$iconPath,
            'card_app' => $service === 'v2ray' && $app === '(مخصوص گوشی و اندروید تی وی) SPEEDBOX' ? 'SPEEDBOX' : $app,
            'download_url' => $downloadUrl,
            'steps' => $steps,
            'notes' => array_values(array_filter(array_map('trim', $guide['notes'] ?? []))),
            'notes_title' => trim($guide['notes_title'] ?? ''),
            'enabled' => (bool) ($guide['enabled'] ?? true),
        ];
    }
}

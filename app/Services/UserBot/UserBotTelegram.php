<?php

namespace App\Services\UserBot;

use App\Services\{BotAccountMessages, OpenVpnService, OutlineService, SubscriptionValidity, WireGuardService};
use App\Support\JalaliDateFormatter;
use Illuminate\Support\Facades\{Http, Cache, DB};
use App\Services\VpnCountries;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Writer\PngWriter;

class UserBotTelegram
{
    public function __construct(private string $token) {}

    public function sendMessage(
        string|int $chatId,
        string $text,
        ?array $keyboard = null,
        bool $protectContent = false
    ): array {
        $payload = [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
        ];

        if ($keyboard) {
            $payload['reply_markup'] = $keyboard;
        }

        if ($protectContent) {
            $payload['protect_content'] = true;
        }

        return $this->request(
            'sendMessage',
            $payload
        );
    }

    public function sendPlainMessage(string|int $chatId, string $text, ?array $keyboard = null): ?array
    {
        $payload = [
            'chat_id' => $chatId,
            'text' => $text,
        ];

        if ($keyboard) {
            $payload['reply_markup'] = $keyboard;
        }

        return Http::timeout(15)->post($this->apiUrl('sendMessage'), $payload)->json();
    }

    public function sendPhoto(
        string|int $chatId,
        string $photoFileId,
        string $caption,
        ?array $keyboard = null
    ): array {
        if (self::textLength($caption) > 1024) {
            $this->sendLongMessage($chatId, $caption);
            $caption = '';
        }
        $payload = [
            'chat_id' => $chatId,
            'photo' => $photoFileId,
            'caption' => $caption,
            'parse_mode' => 'HTML',
        ];

        if ($keyboard) {
            $payload['reply_markup'] = $keyboard;
        }

        return $this->request(
            'sendPhoto',
            $payload
        );
    }

    public function sendQrPhotoOrMessage(
        string|int $chatId,
        string $qrText,
        string $caption,
        ?array $keyboard = null,
        bool $wireguard = false
    ): array {
        $tmp = $handle = null;
        if (trim($qrText) === '') {
            return $this->sendLongMessage($chatId, $caption, $keyboard);
        }
        if (self::textLength($caption) > 1024) {
            $summary = $this->sendLongMessage($chatId, $caption, $keyboard);
            try {
                $this->sendQrPhotoOrMessage($chatId, $qrText, '', null);
            } catch (\Throwable) {
                // The user already received the complete subscription link.
            }
            return $summary;
        }

        try {
            $result = Builder::create()
                ->writer(new PngWriter())
                ->data($qrText)
                ->size($wireguard ? 1024 : 800)
                ->margin($wireguard ? 32 : 20)
                ->build();

            $tmp = tempnam(sys_get_temp_dir(), 'sb_qr_');
            if ($tmp === false) {
                throw new \RuntimeException('فایل QR قابل ساخت نیست');
            }

            $result->saveToFile($tmp);

            $payload = [
                'chat_id' => $chatId,
                'caption' => $caption,
                'parse_mode' => 'HTML',
            ];

            if ($keyboard) {
                $payload['reply_markup'] =
                    json_encode(
                        $keyboard,
                        JSON_UNESCAPED_UNICODE
                    );
            }

            $handle = fopen($tmp, 'rb');

            if ($handle === false) {
                throw new \RuntimeException(
                    'فایل QR قابل خواندن نیست'
                );
            }

            $response = Http::timeout(20)
                ->attach(
                    'photo',
                    $handle,
                    'qrcode.png'
                )
                ->post(
                    $this->apiUrl('sendPhoto'),
                    $payload
                );

            $response->throw();

            $data = $response->json();

            if (
                !is_array($data)
                || empty($data['ok'])
            ) {
                $description = is_array($data)
                    ? (string) (
                        $data['description']
                        ?? 'پاسخ نامعتبر تلگرام'
                    )
                    : 'پاسخ نامعتبر تلگرام';

                throw new \RuntimeException(
                    $description
                );
            }

            return $data;
        } catch (\Throwable $e) {
            if ($wireguard || $caption === '') throw $e;
            return $this->sendMessage(
                $chatId,
                $caption,
                $keyboard
            );
        } finally {
            if (is_resource($handle)) fclose($handle);
            if (
                is_string($tmp)
                && is_file($tmp)
            ) {
                @unlink($tmp);
            }
        }
    }

    private function sendLongMessage(string|int $chatId, string $text, ?array $keyboard = null): array
    {
        $parts = self::textLength($text) > 4096 ? self::messageParts($text) : [$text];
        foreach (array_slice($parts, 0, -1) as $part) {
            $this->sendMessage($chatId, $part);
        }
        return $this->sendMessage($chatId, end($parts), $keyboard);
    }

    private static function messageParts(string $html): array
    {
        $parts = [];
        $part = '';
        foreach (explode("\n", $html) as $line) {
            // A single, oversized code value cannot be split and stay copyable.
            if (self::textLength($line) > 4096) {
                throw new \LengthException('یک مقدار از ظرفیت پیام تلگرام بیشتر است.');
            }
            $next = $part === '' ? $line : $part."\n".$line;
            if (self::textLength($next) > 4096) {
                $parts[] = rtrim($part);
                $part = $line;
            } else {
                $part = $next;
            }
        }
        $parts[] = $part;
        return $parts;
    }

    public static function textLength(string $html): int
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Telegram uses UTF-16 offsets. Supplementary characters count twice.
        return preg_match_all('/./us', $text) + preg_match_all('/[\x{10000}-\x{10FFFF}]/u', $text);
    }

    public function sendPurchasedAccount(string|int $chatId, ?object $account, string $url, string $text, ?array $keyboard): ?array
    {
        return $this->sendAccount($chatId, $account, $url, $text, $keyboard);
    }

    public function sendAccount(string|int $chatId, ?object $account, string $url, string $text, ?array $keyboard, bool $partner = false, bool $profiles = true): array
    {
        $service = $account->service_type ?? 'v2ray';
        if ($service === 'v2ray') {
            return $this->sendQrPhotoOrMessage($chatId, $url, $text, $keyboard);
        }

        if ($service === 'smartdns') {
            // Telegram's private numeric chats are positive. Groups, supergroups,
            // channels and @usernames must never receive a subscription credential.
            if (!preg_match('/^[1-9][0-9]{0,18}$/D', (string) $chatId)) {
                return $this->sendMessage($chatId, 'اطلاعات اشتراک را در گفت‌وگوی خصوصی ربات دریافت کنید.');
            }
            $summary = $this->sendLongMessage($chatId, $text, $keyboard);
            if (!$profiles) return $summary;
            try {
                $details = app(\App\Services\SmartDnsService::class)->details($account, profileDelivery: true);
                if (!empty($details['ios_profile'])) {
                    $file = \App\Services\SmartDnsIosProfile::content($account, $details);
                    $sent = Http::timeout(15)->attach('document', $file, \App\Services\SmartDnsIosProfile::FILENAME,
                        ['Content-Type' => \App\Services\SmartDnsIosProfile::TYPE])->post($this->apiUrl('sendDocument'),
                        ['chat_id' => $chatId, 'protect_content' => 'true', 'caption' => 'پروفایل iOS']);
                    if (!$sent->successful() || !$sent->json('ok')) throw new \RuntimeException('profile_delivery_failed');
                }
            } catch (\Throwable) {
                try { $this->sendMessage($chatId, BotAccountMessages::profileError($partner), $keyboard); } catch (\Throwable) {}
            }
            return $summary;
        }
        $summary = $this->sendLongMessage($chatId, $text, $keyboard);
        if (!$profiles || !in_array($service, ['wireguard', 'openvpn', 'outline'], true)) {
            return $summary;
        }
        $total = (int) ($account->transfer_enable ?? 0);
        if (!empty($account->banned) || !SubscriptionValidity::unexpired($account->expired_at ?? null)
            || ($total > 0 && (int) ($account->u ?? 0) + (int) ($account->d ?? 0) >= $total)) {
            return $summary;
        }

        // A delivery failure must never mark a completed purchase as failed.
        try {
            if (!empty($account->vpn_countries)) {
                if ((string)(int)$chatId !== (string)$chatId || (int)$chatId < 1) return $summary;
                $nonce = bin2hex(random_bytes(12));
                $buttons = [];
                foreach (VpnCountries::names($account) as $id => $label) {
                    $buttons[] = ['text'=>$label,'callback_data'=>"country:$nonce:$id"];
                }
                $rows = array_chunk($buttons,2);
                $rows[] = [['text'=>'بازگشت','callback_data'=>"country:$nonce:0"]];
                Cache::put($this->countryKey($chatId,$nonce), [
                    'id'=>$account->id,'scope'=>self::scopeHash($account),'partner'=>$partner
                ],now()->addMinutes(15));
                $this->sendMessage($chatId, $service === 'outline'
                    ? 'لطفاً کشور مورد نظر خود را برای دریافت لینک اتصال انتخاب کنید.'
                    : 'لطفاً کشور مورد نظر خود را برای دریافت فایل کانفیگ انتخاب کنید.', ['inline_keyboard'=>$rows]);
                return $summary;
            }
            $delivered = match ($service) {
                'wireguard' => (bool) $this->sendWireGuardProfiles($chatId, $account, $keyboard),
                'openvpn' => $this->sendOpenVpnProfiles($chatId, $account),
                'outline' => $this->sendOutlineProfiles($chatId, $account),
            };
            if (!$delivered) {
                $this->sendMessage($chatId, BotAccountMessages::inactiveProfile(), $keyboard);
            }
        } catch (\Throwable) {
            try {
                $this->sendMessage($chatId, BotAccountMessages::profileError($partner), $keyboard);
            } catch (\Throwable) {
                // The primary message was already accepted by Telegram.
            }
        }
        return $summary;
    }

    private function countryKey(string $chat, string $nonce): string
    {
        return 'country:'.hash('sha256',$this->token.'|'.$chat.'|'.$nonce);
    }

    private static function scopeHash(object $account): string
    {
        return hash('sha256',implode('|',[$account->id,$account->email,$account->token,$account->service_type]));
    }

    public function countryCallback(string $chat,string $sender,string $data,string $callback,int $message): void
    {
        if ($chat !== $sender || (int)$chat < 1 || !preg_match('/^country:([a-f0-9]{24}):([0-9]{1,18})$/D',$data,$match)) return;
        $key = $this->countryKey($chat,$match[1]);
        $context = Cache::get($key);
        $id = (int)$match[2];
        if (!$id) {
            Cache::forget($key);
            $this->answerCallbackQuery($callback);
            $this->deleteMessage($chat,$message);
            return;
        }
        $user = $context ? DB::table('v2_user')->find($context['id']) : null;
        if (!$user || !hash_equals($context['scope'],self::scopeHash($user)) || !in_array($id,VpnCountries::ids($user),true)
            || $user->banned || !SubscriptionValidity::unexpired($user->expired_at) || $user->u+$user->d >= $user->transfer_enable) {
            $this->answerCallbackQuery($callback,'لطفاً اطلاعات اکانت را دوباره باز کنید.',true);
            return;
        }
        $this->answerCallbackQuery($callback);
        $lock = Cache::lock($key.':delivery',90);
        if (!$lock->get()) return;
        try {
            $user = VpnCountries::choose($user,$id);
            $sent = match ($user->service_type) {
                'wireguard' => (bool)$this->sendWireGuardProfiles($chat,$user),
                'openvpn' => $this->sendOpenVpnProfiles($chat,$user),
                'outline' => $this->sendOutlineProfiles($chat,$user),
                default => false,
            };
            if (!$sent) $this->sendMessage($chat,BotAccountMessages::inactiveProfile());
        } catch (\Throwable) {
            $this->sendMessage($chat,BotAccountMessages::profileError($context['partner']));
        } finally {
            $lock->release();
        }
    }

    public function sendWireGuardProfile(string|int $chatId, string $config, string $caption = '', ?array $keyboard = null, string $filename = 'speedbox.conf'): array
    {
        // The caller sends the device heading once. Neither attachment repeats it.
        $qrFailed = false;
        try {
            $this->sendQrPhotoOrMessage($chatId, $config, '', null, true);
        } catch (\Throwable) {
            $qrFailed = true;
        }
        $response = Http::timeout(30)->attach('document', $config, $filename)
            ->post($this->apiUrl('sendDocument'), ['chat_id' => $chatId]);
        $response->throw();
        if (!$response->json('ok') || $qrFailed) throw new \RuntimeException('تحویل پروفایل وایرگارد کامل نشد.');
        return $response->json();
    }

    public function sendWireGuardProfiles(string|int $chatId, object $account, ?array $keyboard = null): array
    {
        $service = app(WireGuardService::class);
        $prepared = [];
        foreach ($service->profiles($account, true) as $peer) {
            $prepared[] = [$service->config($account, $peer), $service->filename($account, $peer), $service->profileNumber($peer)];
        }
        $response = [];
        $failed = false;
        foreach ($prepared as [$config, $filename, $number]) {
            try {
                $this->sendMessage($chatId, 'دستگاه ' . JalaliDateFormatter::persianDigits((string) $number), $keyboard);
                $response = $this->sendWireGuardProfile($chatId, $config, '', null, $filename);
            } catch (\Throwable) {
                $failed = true;
            }
        }
        if ($failed) throw new \RuntimeException('تحویل پروفایل وایرگارد کامل نشد.');
        return $response;
    }

    public function sendOpenVpnProfiles(string|int $chatId, object $account): bool
    {
        $service = app(OpenVpnService::class);
        $sent = $failed = false;
        $profiles = $service->profiles($account, !empty($account->vpn_countries));
        if (empty($account->vpn_countries) && count($profiles) < max(1,(int)($account->device_limit ?? 1))) {
            $profiles = $service->profiles($account, true);
        }
        foreach ($profiles as $profile) {
            try {
                $title = 'دستگاه '.JalaliDateFormatter::persianDigits((string) $profile->device);
                $filename = preg_replace('/-device-(\d+)\.ovpn$/D', '-$1.ovpn', $service->filename($account, $profile));
                $response = Http::timeout(30)->attach('document', $service->configuration($account, $profile), $filename)
                    ->post($this->apiUrl('sendDocument'), ['chat_id' => $chatId, 'caption' => $title]);
                if (!$response->successful() || !$response->json('ok')) {
                    $failed = true;
                } else {
                    $sent = true;
                }
            } catch (\Throwable) {
                $failed = true;
            }
        }
        if ($failed) throw new \RuntimeException('ارسال فایل OpenVPN ناموفق بود.');
        return $sent;
    }

    private function sendOutlineProfiles(string|int $chatId, object $account): bool
    {
        $service = app(OutlineService::class);
        $sent = $failed = false;
        foreach ($service->credentials($account) as $profile) {
            try {
                $key = $service->key($account, $profile['device']);
                $auth = rtrim(strtr(base64_encode($key['method'].':'.$key['password']), '+/', '-_'), '=');
                $host = $key['server'];
                if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                    $host = '['.$host.']';
                }
                $url = 'ss://'.$auth.'@'.$host.':'.$key['server_port'];
                $title = 'دستگاه '.JalaliDateFormatter::persianDigits((string) $profile['device']);
                $this->sendMessage($chatId, $title."\n\n🔑 کلید اتصال:\n\n<code>".e($url).'</code>');
                $sent = true;
            } catch (\Throwable) {
                $failed = true;
            }
        }
        if ($failed) throw new \RuntimeException('ارسال کلید Outline ناموفق بود.');
        return $sent;
    }

    public static function growthPromptId(array $message): int
    {
        $rows = $message['reply_markup']['inline_keyboard'] ?? [];
        if (($message['chat']['type'] ?? null) !== 'private' || !$rows) return 0;
        foreach ($rows as $row) {
            foreach ($row as $button) {
                if (isset($button['url'])) return 0;
            }
        }
        if (count($rows) === 1 && ($rows[0][0]['callback_data'] ?? '') === 'wheel:history:0') return 0;
        foreach ($message['entities'] ?? [] as $entity) {
            if (in_array($entity['type'] ?? '', ['code','pre','url','text_link'], true)) return 0;
        }
        return (int)($message['message_id'] ?? 0);
    }

    public function dismissGrowthPrompt(string|int $chatId, int $messageId): void
    {
        if ($messageId <= 0) return;
        try {
            $this->deleteMessage($chatId, $messageId);
        } catch (\Throwable) {
            try {
                $this->editMessageReplyMarkup($chatId, $messageId);
            } catch (\Throwable) {}
        }
    }

    public function wheelAnimation(string $chat): void
    {
        $path=resource_path('bot/lucky-wheel.mp4');
        $key='wheel:animation:'.hash('sha256',$this->token).':'.filemtime($path);
        $file=Cache::get($key);
        $request=Http::timeout(6);
        $payload=['chat_id'=>$chat,'disable_notification'=>'true'];
        if ($file) $payload['animation']=$file;
        else $request->attach('animation',file_get_contents($path),'wheel.mp4',['Content-Type'=>'video/mp4']);
        $res=$request->post($this->apiUrl('sendAnimation'),$payload);
        if (!$res->json('ok')) {
            Cache::forget($key);
            return;
        }
        if ($id=$res->json('result.animation.file_id')) Cache::put($key,$id,604800);
        if ($message=$res->json('result.message_id')) {
            usleep(2400000);
            $this->deleteMessage($chat,$message);
        }
    }

    public function storeDocument(string $chat,string $contents,string $caption): void
    {
        [$name,$encoded] = json_decode($contents,true,flags:JSON_THROW_ON_ERROR);
        try {
            $response = Http::timeout(20)->attach('document',base64_decode($encoded,true),$name)
                ->post($this->apiUrl('sendDocument'),['chat_id'=>$chat,'caption'=>$caption,'protect_content'=>'true']);
            if (!$response->json('ok')) throw new \RuntimeException();
        } catch (\Throwable) {
            throw new \RuntimeException('ارسال فایل انجام نشد.');
        }
    }

    private function apiUrl(string $method): string
    {
        return "https://api.telegram.org/bot{$this->token}/{$method}";
    }

    public function answerCallbackQuery(string $callbackQueryId, string $text = '', bool $showAlert = false): void
    {
        $payload = [
            'callback_query_id' => $callbackQueryId,
        ];

        if ($text !== '') {
            $payload['text'] = $text;
            $payload['show_alert'] = $showAlert;
        }

        $this->post('answerCallbackQuery', $payload);
    }

    public function editMessageReplyMarkup(string|int $chatId, string|int $messageId): void
    {
        $this->post('editMessageReplyMarkup', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'reply_markup' => json_encode(['inline_keyboard' => []], JSON_UNESCAPED_UNICODE),
        ]);
    } 

    public function editMessageText(string|int $chatId, string|int $messageId, string $text, ?array $keyboard = null): void
    {
        $payload = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
            'parse_mode' => 'HTML',
        ];

        if ($keyboard) {
            $payload['reply_markup'] = json_encode($keyboard, JSON_UNESCAPED_UNICODE);
        }

        $this->post('editMessageText', $payload);
    }

    public function deleteMessage(string|int $chatId, string|int $messageId): void
    {
        $this->post('deleteMessage', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
        ]);
    }

    private function post(
        string $method,
        array $payload
    ): void {
        $this->request($method, $payload);
    }

    private function request(
        string $method,
        array $payload
    ): array {
        $response = Http::timeout(15)
            ->post(
                $this->apiUrl($method),
                $payload
            );

        $response->throw();

        $data = $response->json();

        if (
            !is_array($data)
            || empty($data['ok'])
        ) {
            $description = is_array($data)
                ? (string) (
                    $data['description']
                    ?? 'پاسخ نامعتبر تلگرام'
                )
                : 'پاسخ نامعتبر تلگرام';

            throw new \RuntimeException(
                $description
            );
        }

        return $data;
    }
}

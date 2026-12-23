<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="color-scheme" content="dark">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="robots" content="noindex,nofollow,noarchive">
    <meta name="referrer" content="no-referrer">
    @php
        $theme = \App\Services\SubscriptionTheme::resolve($theme ?? null);
        [$edgeTop, $edgeBottom] = \App\Services\SubscriptionTheme::EDGE_COLORS[$theme];
    @endphp
    <meta name="theme-color" content="{{ $edgeTop }}">
    <title>SPEEDBOX | USER INFO</title>
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png">
    <link rel="stylesheet" href="/speedbox/branding.css?v={{ filemtime(public_path('speedbox/branding.css')) }}">
    <link rel="stylesheet" href="/speedbox/subscription-guide.css?v={{ filemtime(public_path('speedbox/subscription-guide.css')) }}">
    <script src="/speedbox/subscription-guide.js?v={{ filemtime(public_path('speedbox/subscription-guide.js')) }}"></script>
    <link rel="stylesheet" href="/speedbox/subscription-wide.css?v={{ filemtime(public_path('speedbox/subscription-wide.css')) }}">

    @php
        $custom = $theme !== 'classic';
        $digital = in_array($theme, ['matrix', 'binary', 'terminal'], true);
        $seasonal = in_array($theme, \App\Services\SubscriptionTheme::SEASONAL, true);
        $effect = $digital ? 'digital' : (in_array($theme, ['snow', 'nitro', 'ducati'], true) ? $theme : ($seasonal ? 'seasonal' : null));
        $faNumber = function ($value) {
            return strtr((string) $value, [
                '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
                '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹',
                '.' => '٫',
            ]);
        };

        $faTraffic = function ($value) use ($faNumber) {
            $value = preg_replace('/\s*GB\s*/i', ' گیگابایت', (string) $value);
            return $faNumber(trim($value));
        };

        $usageWidth = max(0, min(100, (float) $usage_percent));

        $remainingDays = $remaining_days === null ? 'نامحدود' : ($remaining_days < 0 ? 'منقضی شده' : ($remaining_days === 0 ? 'امروز' : $faNumber($remaining_days).' روز'));
        $onlineCount = max(0, (int) ($online_count ?? 0));
        $onlineLimit = max(0, (int) ($device_limit ?? 0));
        $onlineState = $onlineCount === 0 ? 'is-offline' : ($onlineLimit > 0 && $onlineCount >= $onlineLimit ? 'is-at-limit' : 'is-online');
    @endphp

    
    @if($subscriptionFont = \App\Support\SubscriptionAssets::fontUrl())
    <style>@font-face{font-family:"Vazirmatn Variable";src:url("{{ $subscriptionFont }}");font-weight:100 900;font-display:swap}</style>
    @endif

    <style>
        [data-country-content] {display:contents}
        :root {
            --app-font: "Vazirmatn Variable", "Vazirmatn", sans-serif;
        }

        html,
        body,
        body *,
        body *::before,
        body *::after,
        button,
        input,
        select,
        textarea,
        a,
        span,
        div,
        p,
        strong,
        small,
        label {
            font-family: var(--app-font) !important;
            font-optical-sizing: auto;
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            font-family: var(--app-font) !important;
        }

        html,
        body,
        body *,
        body *::before,
        body *::after {
            font-family: var(--app-font) !important;
        }

        html {
            color-scheme: dark;
            --edge-top: {{ $edgeTop }};
            --edge-bottom: {{ $edgeBottom }};
            background-color: var(--edge-top);
            background-image: linear-gradient(var(--edge-top) 25%, var(--edge-bottom) 75%);
            -webkit-text-size-adjust: 100%;
        }

        html,
        body {
            min-height: 100%;
        }

        body {
            min-height: 100vh;
            min-height: 100svh;
            overflow-x: hidden;
            color: #f5f7fa;
            background:
                radial-gradient(circle at 50% -20%, rgba(0, 184, 148, 0.07), transparent 34%),
                linear-gradient(180deg, #081014 0%, #0a0e12 100%);
            font-family: var(--app-font) !important;
            direction: rtl;
        }

        .subscription-edge {
            display: none;
        }

        @media (max-width: 869px), (pointer: coarse) {
            .subscription-edge {
                display: block;
                position: fixed;
                inset-inline: 0;
                height: 20px;
                pointer-events: none;
                -webkit-mask-image: linear-gradient(var(--edge-direction), black 20%, transparent);
                mask-image: linear-gradient(var(--edge-direction), black 20%, transparent);
            }

            .subscription-edge-top {
                top: 0;
                background-color: var(--edge-top);
                --edge-direction: to bottom;
            }

            .subscription-edge-bottom {
                bottom: 0;
                background-color: var(--edge-bottom);
                --edge-direction: to top;
            }
        }

        body.modal-open {
            overflow: hidden;
        }

        button,
        input {
            font: inherit;
        }

        button {
            -webkit-tap-highlight-color: transparent;
        }

        #network-canvas {
            position: fixed;
            inset: 0;
            width: 100%;
            height: 100%;
            background: transparent;
            z-index: 0;
            pointer-events: none;
        }

        .page {
            position: relative;
            z-index: 1;
            width: 100%;
            min-height: 100vh;
            min-height: 100svh;
            padding: 34px 24px 58px;
            padding-top: calc(34px + env(safe-area-inset-top, 0px));
            padding-bottom: calc(58px + env(safe-area-inset-bottom, 0px));
            padding-left: max(24px, env(safe-area-inset-left, 0px));
            padding-right: max(24px, env(safe-area-inset-right, 0px));
        }

        .container {
            width: min(100%, 980px);
            margin: 0 auto;
        }

        .card {
            width: 100%;
            margin-bottom: 18px;
            overflow: hidden;
            border-radius: 14px;
            border: 1px solid rgba(0, 180, 255, 0.28);
            background:
                radial-gradient(120% 120% at 50% -10%, rgba(0, 160, 255, 0.14), rgba(0, 0, 0, 0) 60%),
                linear-gradient(180deg, rgba(255, 255, 255, 0.07), rgba(255, 255, 255, 0.04));
            box-shadow:
                0 8px 24px rgba(0, 0, 0, 0.28),
                inset 0 1px 0 rgba(255, 255, 255, 0.12);
            backdrop-filter: blur(7px);
            -webkit-backdrop-filter: blur(7px);
        }

        .card-header {
            position: relative;
            min-height: 64px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 9px;
            padding: 17px 20px;
            border-bottom: 1px dashed rgba(255, 255, 255, 0.15);
        }

        .card-header-icon {
            width: 19px;
            height: 19px;
            flex: 0 0 auto;
            color: rgba(201, 211, 222, 0.88);
        }

        .card-header-title {
            font-size: 14px;
            font-weight: 800;
            color: rgba(255, 255, 255, 0.94);
        }

        .card-header.card-header--with-bot {
            justify-content: flex-start;
            padding-block: 11px;
        }

        .card-header--with-bot .card-header-title {
            white-space: nowrap;
        }

        .subscription-bot-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            min-height: 34px;
            margin-inline-start: auto;
            padding: 5px 10px;
            border: 1px solid rgba(90, 192, 239, 0.39);
            border-radius: 10px;
            background: linear-gradient(180deg, #1e3d50, #152c38);
            color: #d6f1ff;
            font-size: 11px;
            font-weight: 720;
            line-height: 1.3;
            text-decoration: none;
            white-space: nowrap;
        }

        .subscription-bot-link svg {
            width: 15px;
            height: 15px;
            flex: none;
            color: #74ccea;
        }

        .subscription-bot-link:hover {
            background: #234b62;
        }

        .subscription-bot-link:focus-visible {
            outline: 2px solid #74ccea;
            outline-offset: 2px;
        }

        .card-body {
            padding: 16px;
        }

        /* Subscription link */
        .subscription-layout {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 186px;
            gap: 18px;
            align-items: center;
        }

        .subscription-main {
            min-width: 0;
        }

        .subscription-note {
            margin-bottom: 12px;
            color: rgba(255, 255, 255, 0.62);
            font-size: 11.5px;
            line-height: 1.9;
        }

        .link-box {
            direction: ltr;
            width: 100%;
            min-height: 46px;
            display: flex;
            align-items: center;
            padding: 11px 13px;
            margin-bottom: 10px;
            overflow: hidden;
            white-space: nowrap;
            text-overflow: ellipsis;
            border: 1px dashed rgba(255, 255, 255, 0.14);
            border-radius: 10px;
            background: rgba(0, 0, 0, 0.38);
            color: rgba(255, 255, 255, 0.69);
            font-family: var(--app-font);
            font-size: 11px;
            text-align: left;
        }

        .copy-button {
            width: 100%;
            min-height: 44px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 10px 14px;
            border: 1px solid rgba(0, 180, 255, 0.38);
            border-radius: 10px;
            outline: none;
            cursor: pointer;
            color: rgba(255, 255, 255, 0.95);
            font-size: 12.5px;
            font-weight: 750;
            background: linear-gradient(180deg, rgba(0, 128, 255, 0.43), rgba(0, 100, 210, 0.22));
            box-shadow:
                inset 0 1px 0 rgba(255, 255, 255, 0.11),
                0 5px 14px rgba(0, 0, 0, 0.2);
            transition: border-color 0.18s ease, background 0.18s ease, transform 0.18s ease;
        }

        .copy-button:hover {
            border-color: rgba(0, 180, 255, 0.58);
            background: linear-gradient(180deg, rgba(0, 128, 255, 0.54), rgba(0, 100, 210, 0.3));
        }

        .copy-button:active {
            transform: scale(0.995);
        }

        .copy-button.success {
            color: #b9f8cd;
            border-color: rgba(34, 197, 94, 0.42);
            background: rgba(34, 197, 94, 0.15);
        }

        .copy-icon {
            width: 16px;
            height: 16px;
            flex: 0 0 auto;
        }

        .qr-box {
            width: 170px;
            height: 170px;
            display: flex;
            align-items: center;
            justify-content: center;
            justify-self: center;
            padding: 9px;
            border: 4px solid #ff9800;
            border-radius: 17px;
            background: #ffffff;
            box-shadow:
                0 10px 28px rgba(0, 0, 0, 0.28),
                0 0 12px rgba(255, 152, 0, 0.18);
        }

        .qr-box img {
            display: block;
            width: 100%;
            height: 100%;
        }

        /* Subscription status */
        .account-strip {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            margin-bottom: 13px;
            padding: 11px 13px;
            border: 1px dashed rgba(255, 255, 255, 0.13);
            border-radius: 10px;
            background: rgba(0, 0, 0, 0.30);
        }

        .username-box {
            min-width: 0;
            display: flex;
            align-items: center;
            gap: 9px;
        }

        .username-icon {
            width: 30px;
            height: 30px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex: 0 0 auto;
            border-radius: 9px;
            color: rgba(224, 233, 243, 0.86);
            background: rgba(255, 255, 255, 0.06);
            border: 1px solid rgba(255, 255, 255, 0.10);
        }

        .username-icon svg {
            width: 15px;
            height: 15px;
        }

        .username-text {
            min-width: 0;
        }

        .username-label {
            display: block;
            margin-bottom: 3px;
            color: rgba(255, 255, 255, 0.48);
            font-size: 10.5px;
        }

        .username-value {
            display: block;
            direction: ltr;
            max-width: 420px;
            overflow: hidden;
            white-space: nowrap;
            text-overflow: ellipsis;
            color: rgba(255, 255, 255, 0.94);
            font-size: 12.5px;
            font-weight: 750;
            text-align: right;
        }

        .account-name,
        .subscription-url {
            display: block;
            max-width: 100%;
            min-width: 0;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            scrollbar-width: none;
        }

        .account-name:focus,
        .subscription-url:focus {
            overflow-x: auto;
            text-overflow: clip;
        }

        .account-name::-webkit-scrollbar,
        .subscription-url::-webkit-scrollbar {
            display: none;
        }

        .status-badge {
            flex: 0 0 auto;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            min-width: 74px;
            padding: 6px 11px;
            border-radius: 8px;
            font-size: 11px;
            font-weight: 750;
            line-height: 1;
        }

        .status-badge.active {
            color: #9df6bc;
            background: rgba(34, 197, 94, 0.10);
            border: 1px solid rgba(34, 197, 94, 0.31);
        }

        .status-badge.inactive {
            color: #ffaaaa;
            background: rgba(239, 68, 68, 0.10);
            border: 1px solid rgba(239, 68, 68, 0.31);
        }

        .status-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            flex: 0 0 auto;
        }

        .active .status-dot {
            background: #22c55e;
            box-shadow: 0 0 8px rgba(34, 197, 94, 0.72);
        }

        .inactive .status-dot {
            background: #ef4444;
            box-shadow: 0 0 8px rgba(239, 68, 68, 0.72);
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 9px;
        }

        .stat-box {
            min-height: 86px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 12px 8px;
            text-align: center;
            border: 1px dashed rgba(255, 255, 255, 0.12);
            border-radius: 10px;
            background: rgba(0, 0, 0, 0.37);
        }

        .stat-box--full { grid-column: 1 / -1; }

        .stat-label {
            margin-bottom: 6px;
            color: rgba(255, 255, 255, 0.56);
            font-size: 11px;
        }

        .reservation-note {
            margin-top: 13px;
            padding: 13px 14px;
            border: 1px dashed rgba(255, 255, 255, 0.12);
            border-radius: 10px;
            background: rgba(0, 0, 0, 0.37);
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .reservation-note > svg { width: 22px; height: 22px; flex: none; color: #e4b367; }
        .reservation-note-content { min-width: 0; display: grid; gap: 5px; }
        .reservation-note-heading { color: #e4b367; font-size: 12px; font-weight: 750; }
        .reservation-note-details { color: rgba(255,255,255,.75); font-size: 11px; }
        .reservation-note-hint { margin: 0; color: rgba(255,255,255,.56); font-size: 10.5px; line-height: 1.9; }

        .stat-value {
            direction: rtl;
            font-size: 14px;
            font-weight: 800;
            color: rgba(255, 255, 255, 0.95);
            overflow-wrap: anywhere;
        }

        .progress-wrap {
            margin-top: 13px;
            padding: 13px 14px;
            border: 1px dashed rgba(255, 255, 255, 0.12);
            border-radius: 10px;
            background: rgba(0, 0, 0, 0.26);
        }

        .progress-info {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 9px;
            color: rgba(255, 255, 255, 0.60);
            font-size: 11px;
        }

        .progress-percent {
            direction: rtl;
            color: rgba(255, 255, 255, 0.91);
            font-weight: 800;
        }

        .progress-track {
            position: relative;
            width: 100%;
            height: 8px;
            overflow: hidden;
            border-radius: 999px;
            background: rgba(255, 255, 255, 0.11);
        }

        .progress-bar {
            position: absolute;
            top: 0;
            right: 0;
            height: 100%;
            width: {{ $usageWidth }}%;
            max-width: 100%;
            border-radius: inherit;
            background: linear-gradient(90deg, rgba(87, 166, 255, 0.96), rgba(0, 180, 255, 0.78));
            box-shadow: 0 0 10px rgba(0, 180, 255, 0.24);
        }

        /* Tutorials */
        .tutorial-grid {
            --guide-gap: calc(10 * var(--speedbox-ui-unit, 1px));
            display: flex;
            flex-wrap: wrap;
            gap: var(--guide-gap);
        }

        .tutorial-grid .tutorial-item {
            flex: 1 1 calc((100% - 2 * var(--guide-gap)) / 3 - 1px);
            min-width: 0;
            text-align: center;
            overflow-wrap: anywhere;
        }

        .tutorial-grid .tutorial-item[hidden] {
            display: none;
        }

        .tutorial-item :is(.platform-name, .platform-app) {
            max-width: 100%;
            line-height: 1.5;
        }

        .tutorial-item {
            min-height: 108px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 13px 10px;
            border: 1px dashed rgba(255, 255, 255, 0.13);
            border-radius: 11px;
            outline: none;
            cursor: pointer;
            color: #eaf2ff;
            background: rgba(0, 0, 0, 0.32);
            transition: transform 0.16s ease, background 0.16s ease, border-color 0.16s ease;
        }

        .tutorial-item:hover {
            transform: translateY(-2px);
            background: rgba(255, 255, 255, 0.065);
            border-color: rgba(0, 180, 255, 0.30);
        }

        .platform-icon {
            width: 35px;
            height: 35px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 10px;
            color: rgba(237, 244, 252, 0.94);
            background: rgba(255, 255, 255, 0.07);
            border: 1px solid rgba(255, 255, 255, 0.10);
        }

        .platform-icon svg {
            width: 21px;
            height: 21px;
        }

        .platform-icon .apple-logo {
            width: 18px;
            height: 22px;
        }

        .platform-name {
            font-size: 12.5px;
            font-weight: 800;
        }

        .platform-app {
            direction: ltr;
            color: rgba(255, 255, 255, 0.48);
            font-size: 10px;
            font-weight: 600;
        }

        .platform-icon > span { font-size: 20px; }

        .footer {
            margin-top: 23px;
            text-align: center;
            color: rgba(255, 255, 255, 0.29);
            font-size: 10px;
        }

        @media (max-width: 800px) {
            .page {
                padding: 25px 14px 42px;
                padding-top: calc(25px + env(safe-area-inset-top, 0px));
                padding-bottom: calc(42px + env(safe-area-inset-bottom, 0px));
                padding-left: max(14px, env(safe-area-inset-left, 0px));
                padding-right: max(14px, env(safe-area-inset-right, 0px));
            }

            .subscription-layout {
                grid-template-columns: minmax(0, 1fr) 160px;
            }

            .qr-box {
                width: 150px;
                height: 150px;
            }

            .stats-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

        }

        @media (max-width: 560px) {
            .page {
                padding: 18px 10px 32px;
                padding-top: calc(18px + env(safe-area-inset-top, 0px));
                padding-bottom: calc(32px + env(safe-area-inset-bottom, 0px));
                padding-left: max(10px, env(safe-area-inset-left, 0px));
                padding-right: max(10px, env(safe-area-inset-right, 0px));
            }

            .card {
                margin-bottom: 13px;
                border-radius: 12px;
            }

            .card-header {
                min-height: 58px;
                padding: 15px 12px;
            }

            .card-body {
                padding: 11px;
            }

            .subscription-layout {
                grid-template-columns: 1fr;
                gap: 14px;
            }

            .qr-box {
                grid-row: 1;
                width: 145px;
                height: 145px;
            }

            .subscription-note {
                text-align: center;
            }

            .link-box {
                display: flex;
                align-items: center;
                overflow-x: auto;
                overflow-y: hidden;
                white-space: nowrap;
                text-overflow: clip;
                -webkit-overflow-scrolling: touch;
                scrollbar-width: none;
            }

            .link-box::-webkit-scrollbar {
                display: none;
            }

            .account-strip {
                padding: 10px;
            }

            .username-value {
                max-width: 205px;
                font-size: 11.5px;
            }

            .stats-grid {
                gap: 7px;
            }


            .stat-box {
                min-height: 78px;
                padding: 10px 6px;
            }

            .stat-label {
                font-size: 10.5px;
            }

            .stat-value {
                font-size: 12.5px;
            }

            .tutorial-grid {
                --guide-gap: 8px;
            }

            .tutorial-item {
                min-height: 98px;
            }


        }

        @media (max-width: 360px) {
            .username-value {
                max-width: 150px;
            }

            .tutorial-item {
                padding-inline: 5px;
            }
        }
        .speedbox-online-count{display:inline-flex;align-items:center;justify-content:center;gap:7px;min-width:70px;box-sizing:border-box;border:1px solid #67aee54a;background:#4c9dcc15;color:#9ac8ec;border-radius:8px;padding:5px 9px;font-size:11px;font-weight:700;white-space:nowrap;font-variant-numeric:tabular-nums;direction:ltr;font-family:"Vazirmatn Variable",Vazirmatn,ui-sans-serif,system-ui,sans-serif}.speedbox-online-count i{font-size:10px;flex-shrink:0}.speedbox-online-count bdi{display:inline-block;font:inherit;white-space:nowrap;line-height:1.4}.speedbox-online-count.is-offline{color:#9da7b8;border-color:#ffffff20;background:#ffffff07}.speedbox-online-count.is-at-limit{color:#ffadad;background:#dc5b5b18;border-color:#df73734f}

        .wireguard-profile-grid{--wireguard-profile-gap:clamp(28px,4vw,48px);display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:var(--wireguard-profile-gap);width:100%;max-width:none;margin:24px auto 0}
        .wireguard-profile-grid--single{grid-template-columns:minmax(0,1fr)}
        .subscription-connection-body,.subscription-connection-fields{display:grid;gap:16px;min-width:0}
        .subscription-connection-body .subscription-note,.subscription-profiles-body .subscription-note{margin:0}
        .subscription-connection-field{display:grid;gap:8px;min-width:0;padding:14px;border:1px dashed rgba(255,255,255,.18);border-radius:10px}
        #subscriptionConnection .connection-entry{display:flex;flex-direction:column;gap:6px;padding:0;border:0;background:none;min-width:0}
        #subscriptionConnection .connection-entry > b{display:block;text-align:right;font-size:13px;line-height:1.55;color:var(--muted,#c3cedd);overflow-wrap:anywhere}
        #subscriptionConnection .connection-value{display:flex;align-items:center;gap:10px;flex:1;min-width:0;padding:8px 9px 8px 14px;border:1px solid var(--border,#ffffff29);border-radius:var(--r,10px);background:var(--soft,#0004)}
        #subscriptionConnection .connection-value .link-box{display:block;min-width:0;min-height:0;width:auto;flex:1;padding:0;margin:0;background:transparent;border:none;border-radius:0;text-align:left;white-space:normal;overflow-wrap:anywhere;line-height:1.6;font-size:14px;color:var(--ink,#f5f8ff)}
        #subscriptionConnection .connection-value code{white-space:normal;overflow-wrap:anywhere;user-select:all;font-family:Arial,sans-serif;font-weight:600}
        #subscriptionConnection .connection-value .copy-button{direction:rtl;flex:none;width:40px;min-height:40px;padding:0;margin:0;border-radius:10px;box-shadow:none}
        #subscriptionConnection .connection-value .copy-text{position:absolute;clip-path:inset(50%);width:1px;height:1px;overflow:hidden}
        #subscriptionConnection .connection-value .copy-button.success svg{display:none}
        #subscriptionConnection .connection-value .copy-button.success::before{content:"✓";font-size:17px}
        @media(min-width:870px){
            #subscriptionConnection .outline-fields .connection-entry{justify-content:center;gap:14px;padding:20px;background:var(--soft,#ffffff0a);border:1px solid var(--border,#ffffff29);border-radius:var(--r,10px)}
            #subscriptionConnection .outline-fields .connection-entry > b{font-size:15px;line-height:1.35}
            #subscriptionConnection .outline-fields .connection-value{display:contents}
            #subscriptionConnection .outline-fields .connection-value .link-box{flex:none;width:100%;background:var(--panel,#0005);padding:16px 12px;border-radius:10px;font-size:15px;line-height:1.8}
            #subscriptionConnection .outline-fields .copy-button{width:100%;padding:7px 10px;gap:5px;font-size:13px}
            #subscriptionConnection .outline-fields .copy-text{clip-path:none;position:static;width:auto;height:auto}
        }
        #subscriptionConnection .copy-button:focus-visible{outline:2px solid var(--a,#91dbff);outline-offset:2px}
        #subscriptionConnection .wireguard-profile-grid.wireguard-profile-grid--single{grid-template-columns:minmax(0,1fr)}
        #subscriptionConnection .wireguard-profile-grid{max-width:none}
        #subscriptionConnection select.sb-country[data-country-picker]{margin:0}
        .page #subscriptionConnection .subscription-profiles-body{display:grid;gap:14px}
        .page #subscriptionConnection .subscription-profiles-body .subscription-note{text-align:right}
        .page #subscriptionConnection .wireguard-profile-grid{margin-block:0}
        .page #subscriptionConnection form.subscription-connection-field{display:flex;justify-content:space-between;align-items:center}
        .page #subscriptionConnection form.subscription-connection-field .copy-button{width:auto;margin:0}
        .smart-dns-activation{display:grid;gap:10px}
        .smart-dns-activation form{margin:0}
        .smart-dns-activation .subscription-note{margin:0}
        .smart-dns-register,.smart-dns-register:hover{
            color:#f5fff9;border-color:#60cfad;background:linear-gradient(180deg,#287a65,#185246);
        }
        .smart-dns-register:focus-visible{outline:2px solid #9af3d2;outline-offset:3px}
        .smart-dns-manual summary{width:fit-content;cursor:pointer}
        #smart-dns-manual-registration{display:grid;direction:ltr;grid-template-columns:minmax(0,1fr) clamp(88px,25%,116px);gap:9px;margin-top:9px}
        #smart-dns-manual-registration :is(input,.copy-button){box-sizing:border-box;width:100%;height:44px;min-height:44px;margin:0;border-radius:10px}
        #smart-dns-manual-registration input{min-width:0;color:inherit;font:500 16px Arial,sans-serif;text-align:left;padding-inline:12px}
        #smart-dns-manual-registration .copy-button{direction:rtl;white-space:nowrap;padding:0 10px;font-size:14px;font-weight:700;box-shadow:none}
        #smart-dns-manual-registration .copy-button:disabled{opacity:.6;cursor:wait}
        #smart-dns-manual-registration input:focus-visible{outline:2px solid var(--a,#91dbff);outline-offset:1px}
        #smart-dns-manual summary{line-height:1.8;font-weight:650}
        .smart-dns-manual .subscription-note{margin-top:8px}
        .wireguard-profile-block{display:grid;justify-items:center;align-content:start;gap:16px;width:100%;min-width:0;padding:18px 16px;box-sizing:border-box;text-align:center;border:1px dashed rgba(255,255,255,.14);border-radius:10px;background:rgba(0,0,0,.38)}
        .wireguard-profile-grid:not(.wireguard-profile-grid--single)>.wireguard-profile-block:last-child:nth-child(odd){grid-column:1/-1;width:calc((100% - var(--wireguard-profile-gap))/2);justify-self:center}
        .wireguard-profile-config{display:grid;gap:14px;width:min(100%,280px);min-width:0}
        .wireguard-profile-config .qr-box{width:100%;max-width:100%;height:auto;aspect-ratio:1;box-sizing:border-box}
        .wireguard-profile-config .qr-box img{display:block;width:100%;height:auto;max-width:100%}
        .wireguard-profile-config .copy-button{width:100%;max-width:100%;box-sizing:border-box;text-decoration:none}
        .wireguard-profiles-empty{grid-column:1/-1}
        @media(max-width:600px){
          .wireguard-profile-grid{grid-template-columns:minmax(0,1fr);gap:16px}
          .wireguard-profile-grid:not(.wireguard-profile-grid--single)>.wireguard-profile-block:last-child:nth-child(odd){grid-column:auto;width:100%}
        }
    </style>
    <link rel="stylesheet" href="/speedbox/country-picker.css?v={{ filemtime(public_path('speedbox/country-picker.css')) }}">
    @if($custom)
        <link rel="stylesheet" href="/speedbox/themes/portal.css?v={{ filemtime(public_path('speedbox/themes/portal.css')) }}">
        @if($seasonal)
            <link rel="stylesheet" href="/speedbox/themes/seasonal.css?v={{ filemtime(public_path('speedbox/themes/seasonal.css')) }}">
        @endif
        @if($effect)
            <script defer src="/speedbox/themes/motion.js?v={{ filemtime(public_path('speedbox/themes/motion.js')) }}"></script>
            <script defer src="/speedbox/themes/{{ $effect }}.js?v={{ filemtime(public_path("speedbox/themes/{$effect}.js")) }}"></script>
        @endif
    @endif
</head>
<body data-theme="{{ $theme }}" @class([ucfirst($theme) => $custom, 'digital' => $digital, $theme === 'ducati' ? 'Nitro' : ''])>
<div class="subscription-edge subscription-edge-top" aria-hidden="true"></div>
<div class="subscription-edge subscription-edge-bottom" aria-hidden="true"></div>
@if($custom)
    @if($seasonal)
        <canvas id="season-sky" aria-hidden="true"></canvas>
    @endif
    <main class="portal" data-service="{{ $service_type ?? 'v2ray' }}">
        <header>
            <b>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2 3 6v5q0 7 9 11 9-4 9-11V6zM8 12l3 3 5-6"/></svg>
                وضعیت اشتراک
            </b>
            @include('client.partials.subscription-bot')
        </header>
        <div class="desk">
            <section class="sum panel">
                @include('client.partials.theme-summary')
                @include('client.partials.subscription-reservation')
            </section>
@else
<canvas id="network-canvas"></canvas>

<div class="page">
    <main class="container">

        <section class="card">
            <div class="card-header{{ !empty($telegram_bot_url) ? ' card-header--with-bot' : '' }}">
                <svg class="card-header-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M4 19V9"></path>
                    <path d="M10 19V5"></path>
                    <path d="M16 19v-7"></path>
                    <path d="M22 19H2"></path>
                </svg>
                <span class="card-header-title">وضعیت اشتراک</span>
                @include('client.partials.subscription-bot')
            </div>

            <div class="card-body">
                <div class="account-strip">
                    <div class="username-box">
                        <span class="username-icon">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="12" cy="8" r="4"></circle>
                                <path d="M4.5 21a7.5 7.5 0 0 1 15 0"></path>
                            </svg>
                        </span>
                        <span class="username-text">
                            <span class="username-label">نام کاربری</span>
                            <span class="username-value account-name" title="{{ $username }}">{{ $username }}</span>
                        </span>
                    </div>

                    <span class="status-badge {{ $status === 'active' ? 'active' : 'inactive' }}">
                        <span class="status-dot"></span>
                        <span>{{ $status === 'active' ? 'فعال' : 'غیرفعال' }}</span>
                    </span>
                </div>

                <div class="stats-grid">
                    <div class="stat-box">
                        <div class="stat-label">حجم کل</div>
                        <div class="stat-value">{{ $faTraffic($data_limit) }}</div>
                    </div>

                    @unless(($service_type ?? null) === 'smartdns')
                    <div class="stat-box">
                        <div class="stat-label">حجم مصرفی</div>
                        <div class="stat-value">{{ $faTraffic($data_used) }}</div>
                    </div>

                    <div class="stat-box">
                        <div class="stat-label">حجم باقی‌مانده</div>
                        <div class="stat-value">{{ $faTraffic($data_remaining) }}</div>
                    </div>

                    @endunless
                    <div class="stat-box">
                        <div class="stat-label">تاریخ انقضا</div>
                        <div class="stat-value">{{ $faNumber($expired_date) }}</div>
                    </div>

                    <div class="stat-box{{ ($service_type ?? null) === 'smartdns' ? ' stat-box--full' : '' }}">
                        <div class="stat-label">روزهای باقی‌مانده</div>
                        <div class="stat-value">{{ $remainingDays }}</div>
                    </div>
                    @unless(($service_type ?? null) === 'smartdns')
                    <div class="stat-box">
                        <div class="stat-label">دستگاه‌های آنلاین</div>
                        <span class="speedbox-online-count {{ $onlineState }}" dir="ltr" aria-label="دستگاه‌های آنلاین">
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="2" y="3" width="14" height="12" rx="2"/><path d="M9 15v4M5 19h8"/><rect x="17" y="9" width="5" height="12" rx="1"/></svg>
                            <bdi>{{ $faNumber($onlineCount) }} / {{ $onlineLimit > 0 ? $faNumber($onlineLimit) : '∞' }}</bdi>
                        </span>
                    </div>
                    @endunless
                </div>

                @unless(($service_type ?? null) === 'smartdns')
                <div class="progress-wrap">
                    <div class="progress-info">
                        <span>میزان مصرف ترافیک</span>
                        <span class="progress-percent">٪{{ $faNumber($usage_percent) }}</span>
                    </div>
                    <div class="progress-track">
                        <div class="progress-bar"></div>
                    </div>
                </div>
                @endunless
                @include('client.partials.subscription-reservation')
            </div>
        </section>

@endif

        @if(($service_type ?? 'v2ray') === 'anyconnect')
        <section class="card" id="subscriptionConnection" tabindex="-1">
            <div class="card-header"><span class="card-header-title"><bdi dir="ltr">AnyConnect</bdi></span></div>
            <div class="card-body subscription-connection-body">
                <p class="subscription-note" dir="rtl">برای اتصال از <bdi dir="ltr">Cisco Secure Client</bdi> یا <bdi dir="ltr">OpenConnect</bdi> استفاده کنید.</p>
                @if(!empty($anyconnect_connection))
                <div class="subscription-connection-fields">
                    @foreach($anyconnect_connection['countries'] ?? [] as $country)
                        @include('client.partials.connection-field', ['label'=>$country['name'],'value'=>$country['address']])
                        @if($country['username'] !== $anyconnect_connection['username'])
                            @include('client.partials.connection-field', ['label'=>'نام کاربری','value'=>$country['username']])
                        @endif
                        @foreach(['psk'=>'Secret (L2TP)','remote_id'=>'Remote ID (IKEv2)'] as $key=>$title)
                            @if(!empty($country[$key]))
                                @include('client.partials.connection-field', ['label'=>$title,'value'=>$country[$key],'labelDirection'=>'ltr'])
                            @endif
                        @endforeach
                    @endforeach
                    @foreach(['address' => 'آدرس سرور', 'username' => 'نام کاربری', 'password' => 'رمز عبور'] as $field => $label)
                        @continue(!empty($anyconnect_connection['countries']) && in_array($field,['address','remote_id','psk'],true))
                        @include('client.partials.connection-field', [
                            'label' => $label, 'value' => $anyconnect_connection[$field],
                        ])
                    @endforeach
                </div>
                @else
                    <p class="subscription-note">مشخصات اتصال برای این حساب هنوز آماده نیست.</p>
                @endif
            </div>
        </section>
        @elseif(in_array($service_type ?? 'v2ray', ['ikev2', 'l2tp'], true))
        <section class="card" id="subscriptionConnection" tabindex="-1">
            <div class="card-header"><span class="card-header-title"><bdi dir="ltr">{{ \App\Services\SubscriptionServiceType::label($service_type) }}</bdi></span></div>
            <div class="card-body subscription-connection-body">
                @if($ipsec_connection)
                    @unless($ipsec_connection['active'])
                        <p class="subscription-note">اتصال در حال حاضر فعال نیست.</p>
                    @endunless
                    <p class="subscription-note">
                        در تنظیمات VPN دستگاه،
                        @if($ipsec_connection['psk'])<bdi dir="ltr">L2TP</bdi>@endif
                        @if($ipsec_connection['psk'] && $ipsec_connection['remote_id']) یا @endif
                        @if($ipsec_connection['remote_id'])<bdi dir="ltr">IKEv2</bdi>@endif
                        را انتخاب کنید.
                        @if($ipsec_connection['psk']) <bdi dir="ltr">Secret</bdi> فقط برای <bdi dir="ltr">L2TP</bdi> است.@endif
                    </p>
                    <div class="subscription-connection-fields">
                        @foreach($ipsec_connection['countries'] ?? [] as $country)
                        @include('client.partials.connection-field', ['label'=>$country['name'],'value'=>$country['address']])
                        @if($country['username'] !== $ipsec_connection['username'])
                            @include('client.partials.connection-field', ['label'=>'نام کاربری','value'=>$country['username']])
                        @endif
                        @foreach(['psk'=>'Secret (L2TP)','remote_id'=>'Remote ID (IKEv2)'] as $key=>$title)
                            @if(!empty($country[$key]) && ($key !== 'psk' || empty($ipsec_connection['shared_psk'])))
                                @include('client.partials.connection-field', ['label'=>$title,'value'=>$country[$key],'labelDirection'=>'ltr'])
                            @endif
                        @endforeach
                    @endforeach
                    @if(!empty($ipsec_connection['shared_psk']))
                        @include('client.partials.connection-field', ['label'=>'Secret (L2TP)','value'=>$ipsec_connection['shared_psk'],'labelDirection'=>'ltr'])
                    @endif
                    @foreach(['address' => 'آدرس سرور', 'remote_id' => 'Remote ID (IKEv2)', 'username' => 'نام کاربری', 'password' => 'رمز عبور', 'psk' => 'Secret (L2TP)'] as $field => $label)
                        @continue(!empty($ipsec_connection['countries']) && in_array($field,['address','remote_id','psk'],true))
                            @if(($value = $ipsec_connection[$field] ?? null) !== null)
                                @include('client.partials.connection-field', [
                                    'label' => $label, 'value' => $value,
                                    'labelDirection' => in_array($field, ['psk', 'remote_id'], true) ? 'ltr' : 'rtl',
                                ])
                            @endif
                        @endforeach
                    </div>
                @else
                    <p class="subscription-note">مشخصات اتصال برای این اکانت در دسترس نیست.</p>
                @endif
            </div>
        </section>
        @elseif(($service_type ?? 'v2ray') === 'outline')
        <section class="card" id="subscriptionConnection" tabindex="-1">
            <div class="card-header"><span class="card-header-title">کلیدهای <bdi dir="ltr">Outline</bdi></span></div>
            <div class="card-body subscription-connection-body">
                @include('client.partials.country-picker')
                <div data-country-content>
                @if(empty($countries) || $selectedCountry)
                @if($outline_keys->isNotEmpty())
                    <p class="subscription-note">کلید دستگاه خود را در برنامهٔ <bdi dir="ltr">Outline</bdi> وارد کنید.</p>
                @endif
                <div class="subscription-connection-fields outline-fields">
                    @if($custom && $outline_keys->count() === 1)
                        <svg class="outline-key-icon" viewBox="0 0 96 96" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M48 5C58 13 70 17 84 19v27c0 21-15 36-36 45C27 82 12 67 12 46V19C26 17 38 13 48 5Z" fill="currentColor" fill-opacity=".08"/>
                            <path d="M45 43a14 14 0 1 1 10 10l-6 6h-7v7H30V56Z" stroke="none" fill="currentColor"/>
                            <circle cx="62" cy="36" r="4" stroke="none" fill="var(--panel)"/>
                        </svg>
                    @endif
                    @forelse($outline_keys as $key)
                        @include('client.partials.connection-field', [
                            'label' => 'دستگاه '.$faNumber($key['device']), 'value' => $key['url'],
                            'copyLabel' => 'کپی کلید', 'copySuccess' => 'کلید کپی شد',
                            'copyAriaLabel' => 'کپی کلید دستگاه '.$faNumber($key['device']),
                        ])
                    @empty
                        <p class="subscription-note">کلید فعالی موجود نیست؛ وضعیت اکانت را بررسی کنید.</p>
                    @endforelse
                </div>
                @endif
                </div>
            </div>
        </section>
        @elseif(($service_type ?? 'v2ray') === 'smartdns')
        <section class="card" id="subscriptionConnection" tabindex="-1">
            <div class="card-header"><span class="card-header-title"><bdi dir="ltr">Smart DNS</bdi></span></div>
            <div class="card-body subscription-connection-body">
                @if(session('smart_dns_status') && (empty($smart_dns['active']) || empty($smart_dns['registration_available'])))
                    <p class="subscription-note" role="status">{{ session('smart_dns_status') }}</p>
                @endif
                @if($smart_dns)
                    @foreach(['sync_notice', 'gaming_notice'] as $notice)
                        <p class="subscription-note" role="status" id="smart-dns-{{ $notice }}" @if(empty($smart_dns[$notice])) hidden @endif>{{ $smart_dns[$notice] ?? '' }}</p>
                    @endforeach
                    @if($smart_dns['active'] && !empty($smart_dns['registration_available']))
                        <div class="smart-dns-activation">
                            <p class="subscription-note">ثبت IP را با اینترنتی انجام دهید که قرار است از Smart DNS استفاده کند.</p>
                            <form method="post" id="smart-dns-registration" data-has-ip="{{ ($smart_dns['ip'] ?? $smart_dns['ingress_ip'] ?? null) ? '1' : '0' }}"
                                action="{{ route('smart-dns.activate', ['token' => $smart_dns_token], false) }}">
                                @csrf
                                <button class="copy-button smart-dns-register" type="submit">{{ ($smart_dns['ip'] ?? $smart_dns['ingress_ip'] ?? null) ? 'به‌روزرسانی IP فعلی' : 'ثبت IP فعلی' }}</button>
                            </form>
                            <p id="smart-dns-registration-status" class="subscription-note" role="status" @if(!session('smart_dns_status')) hidden @endif>{{ session('smart_dns_status') }}</p>
                            <details class="smart-dns-manual" id="smart-dns-manual" hidden>
                                <summary>ثبت دستی IP</summary>
                                <p class="subscription-note" id="smart-dns-manual-note">در صورتی که IP شما اشتباه تشخیص داده شد، IP واقعیتان را وارد کنید.</p>
                                <form id="smart-dns-manual-registration">
                                    <input class="link-box" type="text" name="manual_ip" dir="ltr" placeholder="IP" aria-label="IP عمومی" aria-describedby="smart-dns-manual-note" required maxlength="45" autocomplete="off" autocapitalize="off" spellcheck="false">
                                    <button class="copy-button smart-dns-register" type="submit">ثبت IP</button>
                                </form>
                                <p id="smart-dns-manual-status" class="subscription-note" role="status" hidden></p>
                            </details>
                        </div>
                    @elseif($smart_dns['active'])
                        <p class="subscription-note">ثبت IP پس از تنظیم دامنهٔ HTTPS برای سرویس فعال می‌شود.</p>
                    @endif
                    <div @class(['subscription-connection-fields', 'dns-fields', 'dns-pair' => !empty($smart_dns['primary']) && !empty($smart_dns['secondary']), 'has-doh' => !empty($smart_dns['doh']) || !empty($smart_dns['ingress_doh'])])>
                        @foreach(['primary' => 'DNS اصلی', 'secondary' => 'DNS پشتیبان', 'ip' => 'IP ثبت‌شده', 'ingress_ip' => 'IP ثبت‌شده در ورودی دوم', 'doh' => 'آدرس اختصاصی DoH', 'ingress_doh' => 'آدرس اختصاصی DoH ورودی دوم'] as $key => $label)
                            @if(in_array($key, ['ip', 'ingress_ip'], true))
                                <div id="smart-dns-field-{{ $key }}" @if(empty($smart_dns[$key])) hidden @endif>
                                    @include('client.partials.connection-field', ['label' => $label, 'value' => $smart_dns[$key] ?? ''])
                                </div>
                            @elseif(!empty($smart_dns[$key]))
                                @include('client.partials.connection-field', ['label' => $label, 'value' => $smart_dns[$key]])
                            @endif
                        @endforeach
                        @if(!empty($smart_dns['ios_profile']))
                            <form class="subscription-connection-field" method="post" action="{{ route('smart-dns.profile', [], false) }}">
                                @csrf
                                <input type="hidden" name="ticket" value="{{ $smart_dns['ios_profile'] }}">
                                <b>پروفایل <bdi dir="ltr">iOS</bdi></b>
                                <button class="copy-button" type="submit" aria-label="دانلود پروفایل iOS">دانلود</button>
                            </form>
                        @endif
                    </div>
                @else
                    <p class="subscription-note">سرویس DNS فعال برای این اکانت موجود نیست.</p>
                @endif
            </div>
        </section>
        @elseif(($service_type ?? 'v2ray') === 'openvpn')
        <section class="card" id="subscriptionConnection" tabindex="-1">
            <div class="card-header"><span class="card-header-title">پروفایل‌های <bdi dir="ltr">OpenVPN</bdi></span></div>
            <div class="card-body subscription-profiles-body">
                @include('client.partials.country-picker')
                <div data-country-content>
                @if(empty($countries) || $selectedCountry)
                <p class="subscription-note">فایل دستگاه خود را در <bdi dir="ltr">OpenVPN Connect</bdi> وارد کنید.</p>
                <div class="wireguard-profile-grid {{ count($openvpn_profiles) === 1 ? 'wireguard-profile-grid--single' : '' }}">
                    @forelse($openvpn_profiles as $profile)
                        <div class="wireguard-profile-block">
                            @if($custom)
                                <svg class="ovpn-icon" viewBox="0 0 76 86" fill="none" aria-hidden="true">
                                    <path d="M18 4h26l20 20v50a8 8 0 0 1-8 8H18a8 8 0 0 1-8-8V12a8 8 0 0 1 8-8Z" stroke="currentColor" stroke-width="3" fill="currentColor" fill-opacity=".08"/>
                                    <path d="M44 4v15a5 5 0 0 0 5 5h15M22 22h10M22 31h18" stroke="currentColor" stroke-width="3" stroke-linecap="round"/>
                                    <rect x="2" y="42" width="72" height="26" rx="7" fill="currentColor"/>
                                    <text x="38" y="60" text-anchor="middle" direction="ltr" font-size="14" font-family="Arial,sans-serif" font-weight="bold" fill="var(--panel)">OVPN</text>
                                </svg>
                            @endif
                            <b>دستگاه {{ $faNumber($profile['device']) }}</b>
                            <div class="wireguard-profile-config">
                                <a class="copy-button" href="{{ $profile['download'] }}" rel="nofollow noreferrer">دانلود پروفایل</a>
                            </div>
                        </div>
                    @empty
                        <p class="subscription-note wireguard-profiles-empty">پروفایل اتصال فعالی موجود نیست.</p>
                    @endforelse
                </div>
                @endif
                </div>
            </div>
        </section>
        @elseif(($service_type ?? 'v2ray') === 'wireguard')
        <section class="card" id="subscriptionConnection" tabindex="-1">
            <div class="card-header"><span class="card-header-title">پروفایل‌های WireGuard</span></div>
            <div class="card-body subscription-profiles-body">
                @include('client.partials.country-picker')
                <div data-country-content>
                @if(empty($countries) || $selectedCountry)
                <p class="subscription-note">در برنامه رسمی WireGuard، فایل را وارد کنید یا QR همان دستگاه را اسکن کنید. هر پروفایل مخصوص یک دستگاه است.</p>
                <div class="wireguard-profile-grid {{ count($wireguard_profiles) === 1 ? 'wireguard-profile-grid--single' : '' }}">
                @forelse($wireguard_profiles as $profile)
                <div class="wireguard-profile-block">
                    <b>{{ $faNumber($profile['name']) }}</b>
                    <div class="wireguard-profile-config">
                        <div class="qr-box"><img src="data:image/svg+xml;base64,{{ $profile['qr'] }}" alt="QR پیکربندی WireGuard"></div>
                        <a class="copy-button" href="{{ $profile['download'] }}" download>دانلود پروفایل</a>
                    </div>
                </div>
                @empty
                <p class="subscription-note wireguard-profiles-empty">پروفایل اتصال فعالی موجود نیست؛ وضعیت حساب یا سرویس را از پشتیبانی پیگیری کنید.</p>
                @endforelse
                </div>
                @endif
                </div>
            </div>
        </section>
        @elseif(($service_type ?? 'v2ray') === 'v2ray')
        <section class="{{ $custom ? 'linkpanel panel' : 'card' }}">
            <div class="{{ $custom ? 'heading' : 'card-header' }}">
                <svg class="card-header-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M10 13a5 5 0 0 0 7.07.07l2-2A5 5 0 0 0 12 4l-1.15 1.15"></path>
                    <path d="M14 11a5 5 0 0 0-7.07-.07l-2 2A5 5 0 0 0 12 20l1.15-1.15"></path>
                </svg>
                <span class="card-header-title">لینک اشتراک</span>
            </div>

            <div class="{{ $custom ? 'tools' : 'card-body' }}">
                <div class="{{ $custom ? 'link-content' : 'subscription-layout' }}">
                    <div class="{{ $custom ? 'acts' : 'subscription-main' }}">
                        <p class="{{ $custom ? 'instructions' : 'subscription-note' }}">
                            {{ $custom ? 'لینک را در برنامه وارد کنید یا کد را اسکن کنید.' : 'لینک زیر یا QR CODE را داخل برنامه موردنظر وارد کنید.' }}
                        </p>

                        <div class="{{ $custom ? 'address' : 'link-box' }}" dir="ltr" title="{{ $subscription_url }}">
                            <span class="subscription-url">{{ $subscription_url }}</span>
                        </div>

                        <button type="button" id="copyButton" class="{{ $custom ? 'copy' : 'copy-button' }}" onclick="copySubscription(this)">
                            <svg class="{{ $custom ? 'svgcopy' : 'copy-icon' }}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <rect x="9" y="9" width="11" height="11" rx="2"></rect>
                                <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path>
                            </svg>
                            <span class="copy-text">کپی لینک اشتراک</span>
                        </button>
                    </div>

                    <div class="{{ $custom ? 'code' : 'qr-box' }}">
                        <img src="data:image/svg+xml;base64,{{ $qr_code }}" alt="QR Code">
                    </div>
                </div>
            </div>
        </section>

        @endif

        @if(!empty($connection_guides))
        <section class="{{ $custom ? 'learn panel' : 'card' }}">
            <div class="{{ $custom ? 'heading' : 'card-header' }}">
                <svg class="card-header-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path>
                    <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2Z"></path>
                </svg>
                <span class="card-header-title">راهنمای اتصال</span>
            </div>

            <div class="{{ $custom ? 'lessons' : 'card-body' }}">
                <div class="tutorial-grid">
                    @foreach($connection_guides as $platform => $guide)
                        <button type="button" class="tutorial-item" id="guide-card-{{ $platform }}"
                            onclick="openTutorial(this.dataset.platform, this)" data-platform="{{ $platform }}">
                            <span class="platform-icon">@include('client.partials.guide-platform-icon')</span>
                            <span class="platform-name">{{ $guide['platform_label'] }}</span>
                            @if($guide['card_app'] !== '')
                                <span class="platform-app">{{ $guide['card_app'] }}</span>
                            @endif
                        </button>
                    @endforeach
                </div>
            </div>
        </section>
        @endif
        @if($custom)
        </div>
        <div class="notice">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M12 2 3 6v5q0 7 9 11 9-4 9-11V6zM8 12l3 3 5-6"/></svg>
            لینک اشتراک خود را هرگز در اختیار دیگران قرار ندهید
        </div>
        @else
        <div class="footer">لینک اشتراک خود را هرگز در اختیار دیگران قرار ندهید</div>
        @endif
        @include('partials.speedbox-brand')

    </main>
@unless($custom)
</div>
@endunless

@if(!empty($connection_guides))
<div id="tutorialModal" class="subscription-guide-dialog" onclick="handleBackdropClick(event)" dir="rtl" aria-hidden="true">
    <div class="guide-dialog-frame">
        <div class="guide-dialog-panel" role="dialog" aria-modal="true" aria-labelledby="tutorialModalTitle">
            <div class="guide-dialog-header">
                <div class="guide-dialog-title">
                    <span id="modalPlatformIcon" class="modal-platform-icon"></span>
                    <span id="tutorialModalTitle" tabindex="-1">راهنمای اتصال</span>
                </div>
            </div>

            <div class="guide-dialog-content">
                <div class="section-block">
                    <div class="app-summary">
                        <div class="app-summary-name">
                            <span id="modalAppIcon" class="app-summary-badge"></span>
                            <span class="app-name-text">
                                <strong id="modalAppName">—</strong>
                                <span id="modalAppHint">برنامه پیشنهادی برای اتصال</span>
                            </span>
                        </div>

                        <div class="guide-actions">
                        <a id="modalDownload" class="btn-mini guide-action" target="_blank" rel="noopener noreferrer" hidden>
                            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M12 3v12m-5-5 5 5 5-5M5 16v4h14v-4" />
                            </svg>
                            <span id="modalDownloadLabel"></span>
                        </a>
                        @if(($service_type ?? 'v2ray') === 'v2ray')
                        <button type="button" class="btn-mini" onclick="copySubscription(this)">
                            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <rect x="9" y="9" width="11" height="11" rx="2" />
                                <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1" />
                            </svg>
                            <span id="modalConnectionAction" class="copy-text"></span>
                        </button>
                        @else
                            <a id="modalConnectionAction" class="btn-mini guide-action" href="#subscriptionConnection" onclick="closeTutorial(false)"></a>
                        @endif
                        </div>
                    </div>
                </div>

                <div class="section-block">
                    <div class="section-head">
                        <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                          <path d="M9 11l3 3L22 4M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11" />
                        </svg>
                        <span>مراحل اتصال</span>
                    </div>

                    <ol id="modalSteps" class="guide-steps"></ol>
                </div>

                <div id="speedboxFeaturesBlock" class="section-block" style="display: none;">
                    <div class="section-head">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M13 2 4.5 13H11l-1 9L19.5 11H13l0-9Z"></path>
                        </svg>
                        <span id="guideNotesTitle">نکات تکمیلی</span>
                    </div>

                    <ul id="speedboxFeatures" class="speedbox-features"></ul>
                </div>

            </div>

            <div class="guide-dialog-dismiss">
                <button type="button" onclick="closeTutorial()">بازگشت</button>
            </div>
        </div>
    </div>
</div>
@endif

<script>
    const subscriptionUrl = @json($subscription_url);

    const singleLineValues = document.querySelectorAll('.account-name, .subscription-url');
    function updateValueFocus() {
        singleLineValues.forEach(value => {
            if (value.scrollWidth > value.clientWidth) value.tabIndex = 0;
            else value.removeAttribute('tabindex');
        });
    }
    singleLineValues.forEach(value => {
        value.addEventListener('blur', () => { value.scrollLeft = 0; });
    });
    updateValueFocus();
    document.fonts?.ready.then(updateValueFocus);
    window.addEventListener('resize', updateValueFocus);

    const tutorials = @json((object) ($connection_guides ?? []));
    const guideService = @json($service_type ?? 'v2ray');
    let lastGuideButton = null;

    function faNumber(value) {
        return String(value).replace(/[0-9]/g, digit => '۰۱۲۳۴۵۶۷۸۹'[Number(digit)]);
    }

    const copyFeedback = new WeakMap();

    const smartDnsRegistration = document.getElementById('smart-dns-registration');
    const smartDnsManual = document.getElementById('smart-dns-manual-registration');
    async function registerSmartDns(event) {
        event.preventDefault();
        const autoButton = smartDnsRegistration.querySelector('button');
        const manualButton = smartDnsManual.querySelector('button');
        if (autoButton.disabled) return;
        const manual = event.currentTarget === smartDnsManual;
        const status = document.getElementById(manual ? 'smart-dns-manual-status' : 'smart-dns-registration-status');
        const manualIp = manual ? smartDnsManual.elements.manual_ip.value.trim() : null;
        autoButton.disabled = manualButton.disabled = true;
        status.hidden = false;
        status.textContent = !manual && smartDnsRegistration.dataset.hasIp === '1'
            ? 'در حال به‌روزرسانی IP فعلی…'
            : manual ? 'در حال ثبت IP واردشده…' : 'در حال ثبت IP فعلی…';
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 12000);
        let stage = 'panel';

        try {
            const body = new URLSearchParams({ _token: smartDnsRegistration.elements._token.value });
            if (manual) {
                body.set('manual_ip', manualIp);
            } else {
                const challenge = await fetch(smartDnsRegistration.action, {
                    method: 'POST',
                    headers: { Accept: 'application/json' },
                    body: new URLSearchParams({ _token: body.get('_token'), dns_challenge: '1' }),
                    signal: controller.signal,
                });
                if (!challenge.ok) throw new Error(String(challenge.status));
                const { endpoints, partial } = await challenge.json();
                stage = 'dns';
                const results = await Promise.allSettled(endpoints.map(async ({ id, url }) => {
                    const response = await fetch(url, { credentials: 'omit', redirect: 'error', referrerPolicy: 'no-referrer', signal: controller.signal });
                    if (!response.ok) throw new Error(String(response.status));
                    const proof = await response.text();
                    if (!proof.startsWith('sbip1:')) throw new Error('invalid-response');
                    return { id, proof };
                }));
                const verified = results.filter(result => result.status === 'fulfilled');
                if (!verified.length) throw results[0]?.reason ?? new Error('invalid-response');
                for (const { value: { id, proof } } of verified) body.set(`dns_proofs[${id}]`, proof);
                if (partial || verified.length < endpoints.length) body.set('dns_partial', '1');
            }
            stage = 'register';
            const response = await fetch(smartDnsRegistration.action, {
                method: 'POST', headers: { Accept: 'application/json' }, body,
                redirect: 'error', signal: controller.signal,
            });
            if (!response.ok && ![403, 409, 422].includes(response.status)) throw new Error(String(response.status));
            const data = await response.json();
            status.textContent = data.message;
            if (!response.ok) return;

            for (const key of ['sync_notice', 'gaming_notice']) {
                const note = document.getElementById('smart-dns-' + key);
                if (note) {
                    note.textContent = data[key] || '';
                    note.hidden = !data[key];
                }
            }
            for (const key of ['ip', 'ingress_ip']) {
                const field = document.getElementById(`smart-dns-field-${key}`);
                const value = data[key] ?? '';
                field.querySelector('code').textContent = value;
                field.querySelector('[data-copy-value]').dataset.copyValue = value;
                field.hidden = !value;
            }
            smartDnsRegistration.dataset.hasIp = data.ip || data.ingress_ip ? '1' : '0';
            autoButton.textContent = smartDnsRegistration.dataset.hasIp === '1' ? 'به‌روزرسانی IP فعلی' : 'ثبت IP فعلی';
        } catch (error) {
            const detail = /^(\d{3}|invalid-response)$/.test(error?.message) ? error.message : error?.name;
            console.warn('Smart DNS registration', stage, detail);
            status.textContent = 'ارتباط برقرار نشد. دوباره تلاش کنید.';
        } finally {
            clearTimeout(timeout);
            autoButton.disabled = manualButton.disabled = false;
        }
    }
    if (smartDnsRegistration && smartDnsManual) {
        smartDnsRegistration.addEventListener('submit', registerSmartDns);
        smartDnsManual.addEventListener('submit', registerSmartDns);
        document.getElementById('smart-dns-manual').hidden = false;
    }

    async function copySubscription(button) {
        const textElement = button ? button.querySelector('.copy-text') : null;
        const previous = button ? copyFeedback.get(button) : null;
        if (previous) clearTimeout(previous.timer);
        const originalText = previous?.originalText ?? textElement?.textContent ?? '';
        const copyValue = button?.dataset.copyValue ?? subscriptionUrl;

        try {
            if (navigator.clipboard && window.isSecureContext) {
                await navigator.clipboard.writeText(copyValue);
            } else {
                const textarea = document.createElement('textarea');
                textarea.value = copyValue;
                textarea.style.position = 'fixed';
                textarea.style.opacity = '0';
                document.body.appendChild(textarea);
                textarea.focus();
                textarea.select();
                try {
                    if (!document.execCommand('copy')) throw new Error('Copy failed');
                } finally {
                    textarea.remove();
                }
            }

            if (button) button.classList.add('success');
            if (textElement) textElement.textContent = button?.dataset.copySuccess ?? (button?.dataset.copyValue ? 'کپی شد' : 'لینک کپی شد');

        } catch (error) {
            button?.classList.remove('success');
            if (textElement) textElement.textContent = 'کپی انجام نشد';
        }

        if (button) {
            const timer = setTimeout(() => {
                button.classList.remove('success');
                if (textElement) textElement.textContent = originalText;
                copyFeedback.delete(button);
            }, 1700);
            copyFeedback.set(button, { originalText, timer });
        }
    }

    function guideLink(url, label) {
        const link = document.createElement('a');
        link.href = url;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        link.textContent = label;
        return link;
    }

    function openTutorial(platform, button = document.getElementById('guide-card-' + platform)) {
        const tutorial = tutorials[platform];
        const modal = document.getElementById('tutorialModal');
        if (!tutorial || !button || !modal) return;

        const steps = document.getElementById('modalSteps');
        const featuresBlock = document.getElementById('speedboxFeaturesBlock');
        const featuresList = document.getElementById('speedboxFeatures');
        const icon = button.querySelector('.platform-icon');
        lastGuideButton = button;

        document.getElementById('tutorialModalTitle').textContent = tutorial.title;
        const copyPlatformIcon = () => Array.from(icon.childNodes, node => node.cloneNode(true));
        document.getElementById('modalPlatformIcon').replaceChildren(...copyPlatformIcon());
        const appIcon = document.getElementById('modalAppIcon');
        appIcon.replaceChildren(...copyPlatformIcon());
        if (tutorial.app_icon_url) {
            const image = document.createElement('img');
            image.alt = '';
            image.hidden = true;
            image.className = 'app-summary-app-icon';
            image.addEventListener('load', () => {
                if (image.parentNode !== appIcon) return;
                image.hidden = false;
                appIcon.replaceChildren(image);
            }, { once: true });
            image.addEventListener('error', () => image.remove(), { once: true });
            appIcon.append(image);
            image.src = tutorial.app_icon_url;
        }
        document.getElementById('modalAppName').textContent = tutorial.app || 'تنظیمات دستگاه';
        document.getElementById('modalAppHint').hidden = !tutorial.app;
        const presentation = window.SpeedBoxSubscriptionGuide;
        document.getElementById('guideNotesTitle').textContent = presentation.notesTitle(tutorial, guideService);
        document.getElementById('modalConnectionAction').textContent = presentation.connectionAction(guideService).label;

        const download = document.getElementById('modalDownload');
        const downloadUrl = presentation.https(tutorial.download_url);
        document.getElementById('modalDownloadLabel').textContent = presentation.downloadLabel;
        download.hidden = !downloadUrl;
        if (download.hidden) download.removeAttribute('href');
        else download.href = downloadUrl;
        steps.replaceChildren(...tutorial.steps.map((step, index) => {
            const item = document.createElement('li');
            item.className = 'guide-step';
            const number = document.createElement('span');
            number.className = 'step-number';
            number.textContent = faNumber(index + 1);
            const body = document.createElement('span');
            body.className = 'guide-step-text';
            for (const part of presentation.linkParts(presentation.stepText(step, downloadUrl), downloadUrl)) {
                body.append(part.url ? guideLink(part.url, part.text) : part.text);
            }
            item.append(number, body);
            return item;
        }));

        featuresList.replaceChildren(...tutorial.notes.map(note => {
            const item = document.createElement('li');
            item.className = 'speedbox-feature-item';
            item.textContent = note;
            return item;
        }));
        featuresBlock.style.display = tutorial.notes.length ? 'block' : 'none';

        modal.classList.add('show');
        modal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('modal-open');
        modal.scrollTop = 0;
        document.getElementById('tutorialModalTitle').focus({ preventScroll: true });
    }

    function closeTutorial(restoreFocus = true) {
        const modal = document.getElementById('tutorialModal');
        if (!modal?.classList.contains('show')) return;

        modal.classList.remove('show');
        modal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('modal-open');
        if (restoreFocus) lastGuideButton?.focus({ preventScroll: true });
    }

    function handleBackdropClick(event) {
        if (event.target === event.currentTarget) closeTutorial();
    }

    document.addEventListener('keydown', event => {
        const modal = document.getElementById('tutorialModal');
        if (!modal?.classList.contains('show')) return;

        if (event.key === 'Escape') {
            closeTutorial();
        } else if (event.key === 'Tab') {
            const controls = Array.from(modal.querySelectorAll('button, a[href]'));
            const first = controls[0];
            const last = controls.at(-1);
            if (event.shiftKey && (document.activeElement === first || document.activeElement?.id === 'tutorialModalTitle')) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        }
    });

    /* همان network canvas پنل، به‌صورت مستقل برای این Blade */
    (function initCanvas() {
        const cvs = document.getElementById('network-canvas');
        if (!cvs) return;

        const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (reduce) return;

        const ctx = cvs.getContext('2d');
        let w = 0;
        let h = 0;
        let particles = [];
        let rafId = null;
        let lastTs = 0;
        const FRAME_MS = 1000 / 30;

        function settings() {
            const mobile = window.innerWidth <= 600;
            return {
                maxDist: 140,
                count: 70,
                speed: mobile ? 0.18 : 0.28
            };
        }

        let opts = settings();

        function resize() {
            w = window.innerWidth;
            h = window.innerHeight;

            const dpr = Math.min(window.devicePixelRatio || 1, 2);
            cvs.width = Math.floor(w * dpr);
            cvs.height = Math.floor(h * dpr);
            cvs.style.width = w + 'px';
            cvs.style.height = h + 'px';
            ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        }

        class Particle {
            constructor() {
                this.x = Math.random() * w;
                this.y = Math.random() * h;
                this.vx = (Math.random() - 0.5) * opts.speed;
                this.vy = (Math.random() - 0.5) * opts.speed;
            }

            update() {
                this.x += this.vx;
                this.y += this.vy;

                if (this.x < 0 || this.x > w) this.vx *= -1;
                if (this.y < 0 || this.y > h) this.vy *= -1;
            }

            draw() {
                ctx.beginPath();
                ctx.arc(this.x, this.y, 1.6, 0, Math.PI * 2);
                ctx.fillStyle = '#00b894';
                ctx.fill();
            }
        }

        function initParticles() {
            opts = settings();
            particles = [];
            for (let i = 0; i < opts.count; i++) particles.push(new Particle());
        }

        function connect() {
            for (let i = 0; i < particles.length; i++) {
                for (let j = i + 1; j < particles.length; j++) {
                    const dx = particles[i].x - particles[j].x;
                    const dy = particles[i].y - particles[j].y;
                    const dist = Math.hypot(dx, dy);

                    if (dist < opts.maxDist) {
                        ctx.globalAlpha = 1 - dist / opts.maxDist;
                        ctx.beginPath();
                        ctx.moveTo(particles[i].x, particles[i].y);
                        ctx.lineTo(particles[j].x, particles[j].y);
                        ctx.lineWidth = 1;
                        ctx.strokeStyle = '#00b894';
                        ctx.stroke();
                    }
                }
            }
            ctx.globalAlpha = 1;
        }

        function loop(ts) {
            if (!lastTs || ts - lastTs > FRAME_MS) {
                ctx.clearRect(0, 0, w, h);
                for (const particle of particles) {
                    particle.update();
                    particle.draw();
                }
                connect();
                lastTs = ts;
            }
            rafId = requestAnimationFrame(loop);
        }

        function handleVisibility() {
            if (document.hidden) {
                if (rafId) {
                    cancelAnimationFrame(rafId);
                    rafId = null;
                }
            } else if (!rafId) {
                rafId = requestAnimationFrame(loop);
            }
        }

        let resizeTimer = null;
        function handleResize() {
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(() => {
                resize();
                initParticles();
            }, 120);
        }

        resize();
        initParticles();
        rafId = requestAnimationFrame(loop);

        document.addEventListener('visibilitychange', handleVisibility);
        window.addEventListener('resize', handleResize, { passive: true });
    })();
</script>

@if(!empty($countries))
<script>
(() => {
    const select = document.querySelector('[data-country-picker]');
    if (!select) return;
    const box = document.querySelector('[data-country-content]');
    const firstCountry = select.querySelector('option:enabled');
    if (firstCountry && window.ResizeObserver && CSS.supports('selector(select::picker(select))')) {
        const syncCorners = () => {
            const area = getComputedStyle(select, '::picker(select)').positionArea;
            const above = area ? /^(start|block-start|top)\b/.test(area)
                : firstCountry.getBoundingClientRect().top < select.getBoundingClientRect().top;
            select.classList.toggle('opens-up', above);
        };
        new ResizeObserver(([entry]) => {
            if (entry.contentRect.height) {
                syncCorners();
                window.addEventListener('resize', syncCorners);
                window.addEventListener('scroll', syncCorners, {passive: true});
            } else {
                window.removeEventListener('resize', syncCorners);
                window.removeEventListener('scroll', syncCorners);
                select.classList.remove('opens-up');
            }
        }).observe(firstCountry);
    }
    let active;
    select.addEventListener('change', async () => {
        active?.abort();
        const controller = active = new AbortController();
        const url = new URL(location.href);
        url.searchParams.set('country',select.value);
        box.replaceChildren();
        const timer = setTimeout(() => { if (active === controller) box.textContent='در حال آماده‌سازی اطلاعات اتصال…'; },2000);
        try {
            const response = await fetch(url,{signal:controller.signal,cache:'no-store'});
            if (!response.ok) throw Error();
            const doc = new DOMParser().parseFromString(await response.text(),'text/html');
            const content = doc.querySelector('[data-country-content]');
            if (!content) throw Error();
            if (active === controller) box.replaceChildren(...content.childNodes);
        } catch (error) {
            if (active !== controller) return;
            select.value = '';
            box.textContent = 'دریافت اطلاعات اتصال ناموفق بود. دوباره انتخاب کنید.';
        } finally { clearTimeout(timer); }
    });
})();
</script>
@endif
</body>
</html>





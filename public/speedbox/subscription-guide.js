(() => {
    const downloadLabel = 'دانلود برنامه';
    const profilesLabel = 'مشاهده پروفایل‌های دستگاه';
    const connectionLabel = 'مشاهده مشخصات اتصال';
    const actions = {
        v2ray: { label: 'کپی لینک اشتراک', copy: true, sample: 'https://subscription.example.test/s/demo' },
        wireguard: { label: profilesLabel, sample: 'sample.conf' },
        openvpn: { label: profilesLabel, sample: 'sample.ovpn' },
        outline: { label: 'مشاهده کلیدهای دستگاه', sample: 'ss://demo' },
        smartdns: { label: 'مشاهده تنظیمات DNS', sample: '192.0.2.53' },
    };
    const connectionDetails = { label: connectionLabel, sample: 'vpn.example.test' };

    function https(value) {
        const url = (value ?? '').trim();
        if (!/^https:\/\/[^\s/]/i.test(url) || /\s/.test(url)) return '';
        try {
            return new URL(url).hostname ? url : '';
        } catch {
            return '';
        }
    }

    function stepText(step, downloadUrl) {
        const url = https(step.url);
        return url && url !== downloadUrl ? step.text + '\n' + url : step.text;
    }

    function trimLinkEnd(value) {
        let url = value.replace(/[.,;:!?،؛؟»]+$/u, '');
        for (const [open, close] of [['(', ')'], ['[', ']'], ['{', '}']]) {
            const count = char => url.split(char).length - 1;
            while (url.endsWith(close) && count(close) > count(open)) {
                url = url.slice(0, -1);
            }
        }
        return url;
    }

    function linkParts(text, downloadUrl) {
        const parts = [];
        let start = 0;
        for (const match of text.matchAll(/https:\/\/[^\s<>"'«»،؛؟\u200e\u200f]+/giu)) {
            const url = https(trimLinkEnd(match[0]));
            if (!url) continue;
            if (match.index > start) parts.push({ text: text.slice(start, match.index) });
            parts.push(url === downloadUrl ? { text: 'دکمهٔ «' + downloadLabel + '»' } : { text: url, url });
            start = match.index + url.length;
        }
        if (start < text.length) parts.push({ text: text.slice(start) });
        return parts;
    }

    function notesTitle(guide, service) {
        const title = (guide.notes_title ?? '').trim();
        if (title) return title;
        const app = (guide.app ?? '').trim();
        const speedbox = guide.card_app === 'SPEEDBOX' || app === 'SPEEDBOX' ||
            app === '(مخصوص گوشی و اندروید تی وی) SPEEDBOX';
        return service === 'v2ray' && speedbox ? 'ویژگی‌های برنامه SPEEDBOX' : 'نکات تکمیلی';
    }

    function connectionAction(service) {
        return Object.hasOwn(actions, service) ? actions[service] : connectionDetails;
    }

    window.SpeedBoxSubscriptionGuide = { connectionAction, https, downloadLabel, linkParts, notesTitle, stepText };
})();

document.addEventListener('DOMContentLoaded', function() {
    // Sertakan parameter id / slug agar halaman artikel terdeteksi spesifik
    const rawPage = window.location.pathname.split("/").pop() || 'index.html';
    const urlParams = new URLSearchParams(window.location.search);
    const idParam = urlParams.get('id') || urlParams.get('slug') || '';
    const page = idParam ? (rawPage + '?' + (urlParams.get('id') ? 'id=' : 'slug=') + idParam) : rawPage;
    const sessionKey = 'tracked_' + page;

    if (!sessionStorage.getItem(sessionKey)) {
        const refCode = urlParams.get('ref') || localStorage.getItem('agen_ref') || 'Organik';

        // Deteksi SERP & Kata Kunci dari document.referrer maupun parameter URL
        let refHost = '';
        let serpName = 'Direct';
        let searchKeyword = urlParams.get('utm_term') || urlParams.get('keyword') || '';

        if (document.referrer) {
            try {
                const refUrl = new URL(document.referrer);
                refHost = refUrl.hostname.toLowerCase();
                const refParams = refUrl.searchParams;
                const qParam = refParams.get('q') || refParams.get('p') || refParams.get('query') || refParams.get('text') || refParams.get('wd') || '';
                if (!searchKeyword && qParam) {
                    searchKeyword = qParam.trim();
                }

                if (refHost.includes('google.')) serpName = 'Google';
                else if (refHost.includes('bing.')) serpName = 'Bing';
                else if (refHost.includes('yahoo.')) serpName = 'Yahoo';
                else if (refHost.includes('duckduckgo.')) serpName = 'DuckDuckGo';
                else if (refHost.includes('yandex.')) serpName = 'Yandex';
                else if (refHost.includes('baidu.')) serpName = 'Baidu';
                else if (refHost.includes('instagram.')) serpName = 'Instagram';
                else if (refHost.includes('facebook.') || refHost.includes('fb.')) serpName = 'Facebook';
                else if (refHost.includes('tiktok.')) serpName = 'TikTok';
                else if (refHost.includes('youtube.') || refHost.includes('youtu.be')) serpName = 'YouTube';
                else if (refHost.includes('whatsapp.') || refHost.includes('wa.me')) serpName = 'WhatsApp';
                else serpName = refHost;
            } catch (e) {
                refHost = 'Referral';
                serpName = 'Referral';
            }
        }

        const utmSource = urlParams.get('utm_source') || (refHost || 'Direct');

        // Susun Data Jejak Digital (Footprint)
        const data = {
            device: /Mobile|Android|iP(hone|od)|IEMobile|BlackBerry|Kindle/i.test(navigator.userAgent) ? 'Mobile' : 'Desktop',
            os_browser: navigator.userAgent,
            language: navigator.language || 'Unknown',
            timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'Unknown',
            time: new Date().toISOString(),
            page_viewed: page,
            source: utmSource,
            search_engine: serpName,
            keyword: searchKeyword,
            campaign: refCode,
            traffic_type: document.referrer ? 'Referral/Search' : 'Direct',
            location: 'Memuat...',
            isp: 'Memuat...'
        };

        // Melacak IP, Lokasi Kota/Negara, dan ISP menggunakan API publik
        fetch('https://ipapi.co/json/')
            .then(res => res.json())
            .then(geo => {
                data.location = (geo.city ? geo.city + (geo.region ? ', ' + geo.region : '') + ', ' + geo.country_name : 'Unknown');
                data.isp = geo.org || 'Unknown';
                kirimDataTracker(data);
            })
            .catch(() => {
                data.location = 'Gagal dilacak';
                data.isp = 'Gagal dilacak';
                kirimDataTracker(data);
            });

        function kirimDataTracker(trackerData) {
            fetch('save_tracker.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(trackerData)
            })
            .then(res => res.json())
            .then(res => { if (res.status === 'success') sessionStorage.setItem(sessionKey, 'true'); })
            .catch(e => console.error('Mata AI Error:', e));
        }
    }
});

<?php declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!empty($_SESSION['adsbooster_consent'])) {
    return;
}
?>
<!-- Cookie Consent Banner -->
<div id="cookie-consent-banner" class="d-none" role="dialog" aria-label="Cookie Consent" aria-describedby="cookie-banner-desc">
    <div id="cookie-banner-main">
        <div class="container max-w-1200-px">
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-3">
                <div class="d-flex align-items-start gap-3 flex-grow-1">
                    <div class="flex-shrink-0 pt-1">
                        <i class="ph ph-cookie" style="font-size:28px;color:var(--main-600);"></i>
                    </div>
                    <div>
                        <h3 class="text-white fw-semibold mb-1" style="font-size:15px;">We value your privacy</h3>
                        <p id="cookie-banner-desc" class="mb-0" style="color:#a1a1aa;font-size:13px;line-height:1.6;">
                            We ask before anything optional is stored. <strong style="color:#e4e4e7;font-weight:600;">Necessary cookies</strong>
                            (session, sign-in, security) are the only ones the site needs to work.
                            Analytics and marketing stay off until you say yes — pick exactly what you allow below.
                        </p>
                    </div>
                </div>
                <div class="d-flex gap-2 flex-shrink-0 flex-wrap">
                    <button id="cookie-btn-reject" class="btn btn-sm rounded-pill fw-semibold cookie-btn-green" type="button" aria-label="Allow necessary cookies only">Necessary only</button>
                    <button id="cookie-btn-customise" class="btn btn-outline-secondary btn-sm rounded-pill fw-medium cookie-btn-outline d-inline-flex align-items-center gap-1" type="button">
                        <i class="ph ph-sliders-horizontal"></i> Pick cookies
                    </button>
                    <button id="cookie-btn-accept" class="btn btn-outline-secondary btn-sm rounded-pill fw-medium cookie-btn-outline" type="button">Accept all</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Expanded Settings Panel -->
    <div id="cookie-settings-panel" class="d-none">
        <div class="container max-w-1200-px">
            <div class="d-flex align-items-center justify-content-between mb-2">
                <h3 class="text-white fw-semibold mb-0" style="font-size:16px;">Cookie Preferences</h3>
                <button id="cookie-close-panel" class="btn btn-sm p-1 text-secondary hover-text-main-600" type="button" aria-label="Close settings">
                    <i class="ph ph-x" style="font-size:18px;"></i>
                </button>
            </div>
            <p style="color:#a1a1aa;font-size:13px;margin:0 0 14px 0;line-height:1.6;">
                Choose which cookies you allow. You can change these settings at any time. Necessary cookies are always enabled as they are essential for the website to function.
            </p>

            <div class="d-flex flex-column gap-2">
                <div class="cookie-toggle-row">
                    <div class="flex-grow-1 me-3">
                        <span class="text-white fw-medium d-block" style="font-size:14px;">Necessary</span>
                        <span class="d-block" style="color:#71717a;font-size:12px;">Required for the website to function properly. Cannot be disabled.</span>
                    </div>
                    <label class="cookie-toggle-switch disabled mb-0">
                        <input type="checkbox" checked disabled data-cookie="necessary">
                        <span class="cookie-toggle-slider"></span>
                    </label>
                </div>

                <div class="cookie-toggle-row">
                    <div class="flex-grow-1 me-3">
                        <span class="text-white fw-medium d-block" style="font-size:14px;">Preferences</span>
                        <span class="d-block" style="color:#71717a;font-size:12px;">Remember settings like language, region, or display preferences.</span>
                    </div>
                    <label class="cookie-toggle-switch mb-0">
                        <input type="checkbox" data-cookie="preferences">
                        <span class="cookie-toggle-slider"></span>
                    </label>
                </div>

                <div class="cookie-toggle-row">
                    <div class="flex-grow-1 me-3">
                        <span class="text-white fw-medium d-block" style="font-size:14px;">Analytics</span>
                        <span class="d-block" style="color:#71717a;font-size:12px;">Help us understand how visitors interact with our website.</span>
                    </div>
                    <label class="cookie-toggle-switch mb-0">
                        <input type="checkbox" data-cookie="analytics">
                        <span class="cookie-toggle-slider"></span>
                    </label>
                </div>

                <div class="cookie-toggle-row">
                    <div class="flex-grow-1 me-3">
                        <span class="text-white fw-medium d-block" style="font-size:14px;">Marketing</span>
                        <span class="d-block" style="color:#71717a;font-size:12px;">Used to deliver personalized advertisements relevant to your interests.</span>
                    </div>
                    <label class="cookie-toggle-switch mb-0">
                        <input type="checkbox" data-cookie="marketing">
                        <span class="cookie-toggle-slider"></span>
                    </label>
                </div>
            </div>

            <div class="d-flex gap-2 justify-content-end mt-3">
                <button id="cookie-btn-save-prefs" class="btn btn-sm rounded-pill fw-medium cookie-btn-outline" type="button">Save Preferences</button>
                <button id="cookie-btn-accept-settings" class="btn btn-sm rounded-pill fw-semibold cookie-btn-green" type="button">Accept All</button>
            </div>
        </div>
    </div>
</div>

<!-- Persistent control: reopen cookie preferences after the initial choice -->
<button id="cookie-prefs-fab" class="d-none" type="button" aria-label="Open cookie preferences" title="Cookie preferences">
    <i class="ph ph-cookie" aria-hidden="true"></i>
</button>

<style>
    #cookie-consent-banner {
        position: fixed;
        bottom: 0;
        left: 0;
        right: 0;
        z-index: 99999;
    }
    #cookie-banner-main {
        background: #0a0a0a;
        border-top: 1px solid rgba(34,197,94,0.2);
        padding: 16px 0;
    }
    .cookie-btn-green {
        background: var(--main-600);
        color: #000;
        border: none;
    }
    .cookie-btn-green:hover {
        background: var(--main-700);
        color: #000;
    }
    .cookie-btn-outline {
        background: transparent;
        color: #d4d4d8;
        border: 1px solid #3f3f46;
    }
    .cookie-btn-outline:hover {
        border-color: var(--main-600);
        color: var(--main-600);
    }
    #cookie-settings-panel {
        background: #111111;
        border-top: 1px solid rgba(34,197,94,0.15);
        padding: 20px 0 24px;
    }
    .cookie-toggle-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: 12px 16px;
        background: #18181b;
        border-radius: 8px;
        border: 1px solid #27272a;
    }
    .cookie-toggle-switch {
        position: relative;
        display: inline-block;
        width: 42px;
        height: 24px;
        flex-shrink: 0;
    }
    .cookie-toggle-switch.disabled {
        opacity: 0.5;
        cursor: not-allowed;
    }
    .cookie-toggle-switch input {
        opacity: 0;
        width: 0;
        height: 0;
    }
    .cookie-toggle-slider {
        position: absolute;
        inset: 0;
        background: #3f3f46;
        border-radius: 24px;
        transition: background 0.3s;
        cursor: pointer;
    }
    .cookie-toggle-slider:before {
        content: "";
        position: absolute;
        height: 18px;
        width: 18px;
        left: 3px;
        bottom: 3px;
        background: #fff;
        border-radius: 50%;
        transition: transform 0.3s;
    }
    .cookie-toggle-switch input:checked + .cookie-toggle-slider {
        background: var(--main-600);
    }
    .cookie-toggle-switch input:checked + .cookie-toggle-slider:before {
        transform: translateX(18px);
    }
    #cookie-prefs-fab {
        position: fixed;
        bottom: 16px;
        left: 16px;
        z-index: 99998;
        width: 42px;
        height: 42px;
        border-radius: 50%;
        background: #18181b;
        border: 1px solid #3f3f46;
        color: #d4d4d8;
        font-size: 18px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        transition: border-color 0.2s, color 0.2s;
    }
    #cookie-prefs-fab:hover,
    #cookie-prefs-fab:focus-visible {
        border-color: var(--main-600);
        color: var(--main-600);
        outline: none;
    }
    @media (max-width: 768px) {
        #cookie-banner-main .d-flex {
            flex-direction: column;
            align-items: stretch !important;
        }
        #cookie-banner-main .d-flex .d-flex:last-child {
            justify-content: stretch;
        }
        #cookie-banner-main .d-flex .d-flex:last-child .cookie-btn-outline,
        #cookie-banner-main .d-flex .d-flex:last-child .cookie-btn-green {
            flex: 1;
            justify-content: center;
        }
    }
</style>

<script>
(function() {
    'use strict';

    var banner = document.getElementById('cookie-consent-banner');
    var mainPanel = document.getElementById('cookie-banner-main');
    var settingsPanel = document.getElementById('cookie-settings-panel');

    function generateUUID() {
        // Column `cookie_consents.consent_uuid` is CHAR(32): strip the dashes
        // from the canonical dashed form so fresh ids fit every write.
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function(c) {
            var r = Math.random() * 16 | 0;
            return (c === 'x' ? r : (r & 0x3 | 0x8)).toString(16);
        }).replace(/-/g, '');
    }

    function getCookie(name) {
        var v = document.cookie.match('(^|;)\\s*' + name + '\\s*=\\s*([^;]+)');
        return v ? v.pop() : null;
    }

    function setCookie(name, value, days) {
        var d = new Date();
        d.setTime(d.getTime() + days * 24 * 60 * 60 * 1000);
        document.cookie = name + '=' + value + ';expires=' + d.toUTCString() + ';path=/;SameSite=Lax';
    }

    // The banner writes this cookie raw; the Privacy Center writes it through
    // PHP's setcookie(), which URL-encodes the value. Accept both shapes.
    function readPrefsCookie() {
        var raw = getCookie('adsbooster_consent_prefs');
        if (!raw) return null;
        try { return JSON.parse(raw); } catch (e) {}
        try { return JSON.parse(decodeURIComponent(raw)); } catch (e) {}
        return null;
    }

    function sendConsent(necessary, preferences, analytics, marketing) {
        var uuid = getCookie('adsbooster_consent_uuid') || generateUUID();
        // BASE_URL is derived server-side from the allow-listed host, so the
        // handler resolves correctly on subdirectory installs too (a bare
        // '/includes/...' path would 404 under /adsbooster in local dev).
        var baseUrl = window.BASE_URL || <?= json_encode(rtrim((string)BASE_URL, '/'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

        var params = new URLSearchParams({
            action: 'save',
            consent_uuid: uuid,
            necessary: necessary ? '1' : '0',
            preferences: preferences ? '1' : '0',
            analytics: analytics ? '1' : '0',
            marketing: marketing ? '1' : '0'
        });

        var url = baseUrl + '/includes/cookie_consent_handler.php?' + params.toString();

        fetch(url)
            .then(function(r) { return r.json(); })
            .then(function(data) {
                setCookie('adsbooster_consent', '1', 365);
                setCookie('adsbooster_consent_uuid', uuid, 365);
                setCookie('adsbooster_consent_prefs', JSON.stringify({
                    necessary: 1,
                    preferences: preferences ? 1 : 0,
                    analytics: analytics ? 1 : 0,
                    marketing: marketing ? 1 : 0
                }), 365);
                banner.classList.add('d-none');
                loadTracking(analytics, marketing);
                showCookieFab();
            })
            .catch(function() {
                setCookie('adsbooster_consent', '1', 365);
                setCookie('adsbooster_consent_prefs', JSON.stringify({
                    necessary: 1,
                    preferences: preferences ? 1 : 0,
                    analytics: analytics ? 1 : 0,
                    marketing: marketing ? 1 : 0
                }), 365);
                banner.classList.add('d-none');
                loadTracking(analytics, marketing);
                showCookieFab();
            });
    }

    // Consent-gated tracking entry point: nothing optional loads before the
    // visitor has made an explicit choice for that category. If the
    // container is already live, every later choice (including a full
    // revoke) is synced to it via Consent Mode.
    function loadTracking(analytics, marketing) {
        if (analytics) loadAnalytics();
        if (marketing) loadMarketing();
        if (analytics || marketing || window._adsbooster_gtm_loaded) {
            loadGTM(!!analytics, !!marketing);
        }
    }

    function loadAnalytics() {
        if (window._adsbooster_analytics_loaded) return;
        // GA4 measurement id is configured by the admin (site_settings key
        // `google_analytics_id`). No placeholder id is ever shipped to the
        // browser: with no id configured, analytics simply never loads.
        var gaId = <?= json_encode(trim((string)get_setting('google_analytics_id', '')), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        if (!gaId) return;
        window._adsbooster_analytics_loaded = true;
        var s = document.createElement('script');
        s.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(gaId);
        s.async = true;
        document.head.appendChild(s);
        window.dataLayer = window.dataLayer || [];
        function gtag(){dataLayer.push(arguments);}
        gtag('js', new Date());
        gtag('config', gaId, { anonymize_ip: true });
    }

    function loadMarketing() {
        if (window._adsbooster_marketing_loaded) return;
        window._adsbooster_marketing_loaded = true;
    }

    // Google Tag Manager (container GTM-NZDVJ9PK). Loaded only after the
    // visitor grants analytics or marketing consent. Consent Mode defaults
    // are pushed before gtm.js so any tag inside the container respects the
    // categories the visitor refused. The noscript fallback iframe is
    // deliberately omitted: without JavaScript no consent choice can be
    // made, so loading tracking from a noscript element would bypass
    // consent.
    function loadGTM(analyticsGranted, marketingGranted) {
        var gtmId = <?= json_encode(trim((string)get_setting('gtm_container_id', 'GTM-NZDVJ9PK')), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        if (!gtmId) return;
        window.dataLayer = window.dataLayer || [];
        function gtag() { window.dataLayer.push(arguments); }
        var consent = {
            analytics_storage: analyticsGranted ? 'granted' : 'denied',
            ad_storage: marketingGranted ? 'granted' : 'denied',
            ad_user_data: marketingGranted ? 'granted' : 'denied',
            ad_personalization: marketingGranted ? 'granted' : 'denied'
        };
        if (window._adsbooster_gtm_loaded) {
            // Preferences changed after the container loaded: sync Consent
            // Mode instead of injecting a second gtm.js copy.
            gtag('consent', 'update', consent);
            return;
        }
        window._adsbooster_gtm_loaded = true;
        gtag('consent', 'default', consent);
        gtag('js', new Date());
        var s = document.createElement('script');
        s.src = 'https://www.googletagmanager.com/gtm.js?id=' + encodeURIComponent(gtmId);
        s.async = true;
        document.head.appendChild(s);
    }

    // Small control that lets visitors reopen cookie preferences after their
    // initial decision (a requirement of the consent policy).
    var prefsFab = document.getElementById('cookie-prefs-fab');

    function showCookieFab() {
        if (prefsFab) prefsFab.classList.remove('d-none');
    }

    function hideCookieFab() {
        if (prefsFab) prefsFab.classList.add('d-none');
    }

    if (prefsFab) {
        prefsFab.addEventListener('click', function() {
            hideCookieFab();
            mainPanel.classList.add('d-none');
            settingsPanel.classList.remove('d-none');
            banner.classList.remove('d-none');
        });
    }

    document.getElementById('cookie-btn-reject').addEventListener('click', function() {
        sendConsent(true, false, false, false);
    });

    document.getElementById('cookie-btn-accept').addEventListener('click', function() {
        sendConsent(true, true, true, true);
    });

    document.getElementById('cookie-btn-customise').addEventListener('click', function() {
        mainPanel.classList.add('d-none');
        settingsPanel.classList.remove('d-none');
    });

    document.getElementById('cookie-close-panel').addEventListener('click', function() {
        settingsPanel.classList.add('d-none');
        if (getCookie('adsbooster_consent')) {
            // Reopened from the preferences control: dismiss without forcing
            // the visitor to re-confirm an already-recorded choice.
            banner.classList.add('d-none');
            showCookieFab();
        } else {
            mainPanel.classList.remove('d-none');
        }
    });

    document.getElementById('cookie-btn-save-prefs').addEventListener('click', function() {
        var prefs = {};
        document.querySelectorAll('#cookie-settings-panel input[data-cookie]').forEach(function(input) {
            prefs[input.dataset.cookie] = input.checked ? 1 : 0;
        });
        sendConsent(1, prefs.preferences || 0, prefs.analytics || 0, prefs.marketing || 0);
    });

    document.getElementById('cookie-btn-accept-settings').addEventListener('click', function() {
        sendConsent(true, true, true, true);
    });

    if (!getCookie('adsbooster_consent')) {
        banner.classList.remove('d-none');
    } else {
        showCookieFab();
        var savedPrefs = readPrefsCookie();
        if (savedPrefs) {
            loadTracking(savedPrefs.analytics, savedPrefs.marketing);
        }
    }
})();
</script>

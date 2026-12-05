{* the app bar colours (Settings > Web App), light and dark: tags by the device's setting (they work without script), then
   kept in step with the page's own dark mode switch (the dark-mode class on <html> or <body>) once light or dark is chosen
   there; on System (none chosen) the tags are left as they are, for the browser to pick by the device's setting.
   On an iPhone, browsers take the bar colour from the page instead; in the app added to the home screen the page is drawn
   behind the clock and battery ($_ios_bar: an App Bar Colour dark enough for their white text), on a strip of the same colour,
   and moved down by the height of that area *}
<meta name="mobile-web-app-capable" content="yes" />
<meta name="apple-mobile-web-app-capable" content="yes" />
{if $_ios_bar}
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent" />
    <style>
        html.ios-app { --ios-top: env(safe-area-inset-top, 0px); --ios-bottom: env(safe-area-inset-bottom, 0px); }
        /* the strip behind the clock and battery */
        .ios-app-bar { position: fixed; top: 0; left: 0; right: 0; height: var(--ios-top); z-index: 2147483000; pointer-events: none; }
        /* pages whose header is part of the page (default admin theme, public and login pages): all of it moves down */
        html.ios-app body:not(.cm-chrome):not(.shadcn-body) { padding-top: var(--ios-top); }
        /* default admin theme: its header and menu are fixed to the top (the content moves with the page, above) */
        html.ios-app body.as-chrome .main-header { top: var(--ios-top) !important; }
        html.ios-app body.as-chrome .main-sidebar { padding-top: calc(50px + var(--ios-top)) !important; }
        @media (max-width: 767px) { html.ios-app body.as-chrome .main-sidebar { padding-top: calc(100px + var(--ios-top)) !important; } }
        /* shadcn: its header and menu are fixed to the top, its content kept clear of them */
        html.ios-app body.shadcn-body .main-header { top: var(--ios-top) !important; }
        html.ios-app body.shadcn-body .main-sidebar { top: calc(56px + var(--ios-top)) !important; }
        html.ios-app body.shadcn-body .content-wrapper { margin-top: calc(56px + var(--ios-top)) !important; }
        /* (the customer portal moves itself: styles.customer.css). Footers fixed to the bottom stay above the home bar */
        html.ios-app body.as-chrome .main-footer { padding-bottom: var(--ios-bottom); }
        /* top bars made of frosted glass (see-through, blurred) are solid here: beside the solid strip they looked smeared */
        html.ios-app body.cm-chrome .main-header::before { -webkit-backdrop-filter: none; backdrop-filter: none; background: #ffffff; }
        html.ios-app body.cm-chrome.dark-mode .main-header::before { background: rgb(14, 18, 25); }
        html.ios-app body.shadcn-body .main-header { -webkit-backdrop-filter: none !important; backdrop-filter: none !important; background: var(--card) !important; }
        html.ios-app body.shadcn-body.dark-mode .main-header { background: var(--background) !important; }
    </style>
{/if}
{if $_c['theme_color'] || $_c['theme_color_dark']}
    {if $_c['theme_color'] && $_c['theme_color_dark']}
        <meta name="theme-color" content="{$_c['theme_color']|escape}" media="(prefers-color-scheme: light)" />
        <meta name="theme-color" content="{$_c['theme_color_dark']|escape}" media="(prefers-color-scheme: dark)" />
    {elseif $_c['theme_color']}
        <meta name="theme-color" content="{$_c['theme_color']|escape}" />
    {else}
        <meta name="theme-color" content="{$_c['theme_color_dark']|escape}" media="(prefers-color-scheme: dark)" />
    {/if}
    <script>
        window.nuxbillBar = ['{$_c['theme_color']|escape:'javascript'}', '{$_c['theme_color_dark']|escape:'javascript'}', {if $_ios_bar}true{else}false{/if}];
        {literal}
        (function () {
            var light = window.nuxbillBar[0], dark = window.nuxbillBar[1] || window.nuxbillBar[0];
            // the iPhone home-screen app: the page reaches under the clock (viewport-fit=cover), with a strip of the bar colour there
            var iosApp = window.nuxbillBar[2] && window.navigator.standalone === true;
            var strip = null;
            // iOS 26 frosts the area behind the clock into the content below it, and picks the clock's colour from that content:
            // there the strip takes the top bar's own colour, so the frosting blends in. Earlier iOS draws a white clock on the
            // App Bar Colour. (No property tells the two apart; contrast-color() came with the same Safari 26)
            var frosted = !!(window.CSS && CSS.supports && CSS.supports('color', 'contrast-color(red)'));
            // the top bar's colour as painted: the first of these that is not see-through, made solid
            function barColour() {
                var tries = [['.main-header .navbar', null], ['.main-header', '::before'], ['.main-header', null], ['body', null]];
                for (var i = 0; i < tries.length; i++) {
                    var el = document.querySelector(tries[i][0]);
                    if (!el) continue;
                    var m = /rgba?\(([\d.]+)[,\s]+([\d.]+)[,\s]+([\d.]+)(?:[,\s\/]+([\d.]+))?/.exec(getComputedStyle(el, tries[i][1]).backgroundColor || '');
                    if (m && (m[4] === undefined || parseFloat(m[4]) > 0.05)) {
                        return 'rgb(' + m[1] + ', ' + m[2] + ', ' + m[3] + ')';
                    }
                }
                return '';
            }
            if (iosApp) {
                document.documentElement.classList.add('ios-app');
                var vp = document.querySelector('meta[name="viewport"]');
                if (vp && !/viewport-fit\s*=\s*cover/.test(vp.content)) {
                    vp.content = vp.content + ', viewport-fit=cover';
                }
            }
            var shown = null;
            // the tags as written, by the device's setting: put back when the switch goes back to System
            var orig = Array.prototype.map.call(document.querySelectorAll('meta[name="theme-color"]'), function (m) {
                return [m.getAttribute('content'), m.getAttribute('media')];
            });
            var deviceDark = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
            // light or dark chosen with the page's switch (saved as "mode"); '' for System
            function chosen() {
                try {
                    var m = localStorage.getItem('mode');
                    return m === 'light' || m === 'dark' ? m : '';
                } catch (e) {
                    return '';
                }
            }
            function apply() {
                var de = document.documentElement, b = document.body;
                var mode = chosen();
                var isDark = mode
                    ? de.classList.contains('dark-mode') || (b && b.classList.contains('dark-mode'))
                    : !!(deviceDark && deviceDark.matches);
                var colour = isDark ? dark : light;
                if (iosApp && b) {
                    if (!strip) {
                        strip = document.createElement('div');
                        strip.className = 'ios-app-bar';
                        strip.setAttribute('aria-hidden', 'true');
                        b.appendChild(strip);
                    }
                    strip.style.background = (frosted && barColour()) || colour || light;
                }
                var key = mode ? colour : null; // null: the tags as written
                if (key === shown) return;
                shown = key;
                var tags = document.querySelectorAll('meta[name="theme-color"]');
                if (!mode) {
                    if (tags.length === orig.length) {
                        tags.forEach(function (m, i) {
                            m.setAttribute('content', orig[i][0]);
                            if (orig[i][1]) m.setAttribute('media', orig[i][1]); else m.removeAttribute('media');
                        });
                    } else {
                        tags.forEach(function (m) { m.parentNode.removeChild(m); });
                        orig.forEach(function (o) {
                            var m = document.createElement('meta');
                            m.setAttribute('name', 'theme-color');
                            m.setAttribute('content', o[0]);
                            if (o[1]) m.setAttribute('media', o[1]);
                            document.head.appendChild(m);
                        });
                    }
                    return;
                }
                // the tags already on the page are changed rather than replaced (Safari on iPhone follows a change of their colour,
                // not a tag added later), and their media dropped, so the page's own mode wins over the device's. A mode with no
                // colour has no tag: the browser's own
                if (!colour) {
                    tags.forEach(function (m) { m.parentNode.removeChild(m); });
                    return;
                }
                if (!tags.length) {
                    var m = document.createElement('meta');
                    m.setAttribute('name', 'theme-color');
                    document.head.appendChild(m);
                    tags = [m];
                }
                tags.forEach(function (m) {
                    m.removeAttribute('media');
                    m.setAttribute('content', colour);
                });
            }
            if (deviceDark) {
                // System: the strip follows the device (the tags do so by themselves)
                if (deviceDark.addEventListener) deviceDark.addEventListener('change', apply); else if (deviceDark.addListener) deviceDark.addListener(apply);
            }
            var watch = new MutationObserver(apply);
            watch.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
            document.addEventListener('DOMContentLoaded', function () {
                watch.observe(document.body, { attributes: true, attributeFilter: ['class'] });
                apply();
            });
        })();
        {/literal}
    </script>
{/if}

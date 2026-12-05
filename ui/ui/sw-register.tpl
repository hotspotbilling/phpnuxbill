{* the service worker (sw.js at the app's root), for the pages that link a web app manifest *}
<script>
    window.nuxbillSw = '{$app_url}/sw.js';
    {literal}
    if ('serviceWorker' in navigator && window.isSecureContext) {
        window.addEventListener('load', function () {
            // this page's own origin: APP_URL may be written with another host (www) or scheme than the page was opened with
            var path = new URL(window.nuxbillSw, location.href).pathname;
            var scope = path.replace(/sw\.js$/, '');
            navigator.serviceWorker.getRegistration(scope).then(function (reg) {
                var cur = reg && (reg.active || reg.waiting || reg.installing);
                // another worker already serves the whole site (a plugin's): it is left in place
                if (cur && new URL(cur.scriptURL).pathname !== path) {
                    return;
                }
                return navigator.serviceWorker.register(path, { scope: scope });
            }).catch(function () {});
        });
    }
    {/literal}
</script>

</section>
</div>
<footer class="main-footer">
    <div class="pull-right" id="version" onclick="location.href = '{Text::url('community')}#latestVersion';"></div>
    PHPNuxBill by <a href="https://github.com/hotspotbilling/phpnuxbill" rel="nofollow noreferrer noopener"
        target="_blank">iBNuX</a>, Theme by <a href="https://adminlte.io/" rel="nofollow noreferrer noopener"
        target="_blank">AdminLTE</a>
</footer>
</div>
<script src="{$app_url}/ui/ui/scripts/jquery.min.js"></script>
<script src="{$app_url}/ui/ui/scripts/bootstrap.min.js"></script>
<script src="{$app_url}/ui/ui/scripts/adminlte.min.js"></script>
{* ui_custom footer override: same behaviour as ui/ui/admin/footer.tpl, with
   non-critical libraries deferred / route-scoped (see docs/perf-optimization.md).
   - Lucide is loaded here (end of body, sync) instead of in <head>.
   - select2 is deferred: every consumer runs inside $(document).ready,
     and deferred scripts execute before DOMContentLoaded.
   - Pace removed: ui.js provides the slim top progress bar instead.
   - Summernote (only used by the Pages editor and Widget editor) is loaded
     synchronously only on those routes, because their inline
     $('#summernote').summernote() calls run during parsing. *}
<script src="{$app_url}/ui/ui/scripts/lucide.min.js"></script>
<script src="{$app_url}/ui/ui/scripts/plugins/select2.min.js" defer></script>
{if $_routes[0] eq 'pages' || $_routes[0] eq 'widgets'}
<script src="{$app_url}/ui/ui/summernote/summernote.min.js"></script>
{/if}
<script src="{$app_url}/ui/ui/scripts/custom.js?2025.2.5"></script>

<script>
    const openSearch = document.getElementById('openSearch');
    const closeSearch = document.getElementById('closeSearch');
    const searchOverlay = document.getElementById('searchOverlay');
    const searchTerm = document.getElementById('searchTerm');

    function hideSearch() {
        searchOverlay.style.display = 'none';
        searchOverlay.setAttribute('aria-hidden', 'true');
        openSearch.focus();
    }

    openSearch.addEventListener('click', () => {
        searchOverlay.style.display = 'flex';
        searchOverlay.setAttribute('aria-hidden', 'false');
        searchTerm.focus();
    });

    closeSearch.addEventListener('click', hideSearch);
    searchOverlay.addEventListener('click', (event) => {
        if (event.target === searchOverlay) hideSearch();
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && searchOverlay.getAttribute('aria-hidden') === 'false') {
            hideSearch();
        }
    });

    searchTerm.addEventListener('keyup', function () {
        $.ajax({
            url: '{Text::url('search_user')}',
            type: 'GET',
            data: { query: this.value },
            success: function (data) {
                if (data.trim() !== '') {
                    $('#searchResults').html(data).show();
                } else {
                    $('#searchResults').empty().hide();
                }
            }
        });
    });

    const toggleLink = document.querySelector('.toggle-container');
    const toggleIcon = document.getElementById('toggleIcon');
    const body = document.body;

    function setMode(mode) {
        const dark = mode === 'dark';
        body.classList.toggle('dark-mode', dark);
        toggleIcon.innerHTML = '<i data-lucide="' + (dark ? 'sun' : 'moon') + '"></i>';
        lucide.createIcons();
    }

    setMode(localStorage.getItem('mode') === 'dark' ? 'dark' : 'light');

    toggleLink.addEventListener('click', (e) => {
        e.preventDefault();
        const next = body.classList.contains('dark-mode') ? 'light' : 'dark';
        setMode(next);
        localStorage.setItem('mode', next);
    });
</script>

{if isset($xfooter)}
    {$xfooter}
{/if}
{literal}
    <script>
        var listAttApi;
        var posAttApi = 0;
        $(document).ready(function() {
            $('.select2').select2({theme: "bootstrap"});
            $('.select2tag').select2({theme: "bootstrap", tags: true});
            /* Submit-button loading states are handled centrally by ui.js
               (NuxLoading): width-locked 14px spinner, duplicate-click lock,
               restore on AJAX completion / pageshow / 30s failsafe. */
            setTimeout(() => {
                listAttApi = document.querySelectorAll(`[api-get-text]`);
                apiGetText();
            }, 500);
        });

        function ask(field, text){
            var txt = field.innerHTML;
            if (confirm(text)) {
                setTimeout(() => {
                    field.innerHTML = field.innerHTML.replace(`<span class="loading"></span>`, txt);
                    field.removeAttribute("disabled");
                }, 5000);
                return true;
            } else {
                setTimeout(() => {
                    field.innerHTML = field.innerHTML.replace(`<span class="loading"></span>`, txt);
                    field.removeAttribute("disabled");
                }, 500);
                return false;
            }
        }

        function apiGetText(){
            var el = listAttApi[posAttApi];
            if(el != undefined){
                $.get(el.getAttribute('api-get-text'), function(data) {
                    el.innerHTML = data;
                    posAttApi++;
                    if(posAttApi < listAttApi.length){
                        apiGetText();
                    }
                });
            }
        }

        function setKolaps() {
            var kolaps = getCookie('kolaps');
            if (kolaps) {
                setCookie('kolaps', false, 30);
            } else {
                setCookie('kolaps', true, 30);
            }
            return true;
        }

        function setCookie(name, value, days) {
            var expires = "";
            if (days) {
                var date = new Date();
                date.setTime(date.getTime() + (days * 24 * 60 * 60 * 1000));
                expires = "; expires=" + date.toUTCString();
            }
            document.cookie = name + "=" + (value || "") + expires + "; path=/";
        }

        function getCookie(name) {
            var nameEQ = name + "=";
            var ca = document.cookie.split(';');
            for (var i = 0; i < ca.length; i++) {
                var c = ca[i];
                while (c.charAt(0) == ' ') c = c.substring(1, c.length);
                if (c.indexOf(nameEQ) == 0) return c.substring(nameEQ.length, c.length);
            }
            return null;
        }

        $(function() {
            $('[data-toggle="tooltip"]').tooltip()
        })
        $("[data-toggle=popover]").popover();
    </script>
{/literal}

</body>

</html>

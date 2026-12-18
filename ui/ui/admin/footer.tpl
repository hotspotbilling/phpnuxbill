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
<script src="{$app_url}/ui/ui/scripts/plugins/select2.min.js"></script>
<script src="{$app_url}/ui/ui/scripts/pace.min.js"></script>
<script src="{$app_url}/ui/ui/summernote/summernote.min.js"></script>
<script src="{$app_url}/ui/ui/scripts/custom.js?2025.2.5"></script>

<script>
    const openSearch = document.getElementById('openSearch');
    const closeSearch = document.getElementById('closeSearch');
    const searchOverlay = document.getElementById('searchOverlay');
    const searchTerm = document.getElementById('searchTerm');
    const searchEsc = document.getElementById('searchEsc');
    const searchSuggestions = document.getElementById('searchSuggestions');

    function hideSearch() {
        searchOverlay.style.display = 'none';
        searchOverlay.setAttribute('aria-hidden', 'true');
        openSearch.focus();
    }

    function renderSearchResults(data) {
        if (data.trim() !== '') {
            $('#searchResults').html(data).show();
            if (window.lucide) lucide.createIcons();
        } else {
            $('#searchResults').empty().hide();
        }
    }

    function fetchSearchResults() {
        $.ajax({
            url: '{Text::url('search_user')}',
            type: 'GET',
            data: { query: searchTerm.value },
            success: renderSearchResults
        });
    }

    function syncSearchPanels() {
        const empty = searchTerm.value.trim() === '';
        if (searchSuggestions) searchSuggestions.style.display = empty ? '' : 'none';
        if (empty) $('#searchResults').empty().hide();
    }

    function openSearchDialog() {
        searchOverlay.style.display = 'flex';
        searchOverlay.setAttribute('aria-hidden', 'false');
        searchTerm.focus();
        syncSearchPanels();
    }

    openSearch.addEventListener('click', openSearchDialog);
    if (searchEsc) searchEsc.addEventListener('click', hideSearch);
    closeSearch.addEventListener('click', hideSearch);
    searchOverlay.addEventListener('click', (event) => {
        if (event.target === searchOverlay) hideSearch();
    });
    document.addEventListener('keydown', (event) => {
        const isOpen = searchOverlay.getAttribute('aria-hidden') === 'false';
        if (event.key === 'Escape' && isOpen) {
            hideSearch();
            return;
        }
        if (isOpen) return;
        // Desktop shortcuts (Shipbits search-modal pattern): Ctrl/Cmd+K,
        // or "/" anywhere the user is not already typing.
        const target = event.target;
        const typing = target && (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA' ||
            target.tagName === 'SELECT' || target.isContentEditable);
        if (((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') ||
            (event.key === '/' && !typing)) {
            event.preventDefault();
            openSearchDialog();
        }
    });

    searchTerm.addEventListener('focus', function () {
        if (this.value.trim() === '') syncSearchPanels();
    });

    searchTerm.addEventListener('keydown', function (event) {
        if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
        const links = Array.from(document.querySelectorAll('#searchResults a, #searchSuggestions a'))
            .filter(link => link.offsetParent !== null);
        if (!links.length) return;
        event.preventDefault();
        const index = links.indexOf(document.activeElement);
        const next = event.key === 'ArrowDown'
            ? links[(index + 1) % links.length]
            : links[(index < 0 ? 0 : index - 1 + links.length) % links.length];
        next.focus();
    });

    searchTerm.addEventListener('keyup', function (event) {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp' || event.key === 'Enter') return;
        if (this.value.trim() === '') {
            syncSearchPanels();
            return;
        }
        if (searchSuggestions) searchSuggestions.style.display = 'none';
        fetchSearchResults();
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
            var listAtts = document.querySelectorAll(`button[type="submit"]`);
            listAtts.forEach(function(el) {
                if (el.addEventListener) { // all browsers except IE before version 9
                    el.addEventListener("click", function() {
                        var txt = $(this).html();
                        $(this).html(
                            `<span class="loading"></span>`
                        );
                        setTimeout(() => {
                            $(this).prop("disabled", true);
                        }, 100);
                        setTimeout(() => {
                            $(this).html(txt);
                            $(this).prop("disabled", false);
                        }, 5000);
                    }, false);
                } else {
                    if (el.attachEvent) { // IE before version 9
                        el.attachEvent("click", function() {
                            var txt = $(this).html();
                            $(this).html(
                                `<span class="loading"></span>`
                            );
                            setTimeout(() => {
                                $(this).prop("disabled", true);
                            }, 100);
                            setTimeout(() => {
                                $(this).html(txt);
                                $(this).prop("disabled", false);
                            }, 5000);
                        });
                    }
                }

            });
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

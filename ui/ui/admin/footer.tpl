</section>
</div>
<footer class="main-footer">
    <div class="pull-right" id="version" onclick="location.href = '{Text::url('community')}#latestVersion';"></div>
   &copy; 2025. PHPNuxBill by <a href="https://github.com/hotspotbilling/phpnuxbill" rel="nofollow noreferrer noopener"
    target="_blank">iBNuX</a>   All Rights Reserved. 
</footer>
</div>
<script src="{$app_url}/ui/ui/scripts/jquery.min.js"></script>
<script src="{$app_url}/ui/ui/scripts/bootstrap.min.js"></script>
<script src="{$app_url}/ui/ui/scripts/adminlte.min.js"></script>
<script src="{$app_url}/ui/ui/scripts/plugins/select2.min.js"></script>
<script src="{$app_url}/ui/ui/scripts/pace.min.js"></script>
<script src="{$app_url}/ui/ui/summernote/summernote.min.js"></script>
<script src="{$app_url}/ui/ui/scripts/custom.js?2026.11.24.5"></script>
<script>
    // the pinned footer can grow on phones: tell the stylesheet its real height so the page always ends above it
    (function () {
        var footer = document.querySelector('.main-footer');
        if (!footer) return;
        function measure() {
            document.documentElement.style.setProperty('--as-footer-h', footer.offsetHeight + 'px');
        }
        measure();
        if (window.ResizeObserver) {
            new ResizeObserver(measure).observe(footer);
        } else {
            window.addEventListener('resize', measure);
        }
    })();
</script>

<script>
    // Enhanced Live Command Palette Search Handler
    (function () {
        const searchEl = document.getElementById('searchTerm');
        const searchWrap = document.getElementById('searchOverlay');
        const resultsEl = document.getElementById('searchResults');
        const clearBtn = document.getElementById('searchClearBtn');
        const spinner = document.getElementById('searchSpinner');
        const searchMobileBtn = document.getElementById('searchMobileBtn');
        const searchMobileBack = document.getElementById('searchMobileBack');

        if (!searchEl || !resultsEl) return;

        let debounceTimer = null;
        let selectedIndex = -1;
        let currentXhr = null;
        let isOpen = false;

        function closeSearch() {
            isOpen = false;
            if (searchWrap && window.innerWidth <= 767) {
                searchWrap.classList.remove('is-active-mobile');
            }
            clearTimeout(debounceTimer);
            debounceTimer = null;
            if (currentXhr) {
                currentXhr.abort();
                currentXhr = null;
            }
            if (spinner) spinner.style.display = 'none';
            selectedIndex = -1;
            resultsEl.innerHTML = '';
            resultsEl.style.display = 'none';
        }

        function fetchResults(query) {
            isOpen = true;
            if (currentXhr) {
                currentXhr.abort();
            }

            if (spinner) spinner.style.display = 'block';
            if (clearBtn) clearBtn.style.display = query.length > 0 ? 'block' : 'none';

            currentXhr = $.ajax({
                url: '{Text::url('global_search')}',
                type: 'GET',
                data: { query: query },
                success: function (data) {
                    if (spinner) spinner.style.display = 'none';
                    if (!isOpen) return;
                    selectedIndex = -1;
                    if (data && data.trim() !== '') {
                        resultsEl.innerHTML = data;
                        resultsEl.style.display = 'block';
                    } else {
                        resultsEl.style.display = 'none';
                    }
                },
                error: function (xhr, status) {
                    if (status !== 'abort' && spinner) {
                        spinner.style.display = 'none';
                    }
                }
            });
        }

        // Live input with debounce
        searchEl.addEventListener('input', function () {
            const query = this.value.trim();
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(function () {
                fetchResults(query);
            }, 180);
        });

        // Focus: show quick actions if empty or refresh
        searchEl.addEventListener('focus', function () {
            fetchResults(this.value.trim());
        });

        // Clear button
        if (clearBtn) {
            clearBtn.addEventListener('click', function (e) {
                e.stopPropagation();
                clearTimeout(debounceTimer);
                searchEl.value = '';
                searchEl.focus();
                fetchResults('');
            });
        }

        // Keyboard navigation (ArrowDown, ArrowUp, Enter, Escape)
        searchEl.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                closeSearch();
                searchEl.blur();
                return;
            }

            const items = resultsEl.querySelectorAll('.search-item');
            if (!items || items.length === 0) return;

            if (e.key === 'ArrowDown') {
                e.preventDefault();
                selectedIndex++;
                if (selectedIndex >= items.length) selectedIndex = 0;
                updateSelection(items);
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                selectedIndex--;
                if (selectedIndex < 0) selectedIndex = items.length - 1;
                updateSelection(items);
            } else if (e.key === 'Enter') {
                if (selectedIndex >= 0 && items[selectedIndex]) {
                    e.preventDefault();
                    items[selectedIndex].click();
                }
            }
        });

        function updateSelection(items) {
            items.forEach(function (item, idx) {
                if (idx === selectedIndex) {
                    item.classList.add('is-selected');
                    item.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
                } else {
                    item.classList.remove('is-selected');
                }
            });
        }

        function updateSearchPlaceholder() {
            if (!searchEl) return;
            if (window.innerWidth <= 767) {
                searchEl.setAttribute('placeholder', {Lang::T("Search customers, routers, plans...")|json_encode});
            } else {
                searchEl.setAttribute('placeholder', {Lang::T("Search customers, routers, plans...")|cat:" (⌘K)"|json_encode});
            }
        }
        updateSearchPlaceholder();
        window.addEventListener('resize', updateSearchPlaceholder);

        // Mobile Search Toggle buttons
        if (searchMobileBtn) {
            searchMobileBtn.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                if (searchWrap) {
                    searchWrap.classList.add('is-active-mobile');
                }
                updateSearchPlaceholder();
                searchEl.focus();
                searchEl.select();
                fetchResults(searchEl.value.trim());
            });
        }

        if (searchMobileBack) {
            searchMobileBack.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                if (searchWrap) {
                    searchWrap.classList.remove('is-active-mobile');
                }
                closeSearch();
                searchEl.blur();
            });
        }

        // Close on click outside
        document.addEventListener('click', function (e) {
            if (searchMobileBtn && searchMobileBtn.contains(e.target)) {
                return;
            }
            if (!searchWrap || !searchWrap.contains(e.target)) {
                if (searchWrap && window.innerWidth <= 767) {
                    searchWrap.classList.remove('is-active-mobile');
                }
                closeSearch();
                if (clearBtn && searchEl.value.trim() === '') {
                    clearBtn.style.display = 'none';
                }
            }
        });
    })();
</script>

<script>
    const toggleIcon = document.getElementById('toggleIcon');
    const body = document.body;
    let currentMode = localStorage.getItem('mode') || 'system';

    // Function to get system preference
    function getSystemPreference() {
        return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
    }

    // Function to apply the theme
    function applyTheme(theme) {
        var isDark = (theme === 'dark');
        body.classList.toggle('dark-mode', isDark);
        document.documentElement.classList.toggle('dark-mode', isDark);
        if (isDark) {
            document.documentElement.setAttribute('data-theme', 'dark');
            document.body.setAttribute('data-theme', 'dark');
        } else {
            document.documentElement.removeAttribute('data-theme');
            document.body.removeAttribute('data-theme');
        }
        localStorage.setItem('phpnuxbill_admin_theme', theme);
    }

    // Function to update the icon based on current mode
    function updateIcon() {
        const effectiveTheme = currentMode === 'system' ? getSystemPreference() : currentMode;

        if (currentMode === 'system') {
            toggleIcon.innerHTML = `<i class="toggle-icon">
                <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="currentColor" class="icon icon-tabler icons-tabler-filled icon-tabler-brightness"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M17 3.34a10 10 0 1 1 -15 8.66l.005 -.324a10 10 0 0 1 14.995 -8.336m-9 1.732a8 8 0 0 0 4.001 14.928l-.001 -16a8 8 0 0 0 -4 1.072" /></svg></i>`;
        } else if (effectiveTheme === 'dark') {
            toggleIcon.innerHTML = `<i class="toggle-icon">
                <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" 
                     fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" 
                     stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-sun">
                    <path stroke="none" d="M0 0h24v24H0z" fill="none"/>
                    <path d="M12 12m-4 0a4 4 0 1 0 8 0a4 4 0 1 0 -8 0"/>
                    <path d="M3 12h1m8 -9v1m8 8h1m-9 8v1m-6.4 -15.4l.7 .7m12.1 -.7l-.7 .7m0 11.4l.7 .7m-12.1 -.7l-.7 .7"/>
                </svg></i>`;
        } else {
            toggleIcon.innerHTML = `<i class="toggle-icon">
                <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" 
                     fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" 
                     stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-moon">
                    <path stroke="none" d="M0 0h24v24H0z" fill="none"/>
                    <path d="M12 3c.132 0 .263 0 .393 0a7.5 7.5 0 0 0 7.92 12.446a9 9 0 1 1 -8.313 -12.454z"/>
                </svg></i>`;
        }
    }

    // Function to set mode and apply changes
    function setMode(mode) {
        currentMode = mode;
        localStorage.setItem('mode', mode);

        const effectiveTheme = mode === 'system' ? getSystemPreference() : mode;
        applyTheme(effectiveTheme);
        updateIcon();
    }

    // Initialize theme on page load
    function initializeTheme() {
        const effectiveTheme = currentMode === 'system' ? getSystemPreference() : currentMode;
        applyTheme(effectiveTheme);
        updateIcon();
    }

    // Listen for system theme changes
    if (window.matchMedia) {
        window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', function () {
            if (currentMode === 'system') {
                const newTheme = getSystemPreference();
                applyTheme(newTheme);
            }
        });
    }

    // Toggle mode on click (cycle through: system -> light -> dark -> system)
    toggleIcon.addEventListener('click', () => {
        switch (currentMode) {
            case 'system':
                setMode('light');
                break;
            case 'light':
                setMode('dark');
                break;
            case 'dark':
                setMode('system');
                break;
            default:
                setMode('system');
        }
    });

    // Initialize theme when page loads
    initializeTheme();
</script>

{if isset($xfooter)}
{$xfooter}
{/if}
{literal}
<script>
    var listAttApi;
    var posAttApi = 0;
    $(document).ready(function () {
        // Collapsed sidebar: every submenu flyout carries its own title row, and labels/flyouts are placed
        // (position:fixed, see styles.css) from the hovered row so the scrollable icon rail never clips them
        $('.sidebar-menu > li.treeview').each(function () {
            var $li = $(this);
            var title = $.trim($li.find('> a > span').not('.pull-right-container').first().text());
            var $menu = $li.children('.treeview-menu');
            if (title && $menu.length && !$menu.children('.treeview-header-title').length) {
                $menu.prepend($('<li class="treeview-header-title"></li>').append($('<span></span>').text(title)));
            }
        });
        $('.sidebar-menu > li').on('mouseenter', function () {
            if (!$('body').hasClass('sidebar-collapse') || $(window).width() <= 767) return;
            var gap = 12, vh = window.innerHeight, liTop = this.getBoundingClientRect().top;
            this.style.setProperty('--li-top', liTop + 'px');
            var $menu = $(this).children('.treeview-menu');
            if (!$menu.length) return;
            $menu[0].style.setProperty('top', liTop + 'px', 'important');
            $menu.css('maxHeight', (vh - gap * 2) + 'px');
            var h = Math.min($menu.outerHeight(), vh - gap * 2);
            $menu[0].style.setProperty('top', Math.max(Math.min(liTop, vh - gap - h), gap) + 'px', 'important');
        });
        $('.select2').select2({ theme: "bootstrap" });
        $('.select2tag').select2({ theme: "bootstrap", tags: true });
        var listAtts = document.querySelectorAll(`button[type="submit"]`);
        listAtts.forEach(function (el) {
            if (el.addEventListener) { // all browsers except IE before version 9
                el.addEventListener("click", function () {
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
                    el.attachEvent("click", function () {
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

    function ask(field, text, onConfirm) {
        const txt = field.innerHTML;

        field.innerHTML = `<span class="loading"></span>`;
        field.setAttribute("disabled", true);

        Swal.fire({
            title: 'Are you sure?',
            text: text,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'Yes, proceed',
            cancelButtonText: 'Cancel',
        }).then((result) => {
            let delay = result.isConfirmed ? 400 : 500;

            setTimeout(() => {
                field.innerHTML = txt;
                field.removeAttribute("disabled");

                if (result.isConfirmed && typeof onConfirm === 'function') {
                    onConfirm(); // the caller does the work (an AJAX button) instead of submitting a form
                } else if (result.isConfirmed) {
                    const form = field.closest('form');
                    if (form) {
                        form.submit(); // manually submit the form
                    } else {
                        //fallback if not in a form
                        const href = field.getAttribute("href") || field.dataset.href;
                        if (href) window.location.href = href;
                    }
                }
            }, delay);
        });

        return false;
    }

    function apiGetText() {
        var el = listAttApi[posAttApi];
        if (el != undefined) {
            el.classList.add('api-skeleton');
            $.get(el.getAttribute('api-get-text'), function (data) {
                el.innerHTML = data;
                posAttApi++;
                if (posAttApi < listAttApi.length) {
                    apiGetText();
                }
            }).always(function () {
                el.classList.remove('api-skeleton');
            });
        }
    }

    function setKolaps() {
        if ($(window).width() > 767) {
            setTimeout(function() {
                var isCollapsed = $('body').hasClass('sidebar-collapse');
                setCookie('kolaps', isCollapsed ? 'true' : 'false', 30);
            }, 50);
        }
        return true;
    }

    $(document).on('collapsed.pushMenu', function () {
        if ($(window).width() > 767) {
            setCookie('kolaps', 'true', 30);
        }
    });

    $(document).on('expanded.pushMenu', function () {
        if ($(window).width() > 767) {
            setCookie('kolaps', 'false', 30);
        }
    });

    // Auto-close mobile sidebar drawer when tapping outside
    $(document).on('click touchstart', function (e) {
        if ($(window).width() <= 767 && $('body').hasClass('sidebar-open')) {
            if (!$(e.target).closest('.main-sidebar, .sidebar-toggle').length) {
                $('body').removeClass('sidebar-open');
            }
        }
    });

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

    $(function () {
        $('[data-toggle="tooltip"]').tooltip()
    })
    $("[data-toggle=popover]").popover();
</script>
{/literal}

</body>

</html>
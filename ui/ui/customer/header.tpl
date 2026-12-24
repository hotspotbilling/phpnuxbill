<!DOCTYPE html>
<html lang="en" class="has-aside-left has-aside-mobile-transition has-navbar-fixed-top has-aside-expanded">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>{$_title} - {$_c['CompanyName']}</title>

    <script>
        var appUrl = '{$app_url}';
    </script>

    <link rel="icon" href="{$_favicon}" />
    <link rel="apple-touch-icon" href="{$_apple_touch_icon}" />
    <link rel="manifest" href="{$_manifest}" />
    {include file="theme-color.tpl"}
    {include file="sw-register.tpl"}
    <link rel="stylesheet" href="{$app_url}/ui/ui/styles/bootstrap.min.css">
    <link rel="stylesheet" href="{$app_url}/ui/ui/fonts/ionicons/css/ionicons.min.css">
    <link rel="stylesheet" href="{$app_url}/ui/ui/fonts/font-awesome/css/font-awesome.min.css">
    <link rel="stylesheet" href="{$app_url}/ui/ui/styles/fontawesome.css">
    <link rel="stylesheet" href="{$app_url}/ui/ui/styles/phpnuxbill.min.css">
    <link rel="stylesheet" href="{$app_url}/ui/ui/styles/sweetalert2.min.css" />
    <script src="{$app_url}/ui/ui/scripts/sweetalert2.all.min.js"></script>
    <link rel="stylesheet" href="{$app_url}/ui/ui/styles/styles.customer.css?2026.11.11.1" />
    <link rel="stylesheet" href="{$app_url}/ui/ui/styles/customer-modern.css?2026.12.24.1" />
    {if !empty($_theme_customer_css)}
    {foreach $_theme_customer_css as $themeCss}
    <link rel="stylesheet" href="{$themeCss}" />
    {/foreach}
    {/if}
    <script src="{$app_url}/ui/ui/scripts/jquery.min.js"></script>
    <script src="{$app_url}/ui/ui/scripts/clipboard.min.js"></script>

    <style>

    </style>

    {if isset($xheader)}
    {$xheader}
    {/if}

</head>

<body class="hold-transition modern-skin-dark cm-chrome sidebar-mini fixed{if $_kolaps} sidebar-collapse{/if}">
    <script>
        /* apply the saved light / dark / system choice before anything paints (the switch in the footer keeps it in step) */
        (function () {
            try {
                var mode = localStorage.getItem('mode') || 'system';
                var dark = mode === 'dark' || (mode === 'system' && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
                if (dark) { document.body.classList.add('dark-mode'); }
            } catch (e) { }
        })();
    </script>
    <!-- Modal -->
    <div class="modal fade" id="subscribeModal" tabindex="-1" role="dialog" aria-labelledby="subscribeModalLabel">
        <div class="modal-dialog" role="document">
            <div class="modal-content custom-modal">
                <div class="modal-header custom-modal-header">
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                    <h4 class="modal-title" id="subscribeModalLabel">{Lang::T('Stay Updated')}!</h4>
                </div>
                <div class="modal-body text-center">
                    <svg class="img-responsive center-block" style="opacity: 0.75;" xmlns="http://www.w3.org/2000/svg"
                        width="64" height="64" viewBox="0 0 24 24" fill="currentColor"
                        class="icon icon-tabler icons-tabler-filled icon-tabler-bell-ringing">
                        <path stroke="none" d="M0 0h24v24H0z" fill="none" />
                        <path
                            d="M17.451 2.344a1 1 0 0 1 1.41 -.099a12.05 12.05 0 0 1 3.048 4.064a1 1 0 1 1 -1.818 .836a10.05 10.05 0 0 0 -2.54 -3.39a1 1 0 0 1 -.1 -1.41z" />
                        <path
                            d="M5.136 2.245a1 1 0 0 1 1.312 1.51a10.05 10.05 0 0 0 -2.54 3.39a1 1 0 1 1 -1.817 -.835a12.05 12.05 0 0 1 3.045 -4.065z" />
                        <path
                            d="M14.235 19c.865 0 1.322 1.024 .745 1.668a3.992 3.992 0 0 1 -2.98 1.332a3.992 3.992 0 0 1 -2.98 -1.332c-.552 -.616 -.158 -1.579 .634 -1.661l.11 -.006h4.471z" />
                        <path
                            d="M12 2c1.358 0 2.506 .903 2.875 2.141l.046 .171l.008 .043a8.013 8.013 0 0 1 4.024 6.069l.028 .287l.019 .289v2.931l.021 .136a3 3 0 0 0 1.143 1.847l.167 .117l.162 .099c.86 .487 .56 1.766 -.377 1.864l-.116 .006h-16c-1.028 0 -1.387 -1.364 -.493 -1.87a3 3 0 0 0 1.472 -2.063l.021 -.143l.001 -2.97a8 8 0 0 1 3.821 -6.454l.248 -.146l.01 -.043a3.003 3.003 0 0 1 2.562 -2.29l.182 -.017l.176 -.004z" />
                    </svg>
                    <p class="lead">{Lang::T('Get real-time notifications about events and activity.')}</p>
                    <p class="text-muted">{Lang::T('Would you like to enable push notifications?')}</p>
                </div>
                <div class="modal-footer text-center">
                    <button type="button" class="btn btn-primary" id="confirmSubscribe">{Lang::T('Yes,
                        Subscribe!')}</button>
                    <button type="button" class="btn btn-default" data-dismiss="modal">{Lang::T('No, Thanks')}</button>
                </div>
            </div>
        </div>
    </div>
    {* phones: the bar is drawn by .nav-shape (two sides and a middle piece with the notch the Buy button sits in), see customer-modern.css *}
    <nav class="bottom-nav cm-notch" aria-label="{Lang::T('Menu')}">
        <div class="nav-shape" aria-hidden="true">
            <i class="nav-side nav-side-start"></i>
            <svg class="nav-notch" width="140">
                <path class="nav-notch-fill" d="M0 0H5.5A22 22 0 0 1 27 17.33A44 44 0 0 0 113 17.33A22 22 0 0 1 134.5 0H140V240H0Z" />
                <path class="nav-notch-line" d="M0 .5H5.5A22 22 0 0 1 27 17.83A44 44 0 0 0 113 17.83A22 22 0 0 1 134.5 .5H140" />
            </svg>
            <i class="nav-side nav-side-end"></i>
            <i class="nav-glow"></i>
        </div>
        <a href="{$_url}home" class="nav-item {if $_system_menu eq 'home' }active {/if}"{if $_system_menu eq 'home' } aria-current="page"{/if}>
            <span class="nav-icon"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                    <path d="M10.2 1.9a2.8 2.8 0 0 1 3.6 0l7.2 6.2a2.8 2.8 0 0 1 1 2.1V19a3 3 0 0 1 -3 3h-2a1.5 1.5 0 0 1 -1.5 -1.500V17a1.5 1.5 0 0 0 -1.5 -1.500h-4A1.5 1.5 0 0 0 8.5 17v3.500A1.5 1.5 0 0 1 7 22H5a3 3 0 0 1 -3 -3v-8.800a2.8 2.8 0 0 1 1 -2.100z" />
                </svg></span>
            <span class="nav-label">{Lang::T('Home')}</span>
        </a>
        <a href="{$_url}order/history" class="nav-item {if $_system_menu eq 'history' }active {/if}"{if $_system_menu eq 'history' } aria-current="page"{/if}>
            <span class="nav-icon"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                    <circle cx="12" cy="12" r="10" />
                    <path class="nav-cut" d="M12 7v5.200l3.2 2" />
                </svg></span>
            <span class="nav-label">{Lang::T('History')}</span>
        </a>
        <div class="nav-item nav-item-fab{if $_system_menu eq 'package' } active {/if}">
            <a href="{$_url}order/package" class="floating-button" title="{Lang::T('Buy Package')}"
                aria-label="{Lang::T('Buy Package')}"{if $_system_menu eq 'package' } aria-current="page"{/if}><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                    <path
                        d="M6 2a1 1 0 0 1 .993 .883l.007 .117v1.068l13.071 .935a1 1 0 0 1 .929 1.024l-.01 .114l-1 7a1 1 0 0 1 -.877 .853l-.113 .006h-12v2h10a3 3 0 1 1 -2.995 3.176l-.005 -.176l.005 -.176c.017 -.288 .074 -.564 .166 -.824h-5.342a3 3 0 1 1 -5.824 1.176l-.005 -.176l.005 -.176a3.002 3.002 0 0 1 1.995 -2.654v-12.17h-1a1 1 0 0 1 -.993 -.883l-.007 -.117a1 1 0 0 1 .883 -.993l.117 -.007h2zm0 16a1 1 0 1 0 0 2a1 1 0 0 0 0 -2zm11 0a1 1 0 1 0 0 2a1 1 0 0 0 0 -2z" />
                </svg></a>
        </div>
        {if DataUsage::enabled()}
        <a href="{$_url}usage" class="nav-item {if $_system_menu eq 'usage' }active {/if}"{if $_system_menu eq 'usage' } aria-current="page"{/if}>
            <span class="nav-icon"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                    <rect x="2" y="2" width="20" height="20" rx="5" />
                    <path class="nav-cut" d="M7.5 16.500v-3M12 16.500v-9M16.5 16.500v-5.5" />
                </svg></span>
            <span class="nav-label">{Lang::T('Usage')}</span>
        </a>
        {else}
        <a href="{$_url}mail" class="nav-item {if $_system_menu eq 'inbox' }active {/if}"{if $_system_menu eq 'inbox' } aria-current="page"{/if}>
            <span class="nav-icon"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                    <circle cx="12" cy="12" r="10" />
                    <path class="nav-cut" d="M9.3 9.300a2.7 2.7 0 1 1 4 2.400c-.9 .5 -1.3 1 -1.3 1.900M12 17v.01" />
                </svg></span>
            <span class="nav-label">{Lang::T('Support')}</span>
        </a>
        {/if}
        <a href="#" class="nav-item" data-toggle="push-menu" role="button">
            <span class="nav-icon"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                    <circle cx="4" cy="12" r="2.9" />
                    <circle cx="12" cy="12" r="2.9" />
                    <circle cx="20" cy="12" r="2.9" />
                </svg></span>
            <span class="nav-label">{Lang::T('More')}</span>
        </a>
    </nav>

    <div class="wrapper">
        <header class="main-header" style="position:fixed; width: 100%">
            <a href="{Text::url('home')}" class="logo">
                <span class="logo-mini"><b>{$_c['CompanyName']|truncate:1:''|upper|escape}</b></span>
                <span class="logo-lg"><span class="cm-name">{$_c['CompanyName']}</span></span>
            </a>
            <nav class="navbar navbar-static-top">
                <a href="#" class="sidebar-toggle toggle" data-toggle="push-menu" role="button">
                    <span class="sr-only">Toggle navigation</span>
                </a>
                <div class="navbar-custom-menu">
                    <ul class="nav navbar-nav">
                        <li>
                            <a id="toggleIcon" class="toggle-container" href="#">
                                <i class="toggle-icon"><svg xmlns="http://www.w3.org/2000/svg"
                                        width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                        stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                                        class="icon icon-tabler icons-tabler-outline icon-tabler-moon">
                                        <path stroke="none" d="M0 0h24v24H0z" fill="none" />
                                        <path
                                            d="M12 3c.132 0 .263 0 .393 0a7.5 7.5 0 0 0 7.92 12.446a9 9 0 1 1 -8.313 -12.454z" />
                                    </svg></i>
                            </a>
                        </li>
                        <li class="dropdown tasks-menu">
                            <a href="#" class="dropdown-toggle" data-toggle="dropdown" aria-expanded="true">
                                <svg class="icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24"
                                    viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                                    stroke-linecap="round" stroke-linejoin="round"
                                    class="icon icon-tabler icons-tabler-outline icon-tabler-language">
                                    <path stroke="none" d="M0 0h24v24H0z" fill="none" />
                                    <path d="M4 5h7" />
                                    <path d="M9 3v2c0 4.418 -2.239 8 -5 8" />
                                    <path d="M5 9c0 2.144 2.952 3.908 6.7 4" />
                                    <path d="M12 20l4 -9l4 9" />
                                    <path d="M19.1 18h-6.2" />
                                </svg>
                            </a>
                            <ul class="dropdown-menu">
                                <li>
                                    <!-- inner menu: contains the actual data -->
                                    <ul class="menu"
                                        api-get-text="{Text::url('autoload_user/language&select=',$user_language)}">
                                    </ul>
                                </li>
                            </ul>
                        </li>
                        <li class="dropdown notifications-menu">
                            <a href="#" class="dropdown-toggle" data-toggle="dropdown" aria-expanded="false">
                                <svg class="icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24"
                                    viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                                    stroke-linecap="round" stroke-linejoin="round"
                                    class="icon icon-tabler icons-tabler-outline icon-tabler-bell">
                                    <path stroke="none" d="M0 0h24v24H0z" fill="none" />
                                    <path
                                        d="M10 5a2 2 0 1 1 4 0a7 7 0 0 1 4 6v3a4 4 0 0 0 2 3h-16a4 4 0 0 0 2 -3v-3a7 7 0 0 1 4 -6" />
                                    <path d="M9 17v1a3 3 0 0 0 6 0v-1" />
                                </svg>
                                <span class="label label-warning"
                                    api-get-text="{Text::url('autoload_user/inbox_unread')}"></span>
                            </a>
                            <ul class="dropdown-menu">
                                <li>
                                    <!-- inner menu: contains the actual data -->
                                    <ul class="menu" api-get-text="{Text::url('autoload_user/inbox')}"></ul>
                                </li>
                                <li class="footer"><a href="{Text::url('mail')}">{Lang::T('View All')}</a></li>
                            </ul>
                        </li>
                        <li class="dropdown user user-menu">
                            <a href="#" class="dropdown-toggle" data-toggle="dropdown">
                                {if $_c['enable_balance'] == 'yes'}
                                <span class="cm-balance">{Lang::moneyFormat($_user['balance'])}</span>
                                {else}
                                <span class="cm-balance cm-balance-name">{$_user['fullname']|escape}</span>
                                {/if}
                                <img src="{$app_url}/{$UPLOAD_PATH}{$_user['photo']}.thumb.jpg"
                                    onerror="this.src='https://www.gravatar.com/avatar/{$_user['email']|default:'user@example.com'|md5}?d=mp'" class="user-image"
                                    alt="User Image">
                            </a>
                            <ul class="dropdown-menu">
                                <li class="user-header">
                                    <img src="{$app_url}/{$UPLOAD_PATH}{$_user['photo']}.thumb.jpg"
                                        onerror="this.src='https://www.gravatar.com/avatar/{$_user['email']|default:'user@example.com'|md5}?d=mp'"
                                        class="img-circle" alt="User Image">

                                    <p>
                                        {$_user['fullname']|escape}
                                        <small>{$_user['phonenumber']|escape}<br>
                                            {$_user['email']|escape}</small>
                                    </p>
                                </li>
                                <li class="user-body">
                                    <div class="row">
                                        <div class="col-xs-7 text-center text-sm">
                                            <a href="{Text::url('accounts/change-password')}"><i
                                                    class="ion ion-settings"></i>
                                                {Lang::T('Change Password')}</a>
                                        </div>
                                        <div class="col-xs-5 text-center text-sm">
                                            <a href="{Text::url('accounts/profile')}"><i class="ion ion-person"></i>
                                                {Lang::T('My Account')}</a>
                                        </div>
                                    </div>
                                </li>
                                <li class="user-footer">
                                    <div class="pull-right">
                                        <a href="{Text::url('logout')}" class="btn btn-default btn-flat"><i
                                                class="ion ion-power"></i> {Lang::T('Logout')}</a>
                                    </div>
                                </li>
                            </ul>
                        </li>
                    </ul>
                </div>
            </nav>
        </header>

        <aside class="main-sidebar" style="position:fixed;">
            <section class="sidebar">
                <ul class="sidebar-menu fade-in" data-widget="tree">
                    <li {if $_system_menu eq 'home' }class="active" {/if}>
                        <a href="{Text::url('home')}">
                            <svg class="icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24"
                                viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                                stroke-linecap="round" stroke-linejoin="round"
                                class="icon icon-tabler icons-tabler-outline icon-tabler-home">
                                <path stroke="none" d="M0 0h24v24H0z" fill="none" />
                                <path d="M5 12l-2 0l9 -9l9 9l-2 0" />
                                <path d="M5 12v7a2 2 0 0 0 2 2h10a2 2 0 0 0 2 -2v-7" />
                                <path d="M9 21v-6a2 2 0 0 1 2 -2h2a2 2 0 0 1 2 2v6" />
                            </svg>
                            <span>{Lang::T('Dashboard')}</span>
                        </a>
                    </li>
                    {$_MENU_AFTER_DASHBOARD}
                    {if $_c['enable_balance'] == 'yes' and $_c['referral_enabled'] != 'no'}
                    <li {if $_system_menu eq 'referrals' }class="active" {/if}>
                        <a href="{Text::url('referrals')}">
                            <svg class="icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24"
                                viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                                stroke-linecap="round" stroke-linejoin="round">
                                <path stroke="none" d="M0 0h24v24H0z" fill="none"/>
                                <path d="M7 12l5 5l-1.5 1.5a3.5 3.5 0 1 1 -7 0v-10a3.5 3.5 0 1 1 7 0l-1.5 1.5l-5 5"/>
                                <path d="M17 12l-5 -5l1.5 -1.5a3.5 3.5 0 1 1 7 0v10a3.5 3.5 0 1 1 -7 0l1.5 -1.5l5 -5"/>
                            </svg>
                            <span>{Lang::T('Referrals')}</span>
                        </a>
                    </li>
                    {/if}
                    <li {if $_system_menu eq 'inbox' }class="active" {/if}>
                        <a href="{Text::url('mail')}">
                            <svg class="icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24"
                                viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                                stroke-linecap="round" stroke-linejoin="round"
                                class="icon icon-tabler icons-tabler-outline icon-tabler-mail">
                                <path stroke="none" d="M0 0h24v24H0z" fill="none" />
                                <path
                                    d="M3 7a2 2 0 0 1 2 -2h14a2 2 0 0 1 2 2v10a2 2 0 0 1 -2 2h-14a2 2 0 0 1 -2 -2v-10z" />
                                <path d="M3 7l9 6l9 -6" />
                            </svg>
                            <span>{Lang::T('Inbox')}</span>
                        </a>
                    </li>
                    {$_MENU_AFTER_INBOX}
                    {if $_c['disable_voucher'] != 'yes'}
                    <li {if $_system_menu eq 'voucher' }class="active" {/if}>
                        <a href="{Text::url('voucher/activation')}">
                            <svg class="icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24"
                                viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                                stroke-linecap="round" stroke-linejoin="round"
                                class="icon icon-tabler icons-tabler-outline icon-tabler-credit-card">
                                <path stroke="none" d="M0 0h24v24H0z" fill="none" />
                                <path
                                    d="M3 5m0 3a3 3 0 0 1 3 -3h12a3 3 0 0 1 3 3v8a3 3 0 0 1 -3 3h-12a3 3 0 0 1 -3 -3z" />
                                <path d="M3 10l18 0" />
                                <path d="M7 15l.01 0" />
                                <path d="M11 15l2 0" />
                            </svg>
                            <span>Voucher</span>
                        </a>
                    </li>
                    {/if}
                    {if $_c['payment_gateway'] != 'none' or $_c['payment_gateway'] == '' }
                    {if $_c['enable_balance'] == 'yes'}
                    <li {if $_system_menu eq 'balance' }class="active" {/if}>
                        <a href="{Text::url('order/balance')}">
                            <svg class="icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24"
                                viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                                stroke-linecap="round" stroke-linejoin="round"
                                class="icon icon-tabler icons-tabler-outline icon-tabler-shopping-cart-dollar">
                                <path stroke="none" d="M0 0h24v24H0z" fill="none" />
                                <path d="M4 19a2 2 0 1 0 4 0a2 2 0 0 0 -4 0" />
                                <path d="M13 17h-7v-14h-2" />
                                <path d="M6 5l14 1l-.575 4.022m-4.925 2.978h-8.5" />
                                <path d="M21 15h-2.5a1.5 1.5 0 0 0 0 3h1a1.5 1.5 0 0 1 0 3h-2.5" />
                                <path d="M19 21v1m0 -8v1" />
                            </svg>
                            <span>{Lang::T('Buy Balance')}</span>
                        </a>
                    </li>
                    {/if}
                    <li {if $_system_menu eq 'package' }class="active" {/if}>
                        <a href="{Text::url('order/package')}">
                            <svg class="icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24"
                                viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                                stroke-linecap="round" stroke-linejoin="round"
                                class="icon icon-tabler icons-tabler-outline icon-tabler-basket-down">
                                <path stroke="none" d="M0 0h24v24H0z" fill="none" />
                                <path d="M17 10l-2 -6" />
                                <path d="M7 10l2 -6" />
                                <path
                                    d="M12 20h-4.756a3 3 0 0 1 -2.965 -2.544l-1.255 -7.152a2 2 0 0 1 1.977 -2.304h13.999a2 2 0 0 1 1.977 2.304l-.349 1.989" />
                                <path d="M10 14a2 2 0 1 0 4 0a2 2 0 0 0 -4 0" />
                                <path d="M19 16v6" />
                                <path d="M22 19l-3 3l-3 -3" />
                            </svg>
                            <span>{Lang::T('Buy Package')}</span>
                        </a>
                    </li>
                    <li {if $_system_menu eq 'history' }class="active" {/if}>
                        <a href="{Text::url('order/history')}">
                            <svg class="icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24"
                                viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                                stroke-linecap="round" stroke-linejoin="round"
                                class="icon icon-tabler icons-tabler-outline icon-tabler-receipt">
                                <path stroke="none" d="M0 0h24v24H0z" fill="none" />
                                <path
                                    d="M5 21v-16a2 2 0 0 1 2 -2h10a2 2 0 0 1 2 2v16l-3 -2l-2 2l-2 -2l-2 2l-2 -2l-3 2m4 -14h6m-6 4h6m-2 4h2" />
                            </svg>
                            <span>{Lang::T('Payment History')}</span>
                        </a>
                    </li>
                    {/if}
                    {$_MENU_AFTER_ORDER}
                    <li {if $_system_menu eq 'list-activated' }class="active" {/if}>
                        <a href="{Text::url('voucher/list-activated')}">
                            <svg class="icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24"
                                viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                                stroke-linecap="round" stroke-linejoin="round"
                                class="icon icon-tabler icons-tabler-outline icon-tabler-versions">
                                <path stroke="none" d="M0 0h24v24H0z" fill="none" />
                                <path
                                    d="M10 5m0 2a2 2 0 0 1 2 -2h6a2 2 0 0 1 2 2v10a2 2 0 0 1 -2 2h-6a2 2 0 0 1 -2 -2z" />
                                <path d="M7 7l0 10" />
                                <path d="M4 8l0 8" />
                            </svg>
                            <span>{Lang::T('Activation History')}</span>
                        </a>
                    </li>
                    {if DataUsage::enabled()}
                    <li {if $_system_menu eq 'usage' }class="active" {/if}>
                        <a href="{Text::url('usage')}">
                            <svg class="icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24"
                                viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                                stroke-linecap="round" stroke-linejoin="round"
                                class="icon icon-tabler icons-tabler-outline icon-tabler-chart-bar">
                                <path stroke="none" d="M0 0h24v24H0z" fill="none" />
                                <path d="M3 13a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v6a1 1 0 0 1 -1 1h-4a1 1 0 0 1 -1 -1z" />
                                <path d="M15 9a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v10a1 1 0 0 1 -1 1h-4a1 1 0 0 1 -1 -1z" />
                                <path d="M9 5a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v14a1 1 0 0 1 -1 1h-4a1 1 0 0 1 -1 -1z" />
                                <path d="M4 20h14" />
                            </svg>
                            <span>{Lang::T('Data Usage')}</span>
                        </a>
                    </li>
                    {/if}
                    {$_MENU_AFTER_HISTORY}
                </ul>
            </section>
        </aside>

        <div class="content-wrapper">
            <section class="content-header">
                <h1>
                    {$_title}
                </h1>
            </section>
            <section class="content fade-in" id="dashboard-content">
                {if isset($notify)}
                <script>
                    // Display SweetAlert toast notification
                    Swal.fire({
                        icon: '{if $notify_t == "s"}success{else}warning{/if}',
                        title: {$notify|escape|replace:'&lt;br&gt;':'<br>'|replace:'&lt;b&gt;':'<b>'|replace:'&lt;/b&gt;':'</b>'|json_encode},
                        position: 'top-end',
                        showConfirmButton: false,
                        timer: 5000,
                        timerProgressBar: true,
                        didOpen: (toast) => {
                            toast.addEventListener('mouseenter', Swal.stopTimer)
                            toast.addEventListener('mouseleave', Swal.resumeTimer)
                        }
                    });
                </script>
                {/if}

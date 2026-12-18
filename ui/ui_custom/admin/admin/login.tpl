<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1">
    <title>{Lang::T('Login')} - {$_c['CompanyName']}</title>
    <link rel="shortcut icon" href="{$app_url}/ui/ui/images/logo.png" type="image/x-icon" />
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400..700&display=swap">
    <link rel="stylesheet" href="{$app_url}/ui/ui/styles/bootstrap.min.css">
    <link rel="stylesheet" href="{$app_url}/ui/ui/fonts/phosphor-bold/style.css" />
    <link rel="stylesheet" href="{$app_url}/ui/ui/styles/modern-AdminLTE.min.css">
    <link rel="stylesheet" href="{$app_url}/ui/ui_custom/styles/theme.css?v=2026.12.12bs" />
    <script>
        if (localStorage.getItem('mode') === 'dark') document.documentElement.classList.add('pre-dark');
    </script>
</head>

<body class="modern-skin-dark nux-auth">
    <script>
        if (document.documentElement.classList.contains('pre-dark')) document.body.classList.add('dark-mode');
    </script>
    <main class="nux-auth-wrap">
        <div class="nux-auth-brand">
            <span class="nux-auth-mark"><i class="ph-bold ph-wifi-high"></i></span>
            <span>{$_c['CompanyName']}</span>
        </div>
        <div class="nux-auth-card">
            <h1>{Lang::T('Enter Admin Area')}</h1>
            <p class="nux-auth-sub">{Lang::T('Login')} &middot; {$_c['CompanyName']}</p>
            {if isset($notify)}
                <div class="alert alert-danger">{$notify}</div>
            {/if}
            <form action="{Text::url('admin/post')}" method="post">
                <input type="hidden" name="csrf_token" value="{$csrf_token}">
                <div class="form-group">
                    <label for="username">{Lang::T('Username')}</label>
                    <input type="text" required class="form-control" id="username" name="username"
                        autocomplete="username" autofocus placeholder="{Lang::T('Username')}">
                </div>
                <div class="form-group">
                    <label for="password">{Lang::T('Password')}</label>
                    <input type="password" required class="form-control" id="password" name="password"
                        autocomplete="current-password" placeholder="{Lang::T('Password')}">
                </div>
                {if $_c['turnstile_admin_enabled']=='1' && $_c['turnstile_site_key'] ne ''}
                    <div class="form-group">
                        <div class="cf-turnstile" data-sitekey="{$_c['turnstile_site_key']}" data-theme="auto"
                            data-action="admin_login"></div>
                    </div>
                    <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
                {/if}
                <button type="submit" class="btn btn-primary btn-block">{Lang::T('Login')}</button>
            </form>
        </div>
        <a href="{Text::url('login')}" class="nux-auth-back"><i class="ph-bold ph-arrow-left"></i>
            {Lang::T('Go Back')}</a>
    </main>
</body>

</html>

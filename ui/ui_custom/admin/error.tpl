<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1">
    <title>Error - PHPNuxBill</title>
    <link rel="shortcut icon" href="{$app_url}/ui/ui/images/logo.png" type="image/x-icon" />
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400..700&display=swap">
    <link rel="stylesheet" href="{$app_url}/ui/ui/styles/bootstrap.min.css">
    <link rel="stylesheet" href="{$app_url}/ui/ui/fonts/ionicons/css/ionicons.min.css">
    <link rel="stylesheet" href="{$app_url}/ui/ui/fonts/font-awesome/css/font-awesome.min.css">
    <link rel="stylesheet" href="{$app_url}/ui/ui/styles/modern-AdminLTE.min.css">
    <link rel="stylesheet" href="{$app_url}/ui/ui_custom/styles/theme.css?v=2026.11.30l" />
</head>

<body class="modern-skin-dark nux-auth">
    <script>
        if (localStorage.getItem('mode') === 'dark') document.body.classList.add('dark-mode');
    </script>
    <main class="nux-auth-wrap">
        <div class="nux-auth-card nux-error-card">
            <div class="nux-error-head">
                <span class="nux-metric-icon tone-red"><i class="ion ion-alert-circled"></i></span>
                <h1>{$error_title}</h1>
            </div>
            <div class="nux-error-msg">{$error_message}</div>

            <h2 class="nux-error-sub">Mikrotik troubleshooting</h2>
            <ul class="nux-error-list">
                <li>{Lang::T('Make sure you use API Port, Default 8728')}</li>
                <li>{Lang::T('Make sure Username and Password are correct')}</li>
                <li>{Lang::T('Make sure your hosting not blocking port to external')}</li>
                <li>{Lang::T('Make sure your Mikrotik accessible from PHPNuxBill')}</li>
            </ul>
            <p class="nux-auth-sub">{Lang::T('If you just update PHPNuxBill from upload files, try click Update')}
                Database</p>

            <div class="nux-error-actions">
                <a href="javascript::history.back()" onclick="history.back()" class="btn btn-default btn-sm"><i
                        class="fa fa-arrow-left"></i> {Lang::T('Back')}</a>
                <span class="nux-spacer"></span>
                <a href="./update.php?step=4" class="btn btn-default btn-sm">{Lang::T('Update')} Database</a>
                <a href="{Text::url('community#update')}" class="btn btn-primary btn-sm">{Lang::T('Update PHPNuxBill')}</a>
            </div>
            <div class="nux-error-help">
                <a href="https://github.com/hotspotbilling/phpnuxbill/discussions" target="_blank"
                    rel="noopener">{Lang::T('Ask Github Community')}</a>
                <span>&middot;</span>
                <a href="https://t.me/phpnuxbill" target="_blank" rel="noopener">{Lang::T('Ask Telegram Community')}</a>
            </div>
        </div>
    </main>
</body>

</html>

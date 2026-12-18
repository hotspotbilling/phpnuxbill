
{if $_c['enable_balance'] == 'yes' && $_c['allow_balance_transfer'] == 'yes'}
    <div class="box box-primary box-solid mb30">
        <div class="box-header">
            <h4 class="box-title">{Lang::T("Transfer Balance")}</h4>
        </div>
        <div class="box-body p-0">
            <form method="post" onsubmit="return askConfirm()" role="form" action="{Text::url('home')}">
                <input type="hidden" name="csrf_token" value="{$csrf_token|escape:'html'}">
                <div class="form-group">
                    <div class="col-sm-5">
                        <input type="text" id="username" name="username" class="form-control" required
                            placeholder="{Lang::T('Friend Usernames')}">
                    </div>
                    <div class="col-sm-5">
                        <input type="number" id="balance" name="balance" autocomplete="off" class="form-control"
                            required step="0.01" min="0.01" max="1000000" placeholder="{Lang::T('Balance Amount')}">
                    </div>
                    <div class="form-group col-sm-2" align="center">
                        <button class="btn btn-success btn-block" id="sendBtn" type="submit" name="send"
                            onclick="return ask(this, '{Lang::T(" Are You Sure?")}')" value="balance"><i
                                class="ph-bold ph-paper-plane-tilt"></i></button>
                    </div>
                </div>
            </form>
            <script>
                function askConfirm() {
                    if (confirm('{Lang::T('Send yours balance ? ')}')) {
                    setTimeout(() => {
                        document.getElementById('sendBtn').setAttribute('disabled', '');
                    }, 1000);
                    return true;
                }
                return false;
                }
            </script>
        </div>
    </div>
{/if}

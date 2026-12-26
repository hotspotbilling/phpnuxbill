{include file="sections/header.tpl"}

<div class="rb">
    <div class="rb-top">
        <a href="{Text::url('community')}" class="rb-btn"><i class="fa fa-arrow-left" aria-hidden="true"></i> {Lang::T('Community')}</a>
    </div>

    <div class="rb-card rb-pad">
        <div class="rb-intro">
            <i class="fa fa-history" aria-hidden="true"></i>
            <div>
                <b>{Lang::T('Choose a version to install')}</b>
                <p>{Lang::T('You are running')} <strong>{$current_version|escape}</strong>. {Lang::T('Choose a version below. The updater opens with its address filled in and nothing is downloaded until you press the button there.')}</p>
                <p><strong>{Lang::T('A rollback restores the program files only.')}</strong> {Lang::T('Database changes are not undone. Back up your database first.')}</p>
                <p><strong>{Lang::T('Legacy versions are the original PHPNuxBill.')}</strong> {Lang::T('They do not have the features of Ultimate, and may not work with a database Ultimate has changed.')}</p>
            </div>
        </div>
    </div>

    <div class="rb-card">
        <div class="rb-bar">
            <div class="rb-tabs" role="tablist">
                <button type="button" class="rb-tab" role="tab" id="rbTabReleases" aria-selected="true" aria-controls="rbReleases" data-target="rbReleases">{Lang::T('Releases')}<small>{count($releases)}</small></button>
                <button type="button" class="rb-tab" role="tab" id="rbTabMaster" aria-selected="false" aria-controls="rbMaster" data-target="rbMaster">Master<small>{count($masters)}</small></button>
                {if $devs !== null}<button type="button" class="rb-tab" role="tab" id="rbTabDev" aria-selected="false" aria-controls="rbDev" data-target="rbDev">Development<small>{count($devs)}</small></button>{/if}
            </div>
            <input type="search" autocomplete="off" class="rb-search" id="rbSearch" placeholder="{Lang::T('Search')}..." aria-label="{Lang::T('Search')}">
        </div>

        <ul class="rb-list" id="rbReleases" role="tabpanel" aria-labelledby="rbTabReleases">
            {foreach $releases as $r}
                <li class="rb-row" data-text="{($r.name|cat:' '|cat:$r.tag|cat:' '|cat:$r.notes)|lower|escape}">
                    <div>
                        <div class="rb-subject">{$r.name|escape}
                            {if $r.order eq 0}<span class="rb-tag rb-tag--on">{Lang::T('Installed')}</span>{/if}
                            {if $r.pre}<span class="rb-tag">{Lang::T('Pre-release')}</span>{/if}
                            {if $r.legacy}<span class="rb-tag rb-tag--warn">{Lang::T('Legacy')}</span>{/if}
                        </div>
                        <div class="rb-meta">
                            <span>{Lang::dateTimeFormat($r.date)}</span>
                            <a class="rb-sha" href="https://github.com/hotspotbilling/phpnuxbill/releases/tag/{$r.tag|escape}" target="_blank" rel="noopener" title="{Lang::T('View on GitHub')}">{$r.tag|escape}</a>
                        </div>
                        {if $r.notes neq ''}<details class="rb-notes"><summary>{Lang::T('Release notes')}</summary><p class="rb-body">{$r.notes|escape}</p></details>{/if}
                    </div>
                    {if $r.order neq 0}
                        <a class="rb-btn" href="{$app_url}/update.php?{if $r.order lt 0}older=1&amp;{/if}update_url=https://github.com/hotspotbilling/phpnuxbill/archive/refs/tags/{$r.tag|escape}.zip">{if $r.order lt 0}<i class="fa fa-history" aria-hidden="true"></i> {Lang::T('Roll back to this')}{else}<i class="fa fa-cloud-download" aria-hidden="true"></i> {Lang::T('Install this version')}{/if}</a>
                    {/if}
                </li>
            {foreachelse}
                <li class="rb-empty"><b>{Lang::T('No versions to show')}</b>{Lang::T('GitHub could not be reached or has limited requests for now. Try again in a few minutes.')}</li>
            {/foreach}
        </ul>
        {$branches = ['rbMaster' => $masters]}
        {if $devs !== null}{$branches['rbDev'] = $devs}{/if}
        {foreach from=$branches key=listId item=commits}
            <ul class="rb-list" id="{$listId}" role="tabpanel" aria-labelledby="{if $listId eq 'rbDev'}rbTabDev{else}rbTabMaster{/if}" hidden>
                {if $listId eq 'rbDev'}
                    <li class="rb-note">{Lang::T('Unfinished work, for testing only.')}</li>
                {elseif $master_version neq ''}
                    <li class="rb-note">{Lang::T('Master holds version')} <strong>{$master_version|escape}</strong>.{if $master_legacy} {Lang::T('It is a Legacy version, older than PHPNuxBill Ultimate.')}{/if}</li>
                {/if}
                {foreach $commits as $c}
                    <li class="rb-row" data-text="{($c.subject|cat:' '|cat:$c.body|cat:' '|cat:$c.short|cat:' '|cat:$c.author)|lower|escape}">
                        <div>
                            <div class="rb-subject">{$c.subject|escape}</div>
                            {if $c.body neq ''}<p class="rb-body">{$c.body|escape}</p>{/if}
                            <div class="rb-meta">
                                <span>{Lang::dateTimeFormat($c.date)}</span>
                                {if $c.author neq ''}<span>{$c.author|escape}</span>{/if}
                                <a class="rb-sha" href="https://github.com/hotspotbilling/phpnuxbill/commit/{$c.sha}" target="_blank" rel="noopener" title="{Lang::T('View on GitHub')}">{$c.short}</a>
                            </div>
                        </div>
                        <a class="rb-btn" href="{$app_url}/update.php?older=1&amp;update_url=https://github.com/hotspotbilling/phpnuxbill/archive/{$c.sha}.zip"><i class="fa fa-history" aria-hidden="true"></i> {Lang::T('Roll back to this')}</a>
                    </li>
                {foreachelse}
                    <li class="rb-empty"><b>{Lang::T('No versions to show')}</b>{Lang::T('GitHub could not be reached or has limited requests for now. Try again in a few minutes.')}</li>
                {/foreach}
            </ul>
        {/foreach}
        <div class="rb-empty" id="rbNone" hidden><b>{Lang::T('No version matches your search')}</b></div>
    </div>
</div>

{literal}
<script>
window.addEventListener('DOMContentLoaded', function () {
    var tabs = document.querySelectorAll('.rb-tab');
    var search = document.getElementById('rbSearch');
    var none = document.getElementById('rbNone');
    function current() {
        for (var i = 0; i < tabs.length; i++) { if (tabs[i].getAttribute('aria-selected') === 'true') { return document.getElementById(tabs[i].dataset.target); } }
    }
    function filter() {
        var q = search.value.trim().toLowerCase(), list = current(), shown = 0;
        list.querySelectorAll('.rb-row').forEach(function (row) {
            var ok = !q || (row.dataset.text || '').indexOf(q) !== -1;
            row.hidden = !ok;
            if (ok) { shown++; }
        });
        none.hidden = shown > 0 || !list.querySelector('.rb-row');
    }
    tabs.forEach(function (t) {
        t.addEventListener('click', function () {
            tabs.forEach(function (o) {
                var on = o === t;
                o.setAttribute('aria-selected', on ? 'true' : 'false');
                document.getElementById(o.dataset.target).hidden = !on;
            });
            filter();
        });
    });
    search.addEventListener('input', filter);
});
</script>
{/literal}
{include file="sections/footer.tpl"}

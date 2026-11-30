{include file="sections/header.tpl"}

<div class="panel panel-primary">
    <div class="panel-heading">
        {Lang::T('Installed Devices')}
    </div>
    <div class="panel-body">
        <div class="row nux-devices">
            {foreach $devices  as $d}
                <div class="col-md-3">
                    <div class="panel nux-device-card">
                        <div class="panel-heading"><b>{$d['title']}</b> <small>by {$d['author']}</small></div>
                        <div class="panel-body">{nl2br(strip_tags($d['description']))}</div>
                        <div class="panel-footer">
                            <span class="label label-default">{$d['file']}</span>
                            {foreach $d['url']  as $name => $url}
                                <a href="{$url}" target="_blank" class="label label-primary">{$name}</a>
                            {/foreach}
                        </div>
                    </div>
                </div>
            {/foreach}
        </div>
    </div>
</div>

{include file="sections/footer.tpl"}

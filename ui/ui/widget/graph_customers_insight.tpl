<div class="panel panel-info panel-hovered mb20 activities">
    <div class="panel-heading nux-insight-head">
        <span class="nux-insight-title">{Lang::T('Insights')}</span>
    </div>
    <div class="panel-body">
        {if $insight.empty}
        <div class="nux-insight-empty">{Lang::T('No data yet')}</div>
        {else}
        <div class="nux-insight">
            <div class="nux-insight-donut">
                <svg viewBox="0 0 180 180" role="img" aria-label="{Lang::T('Insights')}">
                    <defs>
                        <pattern id="nuxPatExpired{$insight.uid}" width="8" height="8" patternUnits="userSpaceOnUse">
                            <rect width="8" height="8" fill="var(--danger)"></rect>
                            <rect width="4" height="4" fill="color-mix(in srgb, var(--danger) 55%, var(--surface))"></rect>
                            <rect x="4" y="4" width="4" height="4" fill="color-mix(in srgb, var(--danger) 55%, var(--surface))"></rect>
                        </pattern>
                        <pattern id="nuxPatInactive{$insight.uid}" width="7" height="7" patternUnits="userSpaceOnUse">
                            <rect width="7" height="7" fill="var(--bg-3)"></rect>
                            <circle cx="3.5" cy="3.5" r="1.6" fill="var(--text-3)"></circle>
                        </pattern>
                    </defs>
                    <g transform="rotate(-90 90 90)">
                        <circle cx="90" cy="90" r="70" fill="none" stroke="var(--bg-3)" stroke-width="26"></circle>
                        {foreach $insight.segments as $s}
                        {if $s.value > 0}<circle cx="90" cy="90" r="70" fill="none" stroke="{if $s.key eq 'active'}var(--success){elseif $s.key eq 'expired'}url(#nuxPatExpired{$insight.uid}){else}url(#nuxPatInactive{$insight.uid}){/if}" stroke-width="26" stroke-dasharray="{$s.dash} {$s.rest}" stroke-dashoffset="{$s.offset}"><title>{$s.label}: {$s.pct}%</title></circle>{/if}
                        {/foreach}
                    </g>
                </svg>
                <div class="nux-insight-center" aria-hidden="true">
                    <strong>{$insight.totalLabel}</strong>
                    <span>{Lang::T('Users')}</span>
                </div>
            </div>
            <ul class="nux-insight-legend">
                {foreach $insight.segments as $s}
                <li>
                    <span class="nux-insight-swatch sw-{$s.key}" aria-hidden="true"></span>
                    <span class="nux-insight-legend-label">{$s.label}</span>
                    <span class="nux-insight-pct">{$s.pct}%</span>
                </li>
                {/foreach}
            </ul>
        </div>
        {/if}
    </div>
</div>

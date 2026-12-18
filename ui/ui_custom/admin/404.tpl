{include file="sections/header.tpl"}

<div class="nux-404">
    <div class="nux-404-card">
        <span class="nux-404-code">404</span>
        <span class="nux-404-icon"><i class="ph-bold ph-wifi-high"></i></span>
        <h2>{Lang::T("Page Not Found")}</h2>
        <p>{Lang::T("Sorry, the page you are looking for is not available.")}<br>
            {Lang::T("Please return to the main page.")}</p>
        <a href="{Text::url('dashboard')}" class="btn btn-primary">
            <i class="ph-bold ph-arrow-left"></i> {Lang::T("Back to Dashboard")}
        </a>
    </div>
</div>

{include file="sections/footer.tpl"}

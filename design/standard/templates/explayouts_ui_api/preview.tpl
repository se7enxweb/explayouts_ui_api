<!DOCTYPE html>
<html lang="{$locale|wash}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{'%name - Preview'|i18n( 'design/standard/explayouts_ui_api/preview',, hash( '%name', $layout.name|wash ) )}</title>
    <link rel="stylesheet" type="text/css" href={'stylesheets/netgen-layouts.css'|ezdesign('no')} />
    <link rel="stylesheet" type="text/css" href={'stylesheets/explayouts-pages.css'|ezdesign('no')} />
</head>
<body>
    <div class="ngl-preview">
        <div class="ngl-preview-header">
            <h1>{$layout.name|wash}</h1>
            <p>{'Layout type:'|i18n( 'design/standard/explayouts_ui_api/preview' )} <strong>{$layout.layout_type|wash}</strong></p>
        </div>
        {foreach $zones as $zone}
            <div class="zone-preview zone-{$zone.identifier|wash}">
                <h4>{'Zone:'|i18n( 'design/standard/explayouts_ui_api/preview' )} {$zone.identifier|wash}</h4>
                {foreach $zone.blocks as $block}
                    <div class="block-preview block-{$block.definition_identifier|wash}">
                        {$block.html}
                    </div>
                {/foreach}
            </div>
        {/foreach}
    </div>
</body>
</html>

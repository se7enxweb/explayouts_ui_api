<!DOCTYPE html>
<html lang="{$locale|wash}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{'Layout Mappings'|i18n( 'design/standard/explayouts_ui_api/mappings' )}</title>
    <link rel="stylesheet" type="text/css" href={'stylesheets/netgen-layouts.css'|ezdesign('no')} />
    <link rel="stylesheet" type="text/css" href={'stylesheets/explayouts-pages.css'|ezdesign('no')} />
</head>
<body>
    <div class="ngl-admin">
        <h1>{'Layout Mappings'|i18n( 'design/standard/explayouts_ui_api/mappings' )}</h1>
        <table>
            <thead>
                <tr>
                    <th>{'Layout ID'|i18n( 'design/standard/explayouts_ui_api/mappings' )}</th>
                    <th>{'Layout name'|i18n( 'design/standard/explayouts_ui_api/mappings' )}</th>
                    <th>{'Rules mapped'|i18n( 'design/standard/explayouts_ui_api/mappings' )}</th>
                </tr>
            </thead>
            <tbody>
                {foreach $mappings as $mapping}
                    <tr>
                        <td>{$mapping.layout_id}</td>
                        <td>{$mapping.layout_name|wash}</td>
                        <td>{$mapping.count}</td>
                    </tr>
                {/foreach}
            </tbody>
        </table>
    </div>
</body>
</html>

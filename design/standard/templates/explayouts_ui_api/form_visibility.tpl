{* When a block or an item is shown; used by the forms of both. $settings: expLayoutsUIDisplaySettings, $id: prefix of
   the ids. The times appear with "Between two times" only (js-dependable-selects-group). *}
<div class="js-dependable-selects-group">
    <div class="row-input">
        <label for="{$id}_visibility">{'Visibility'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</label>
        <select id="{$id}_visibility" name="settings[visibility]" class="form-control js-master js-always-show">
            <option value="visible"{if $settings.visibility|eq( 'visible' )} selected="selected"{/if}>{'Shown'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</option>
            <option value="hidden"{if $settings.visibility|eq( 'hidden' )} selected="selected"{/if}>{'Hidden'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</option>
            <option value="scheduled"{if $settings.visibility|eq( 'scheduled' )} selected="selected"{/if}>{'Between two times'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</option>
        </select>
    </div>
    <div data-linked-value="scheduled">
        <div class="row-input">
            <label for="{$id}_from">{'Shown from'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</label>
            <input type="datetime-local" id="{$id}_from" name="settings[visible_from]" value="{$settings.visible_from|wash()}" class="form-control" />
        </div>
        <div class="row-input">
            <label for="{$id}_to">{'Shown until'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</label>
            <input type="datetime-local" id="{$id}_to" name="settings[visible_to]" value="{$settings.visible_to|wash()}" class="form-control" />
        </div>
        <p class="input-note">{'Empty means open. Time zone: %zone'|i18n( 'design/standard/explayouts_ui_api/form_display', '', hash( '%zone', $settings.time_zone ) )|wash()}</p>
    </div>
</div>

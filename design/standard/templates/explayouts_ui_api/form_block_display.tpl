{* The display settings of a block: visibility, page cache and languages. Saved by the auto-submit of the sidebar. *}
<div class="layouts-form">
<form method="post" action="{$action_url}" class="block-form display-form" name="display_edit">
    <input type="hidden" name="ezxform_token" value="{$ezxform_token|wash()}" />
    {include uri='design:explayouts_ui_api/form_visibility.tpl' settings=$settings id='display_edit'}

    <div class="js-dependable-selects-group">
        <div class="row-input">
            <label for="display_edit_cache">{'Page cache'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</label>
            <select id="display_edit_cache" name="settings[cache]" class="form-control js-master js-always-show" aria-describedby="display_edit_cache_note">
                <option value="default"{if $settings.cache|eq( 'default' )} selected="selected"{/if}>{'As the site'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</option>
                <option value="lifetime"{if $settings.cache|eq( 'lifetime' )} selected="selected"{/if}>{'Limit the time'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</option>
                <option value="off"{if $settings.cache|eq( 'off' )} selected="selected"{/if}>{'Do not cache the whole page'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</option>
            </select>
        </div>
        <p class="input-note" id="display_edit_cache_note">{'This counts for every page that shows this block, not for the block alone: pages are cached as a whole.'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</p>
        <div data-linked-value="lifetime">
            <div class="row-input">
                <label for="display_edit_lifetime">{'Longest time in seconds'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</label>
                <input type="number" id="display_edit_lifetime" name="settings[lifetime]" value="{$settings.lifetime|wash()}" min="{$settings.minimum_lifetime}" step="1" class="form-control" />
            </div>
            <p class="input-note">{'At least %seconds seconds; a smaller number is raised to it.'|i18n( 'design/standard/explayouts_ui_api/form_display', '', hash( '%seconds', $settings.minimum_lifetime ) )}</p>
        </div>
        <div data-linked-value="off">
            <p class="input-note display-warning" role="note">{'Careful: every page that shows this block is then built anew for every visitor. These pages get slower and the server has more to do. Choose this only when the block has to be up to date to the second.'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</p>
        </div>
    </div>

    <div class="row-input">
        <label for="display_edit_translatable">{'Translations of this block'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</label>
        <select id="display_edit_translatable" name="settings[translatable]" class="form-control js-always-show">
            <option value="1"{if $settings.translatable} selected="selected"{/if}>{'Show them'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</option>
            <option value="0"{if $settings.translatable|not} selected="selected"{/if}>{'Show the text of the main language everywhere'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</option>
        </select>
    </div>
    <div class="row-input">
        <label for="display_edit_always_available">{'Languages without a translation'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</label>
        <select id="display_edit_always_available" name="settings[always_available]" class="form-control js-always-show">
            <option value="1"{if $settings.always_available} selected="selected"{/if}>{'As the site'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</option>
            <option value="0"{if $settings.always_available|not} selected="selected"{/if}>{'Hide the block'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</option>
        </select>
    </div>
</form>
</div>

{* The display settings of one item of a manual collection, in a dialog: its view type and its visibility. *}
<div class="modal-dialog">
    <div class="modal-content">
        <div class="modal-body layouts-form">
            {if $settings}
            <form method="post" action="{$action_url}" name="item_display">
                <input type="hidden" name="ezxform_token" value="{$ezxform_token|wash()}" />
                {if or( count( $view_types )|gt( 0 ), $settings.view_type|ne( '' ) )}
                <div class="row-input">
                    <label for="item_display_view_type">{'Item view type'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</label>
                    <select id="item_display_view_type" name="settings[view_type]" class="form-control">
                        <option value="">{'As the block'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</option>
                        {foreach $view_types as $view_type => $view_type_name}
                            <option value="{$view_type|wash()}"{if $settings.view_type|eq( $view_type )} selected="selected"{/if}>{$view_type_name|i18n( 'design/standard/explayouts_ui_api/parameters' )|wash()}</option>
                        {/foreach}
                        {if and( $settings.view_type|ne( '' ), is_set( $view_types[$settings.view_type] )|not )}
                            <option value="{$settings.view_type|wash()}" selected="selected">{$settings.view_type|wash()}</option>
                        {/if}
                    </select>
                </div>
                {/if}
                {include uri='design:explayouts_ui_api/form_visibility.tpl' settings=$settings id='item_display'}
            </form>
            {else}
            <p>{'The database of the layouts has no place for these settings yet: its update has not run.'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</p>
            {/if}
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-link action_cancel" data-dismiss="modal">{'Cancel'|i18n( 'design/standard/explayouts_ui_api/form_block_edit' )}</button>
            {if $settings}<button type="button" class="btn btn-primary action_apply">{'Save'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</button>{/if}
        </div>
    </div>
</div>

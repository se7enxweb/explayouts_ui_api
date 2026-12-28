{* Name and description of a layout, in a dialog: a click on the name in the header of the editor. *}
<div class="modal-dialog">
    <div class="modal-content">
        <div class="modal-body layouts-form">
            <form method="post" action="{$action_url}" name="layout_edit">
                <input type="hidden" name="ezxform_token" value="{$ezxform_token|wash()}" />
                <div class="form-group">
                    <label for="layout_edit_name">{'Name'|i18n( 'design/standard/explayouts_ui_api/form_create' )}</label>
                    <input type="text" id="layout_edit_name" name="name" value="{$layout_name|wash()}" class="form-control" required="required" />
                </div>
                {if $has_description}
                <div class="form-group">
                    <label for="layout_edit_description">{'Description'|i18n( 'design/standard/explayouts_ui_api/form_create' )}</label>
                    <textarea id="layout_edit_description" name="description" class="form-control" rows="4">{$layout_description|wash()}</textarea>
                </div>
                {/if}
            </form>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-link action_cancel" data-dismiss="modal">{'Cancel'|i18n( 'design/standard/explayouts_ui_api/form_block_edit' )}</button>
            <button type="button" class="btn btn-primary action_apply">{'Save'|i18n( 'design/standard/explayouts_ui_api/form_display' )}</button>
        </div>
    </div>
</div>

{* Recursively render one design parameter for the Nexus-style Design tab. Its name and the texts of its options
   are translated in the context design/standard/explayouts_ui_api/parameters (the handlers give them in English). *}
{def $name = cond( is_set( $param_name ), $param_name, '' )}
{def $input_id = concat( 'design_edit_parameters_', $name|md5() )}
{def $view_type_attr = cond( is_set( $param.view_type ), $param.view_type, '' )}
{def $is_compound = cond( and( is_set( $param.type ), eq( $param.type, 'compound_checkbox' ) ), true(), false() )}
{* 'boolean' is a checkbox too (accordion, tabs ...); it drew a text input *}
{def $is_checkbox = cond( and( is_set( $param.type ), or( eq( $param.type, 'checkbox' ), eq( $param.type, 'boolean' ), eq( $param.type, 'compound_checkbox' ) ) ), true(), false() )}
{def $type = cond( is_set( $param.type ), $param.type, 'string' )}
{def $use_self = cond( and( is_set( $param.no_self ), $param.no_self ), false(), true() )}

{if eq( $type, 'select' )}
    <div class="row-input" {if $view_type_attr}data-view-type="{$view_type_attr|wash()}"{/if}>
        <label for="{$input_id}">{$param.name|i18n( 'design/standard/explayouts_ui_api/parameters' )|wash()}</label>
        {* No js-skip-on-change here: the design form has no submit button and is
           saved by the debounced auto-submit on change, which ignores elements
           carrying that class. It belongs on the view_type / collection-type
           master selects, which drive a field re-render, not on parameters. *}
        <select id="{$input_id}" name="parameters[{$name}]">
            {* A stored value that is none of the options (a free text from before the select) stays selected as an
               option of its own: otherwise the next auto-submit stored the first option over it. *}
            {def $saved_outside = and( is_set( $value ), $value|ne( '' ) )}
            {foreach $param.options as $opt_val => $opt_label}
                {if and( $saved_outside, eq( concat( $opt_val, '' ), concat( $value, '' ) ) )}{set $saved_outside = false()}{/if}
            {/foreach}
            {if $saved_outside}
                <option value="{$value|wash()}" selected="selected" class="saved-value">{'(saved) %value'|i18n( 'design/standard/explayouts_ui_api/form_block_parameter', '', hash( '%value', $value ) )|wash()}</option>
            {/if}
            {foreach $param.options as $opt_val => $opt_label}
                <option value="{$opt_val|wash()}" {if and( is_set( $value ), eq( concat( $opt_val, '' ), concat( $value, '' ) ) )}selected="selected"{/if}>{$opt_label|i18n( 'design/standard/explayouts_ui_api/parameters' )|wash()}</option>
            {/foreach}
            {undef $saved_outside}
        </select>
    </div>
{elseif eq( $type, 'integer' )}
    <div class="row-input" {if $view_type_attr}data-view-type="{$view_type_attr|wash()}"{/if}>
        <label for="{$input_id}">{$param.name|i18n( 'design/standard/explayouts_ui_api/parameters' )|wash()}</label>
        <input type="number" id="{$input_id}" name="parameters[{$name}]" value="{if is_set( $value )}{$value|wash()}{/if}"{if is_set( $param.min )} min="{$param.min|wash()}"{/if}{if is_set( $param.max )} max="{$param.max|wash()}"{/if} />
    </div>
{elseif $is_checkbox}
    {* row-input: the view-type switch of the editor hides .closest( '.row-input' ) of an element with data-view-type,
       else its parent element - which is the whole form here; row-input-group keeps the spacing of the inner .checkbox *}
    <div class="row-input row-input-group"{if $view_type_attr} data-view-type="{$view_type_attr|wash()}"{/if}{if $is_compound} data-compound-checkbox="true"{if and( is_set( $param.reverse ), $param.reverse )} data-compound-reverse="true"{/if}{/if}>
        <div class="checkbox row-input">
            {if $is_compound}
                {if $use_self}
                    <input type="hidden" name="parameters[{$name}][_self]" value="0" />
                    <input type="checkbox" id="{$input_id}__self" name="parameters[{$name}][_self]" value="1" {if and( is_set( $value ), $value )}checked="checked"{/if} />
                    <label for="{$input_id}__self">{$param.name|i18n( 'design/standard/explayouts_ui_api/parameters' )|wash()}</label>
                {else}
                    <input type="hidden" name="parameters[{$name}]" value="0" />
                    <input type="checkbox" id="{$input_id}" name="parameters[{$name}]" value="1" {if and( is_set( $value ), $value )}checked="checked"{/if} />
                    <label for="{$input_id}">{$param.name|i18n( 'design/standard/explayouts_ui_api/parameters' )|wash()}</label>
                {/if}
            {else}
                <input type="hidden" name="parameters[{$name}]" value="0" />
                <input type="checkbox" id="{$input_id}" name="parameters[{$name}]" value="1" {if and( is_set( $value ), $value )}checked="checked"{/if} />
                <label for="{$input_id}">{$param.name|i18n( 'design/standard/explayouts_ui_api/parameters' )|wash()}</label>
            {/if}
            {if and( $is_compound, is_set( $param.children ) )}
                <div class="children">
                    {foreach $param.children as $child_name => $child}
                        {def $child_value = cond( is_set( $parameter_values[$child_name] ), $parameter_values[$child_name], '' )}
                        {include uri='design:explayouts_ui_api/form_block_parameter.tpl' param_name=$child_name param=$child value=$child_value parameter_values=$parameter_values}
                        {undef $child_value}
                    {/foreach}
                </div>
            {/if}
        </div>
    </div>
{elseif eq( $type, 'browse' )}
    {def $item_type = cond( eq( $name, 'parent_location_id' ), 'exp_location', 'exp_content' )
         $selected_node = false()
         $selected_object = false()
         $cms_node_id = 0
         $selected_name = 'Select item'|i18n( 'design/standard/explayouts_ui_api/form_block_parameter' )
         $cms_url = ''
         $is_empty = true()}
    {if and( is_set( $value ), $value|ne('') )}
        {if eq( $item_type, 'exp_location' )}
            {set $selected_node = fetch( 'content', 'node', hash( 'node_id', $value ) )}
            {if $selected_node}
                {set $selected_name = $selected_node.name|wash()
                     $cms_node_id = $selected_node.node_id
                     $cms_url = concat( '/content/view/full/', $cms_node_id )
                     $is_empty = false()}
            {/if}
        {else}
            {set $selected_object = fetch( 'content', 'object', hash( 'object_id', $value ) )}
            {* Component blocks store a Nexus content id, and the imported
               objects carry remote_id 'media-o-<nexus_id + 776>'. Fall back
               through the same chain as the component_content operator, or the
               picker shows "Select item" for a block that does have one. *}
            {if not( $selected_object )}
                {set $selected_object = fetch( 'content', 'object', hash( 'remote_id', concat( 'media-o-', $value|sum( 776 ) ) ) )}
            {/if}
            {if not( $selected_object )}
                {set $selected_object = fetch( 'content', 'object', hash( 'remote_id', concat( 'media-o-', $value ) ) )}
            {/if}
            {if not( $selected_object )}
                {set $selected_object = fetch( 'content', 'object', hash( 'object_id', $value|sum( 776 ) ) )}
            {/if}
            {if $selected_object}
                {set $selected_name = $selected_object.name|wash()
                     $cms_node_id = $selected_object.main_node_id
                     $cms_url = concat( '/content/view/full/', $cms_node_id )
                     $is_empty = false()}
            {/if}
        {/if}
    {/if}
    <div class="row-input" {if $view_type_attr}data-view-type="{$view_type_attr|wash()}"{/if}>
        <label for="{$input_id}">{$param.name|i18n( 'design/standard/explayouts_ui_api/parameters' )|wash()}</label>
        <div class="input-browse {if $is_empty}item-empty{/if} js-input-browse exp-input-browse" data-browser="true" data-input-id="{$input_id}">
            <a href="#" class="js-trigger" title="{'Browse content'|i18n( 'design/standard/explayouts_ui_api/form_block_parameter' )}">
                <span class="js-name" data-empty-note="{'Select item'|i18n( 'design/standard/explayouts_ui_api/form_block_parameter' )}">{$selected_name|wash()}</span>
                <i class="material-icons">folder_open</i>
            </a>
            <a href="#" class="js-clear" title="{'Clear selection'|i18n( 'design/standard/explayouts_ui_api/form_block_parameter' )}">
                <i class="material-icons">close</i>
            </a>
            <input type="hidden" class="js-item-type" value="{$item_type|wash()}" />
            <input type="hidden" class="js-value" id="{$input_id}" name="parameters[{$name}]" value="{if is_set( $value )}{$value|wash()}{/if}" />
        </div>
        {if $cms_url|ne('')}
            <a href="{$cms_url|ezurl('no')}" target="_blank" class="js-view-cms">{'View in CMS'|i18n( 'design/standard/explayouts_ui_api/form_block_parameter' )}</a>
        {/if}
    </div>
    {undef $item_type $selected_node $selected_object $cms_node_id $selected_name $cms_url $is_empty}
{elseif eq( $type, 'multiselect' )}
    <div class="row-input" {if $view_type_attr}data-view-type="{$view_type_attr|wash()}"{/if}>
        <label for="{$input_id}">{$param.name|i18n( 'design/standard/explayouts_ui_api/parameters' )|wash()}</label>
        <select id="{$input_id}" name="parameters[{$name}][]" multiple="multiple" size="10">
            {foreach $param.options as $opt_val => $opt_label}
                <option value="{$opt_val|wash()}" {if and( is_array( $value ), $value|contains( $opt_val ) )}selected="selected"{/if}>{$opt_label|i18n( 'design/standard/explayouts_ui_api/parameters' )|wash()}</option>
            {/foreach}
        </select>
    </div>
{elseif eq( $type, 'textarea' )}
    <div class="row-input" {if $view_type_attr}data-view-type="{$view_type_attr|wash()}"{/if}>
        <label for="{$input_id}">{$param.name|i18n( 'design/standard/explayouts_ui_api/parameters' )|wash()}</label>
        <textarea id="{$input_id}" name="parameters[{$name}]">{if is_set( $value )}{$value|wash()}{/if}</textarea>
    </div>
{else}
    <div class="row-input" {if $view_type_attr}data-view-type="{$view_type_attr|wash()}"{/if}>
        <label for="{$input_id}">{$param.name|i18n( 'design/standard/explayouts_ui_api/parameters' )|wash()}</label>
        <input type="text" id="{$input_id}" name="parameters[{$name}]" value="{if is_set( $value )}{$value|wash()}{/if}" />
    </div>
{/if}

{undef $input_id $view_type_attr $is_compound $is_checkbox $type $use_self}

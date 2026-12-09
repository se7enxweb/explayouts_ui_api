<?php
/**
 * Add-ons of the layout editor page (explayouts_ui_api/app): other extensions add a panel, a button or a tool to the
 * editor without changing it. An add-on is a class named in explayouts_ui_api.ini:
 *
 *   [App]
 *   AddOns[]=myExtensionEditorAddOn
 *
 * with a public static method editorAddOn(), asked once per page view, for the signed-in user of that page:
 *
 *   public static function editorAddOn()
 *   {
 *       if ( <not for this user, not configured, switched off> )
 *           return null;                                   // nothing of the add-on reaches the page
 *       return array(
 *           'name' => 'myext',                             // 1-40 of a-z 0-9 _ -
 *           'stylesheets' => array( 'stylesheets/myext-editor.css' ),   // design files (ezdesign), loaded after the editor's
 *           'javascripts' => array( 'javascript/myext-editor.js' ),     // design files, deferred, after the app bundle
 *           'data' => array( ... ),                        // JSON in <script type="application/json" id="explayouts-addon-myext">
 *       );
 *   }
 *
 * The page decides on the server whether an add-on is there, so an add-on that is switched off, not configured or not
 * allowed for the user loads no file and sends no request. An add-on that fails (a missing class, an exception, a
 * wrong answer) is left out and written to the debug log; the editor itself always loads. Files are design paths
 * only (no URL, no "..", .css and .js), so an add-on cannot load scripts from elsewhere through this list.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 */
class expLayoutsUIEditorAddOns
{
    /** The most add-ons one page loads */
    const MAX_ADD_ONS = 20;

    /**
     * The add-ons of the page.
     *
     * @param string[] $classes [App] AddOns[]
     * @return array stylesheets (design paths), javascripts (design paths), data (name => data), names (string[])
     */
    public static function collect( array $classes )
    {
        $out = array( 'stylesheets' => array(), 'javascripts' => array(), 'data' => array(), 'names' => array() );
        foreach ( array_slice( array_values( array_unique( array_map( 'strval', $classes ) ) ), 0, self::MAX_ADD_ONS ) as $class )
        {
            $class = trim( $class );
            if ( $class === '' )
                continue;
            if ( !preg_match( '/^[A-Za-z_][A-Za-z0-9_\\\\]*$/', $class ) || !class_exists( $class ) || !is_callable( array( $class, 'editorAddOn' ) ) )
            {
                eZDebug::writeError( "The editor add-on $class of [App] AddOns[] has no static method editorAddOn(); it is left out.", __METHOD__ );
                continue;
            }
            try
            {
                $addOn = call_user_func( array( $class, 'editorAddOn' ) );
            }
            catch ( Throwable $e )
            {
                eZDebug::writeError( "The editor add-on $class failed and is left out: " . $e->getMessage(), __METHOD__ );
                continue;
            }
            if ( $addOn === null || $addOn === false )
                continue;
            $checked = self::check( $addOn );
            if ( $checked === null )
            {
                eZDebug::writeError( "The editor add-on $class answered something other than its contract; it is left out.", __METHOD__ );
                continue;
            }
            if ( in_array( $checked['name'], $out['names'], true ) )
                continue;
            $out['names'][] = $checked['name'];
            $out['stylesheets'] = array_values( array_unique( array_merge( $out['stylesheets'], $checked['stylesheets'] ) ) );
            $out['javascripts'] = array_values( array_unique( array_merge( $out['javascripts'], $checked['javascripts'] ) ) );
            if ( $checked['data'] !== null )
                $out['data'][$checked['name']] = $checked['data'];
        }
        return $out;
    }

    /**
     * An add-on's answer, checked.
     *
     * @param mixed $addOn
     * @return array|null name, stylesheets, javascripts, data; null when it is not what the contract says
     */
    public static function check( $addOn )
    {
        if ( !is_array( $addOn ) || !isset( $addOn['name'] ) || !is_string( $addOn['name'] ) || !preg_match( '/^[a-z0-9_-]{1,40}$/', $addOn['name'] ) )
            return null;
        $files = array();
        foreach ( array( 'stylesheets' => 'css', 'javascripts' => 'js' ) as $key => $extension )
        {
            $files[$key] = array();
            $list = isset( $addOn[$key] ) ? $addOn[$key] : array();
            if ( !is_array( $list ) )
                return null;
            foreach ( $list as $path )
            {
                if ( !self::isDesignPath( $path, $extension ) )
                    return null;
                $files[$key][] = $path;
            }
        }
        $data = isset( $addOn['data'] ) ? $addOn['data'] : null;
        if ( $data !== null && ( !is_array( $data ) || json_encode( $data ) === false ) )
            return null;
        return array( 'name' => $addOn['name'], 'stylesheets' => $files['stylesheets'], 'javascripts' => $files['javascripts'], 'data' => $data );
    }

    /**
     * Whether $path is a design file of the kind: "stylesheets/..." or "javascript/...", no URL, no "..".
     */
    public static function isDesignPath( $path, $extension )
    {
        if ( !is_string( $path ) || strlen( $path ) > 200 )
            return false;
        $folder = $extension === 'css' ? 'stylesheets' : 'javascript';
        if ( !preg_match( '~^' . $folder . '/[A-Za-z0-9_\-]+(?:/[A-Za-z0-9_\-]+)*(?:\.[A-Za-z0-9_\-]+)*\.' . $extension . '$~', $path ) )
            return false;
        return strpos( $path, '..' ) === false;
    }
}

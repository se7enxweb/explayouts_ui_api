<?php
/**
 * 1.3.45: the add-ons of the layout editor page ([App] AddOns[], expLayoutsUIEditorAddOns). An add-on decides on the
 * server whether it is on the page; one that answers null loads nothing, one that fails or breaks the contract is left
 * out and the editor still loads; files are design paths only; the page prints the data blocks through the escape
 * chain and loads the scripts deferred after the app bundle.
 *
 * @license GPL-2.0-or-later
 */
use PHPUnit\Framework\TestCase;

class EditorAddOnsTestOn
{
    public static function editorAddOn()
    {
        return array( 'name' => 'demo', 'stylesheets' => array( 'stylesheets/demo-editor.css' ),
                      'javascripts' => array( 'javascript/demo/editor.js' ), 'data' => array( 'texts' => array( 'title' => 'A </script> title' ) ) );
    }
}
class EditorAddOnsTestOff
{
    public static function editorAddOn() { return null; }
}
class EditorAddOnsTestFails
{
    public static function editorAddOn() { throw new RuntimeException( 'not configured' ); }
}
class EditorAddOnsTestUrl
{
    public static function editorAddOn() { return array( 'name' => 'evil', 'javascripts' => array( 'https://example.com/x.js' ) ); }
}
class EditorAddOnsTestNoMethod
{
}

class EditorAddOnsTest extends TestCase
{
    public function testAnAddOnThatIsOnAddsItsFilesAndData()
    {
        $out = expLayoutsUIEditorAddOns::collect( array( 'EditorAddOnsTestOn' ) );
        $this->assertSame( array( 'stylesheets/demo-editor.css' ), $out['stylesheets'] );
        $this->assertSame( array( 'javascript/demo/editor.js' ), $out['javascripts'] );
        $this->assertSame( array( 'demo' ), $out['names'] );
        $this->assertSame( 'A </script> title', $out['data']['demo']['texts']['title'] );
    }

    public function testOffFailingBrokenAndMissingAddOnsAreLeftOut()
    {
        $out = expLayoutsUIEditorAddOns::collect( array( 'EditorAddOnsTestOff', 'EditorAddOnsTestFails', 'EditorAddOnsTestUrl',
                                                         'EditorAddOnsTestNoMethod', 'NoSuchClassAnywhere', 'Bad Name;', '' ) );
        $this->assertSame( array( 'stylesheets' => array(), 'javascripts' => array(), 'data' => array(), 'names' => array() ), $out );
        // and the ones that work still come through next to them
        $out = expLayoutsUIEditorAddOns::collect( array( 'EditorAddOnsTestFails', 'EditorAddOnsTestOn', 'EditorAddOnsTestOn' ) );
        $this->assertSame( array( 'demo' ), $out['names'] );
        $this->assertCount( 1, $out['javascripts'] );
    }

    public function testOnlyDesignPaths()
    {
        foreach ( array( 'javascript/a.js', 'javascript/sub/a-b_c.min.js' ) as $ok )
            $this->assertTrue( expLayoutsUIEditorAddOns::isDesignPath( $ok, 'js' ), $ok );
        foreach ( array( '/javascript/a.js', 'javascript/../a.js', 'javascript/a.css', 'stylesheets/a.js', 'https://x/a.js',
                         '//x/a.js', 'javascript/a.js?x=1', 'javascript/', 'javascript/a b.js', array( 'javascript/a.js' ) ) as $bad )
            $this->assertFalse( expLayoutsUIEditorAddOns::isDesignPath( $bad, 'js' ), json_encode( $bad ) );
        $this->assertTrue( expLayoutsUIEditorAddOns::isDesignPath( 'stylesheets/a.css', 'css' ) );
        $this->assertNull( expLayoutsUIEditorAddOns::check( array( 'name' => 'Bad Name' ) ) );
        $this->assertNull( expLayoutsUIEditorAddOns::check( array( 'name' => 'x', 'data' => 'text' ) ) );
        $this->assertNull( expLayoutsUIEditorAddOns::check( array( 'name' => 'x', 'stylesheets' => 'stylesheets/a.css' ) ) );
    }

    public function testThePagePrintsTheAddOns()
    {
        $app = file_get_contents( dirname( __DIR__ ) . '/design/standard/templates/explayouts_ui_api/app.tpl' );
        $chain = "|explode( '<' )|implode( '\\u003c' )|explode( '>' )|implode( '\\u003e' )}</script>";
        $this->assertStringContainsString( '<script type="application/json" id="explayouts-addon-{$addon_name|wash()}">{json_encode( $addon_values )' . $chain, $app );
        $this->assertStringContainsString( '<script src="{$addon_javascript|ezdesign(\'no\')}" defer></script>', $app );
        $this->assertStringContainsString( '<link rel="stylesheet" href="{$addon_stylesheet|ezdesign(\'no\')}">', $app );
        $this->assertGreaterThan( strpos( $app, "'javascript/netgen-layouts.js'|ezdesign('no')" ), strpos( $app, '$addon_javascript|ezdesign' ) );
        $this->assertGreaterThan( strpos( $app, "'stylesheets/explayouts-editor.css'|ezdesign('no')" ), strpos( $app, '$addon_stylesheet|ezdesign' ) );
        $view = file_get_contents( dirname( __DIR__ ) . '/classes/runnable/views/explayouts_ui_api/app.php' );
        $this->assertStringContainsString( "expLayoutsUIEditorAddOns::collect( \$ini->hasVariable( 'App', 'AddOns' )", $view );
        // 1.3.46: a process whose class map predates the class (a Velocity worker) loads its file, or goes without add-ons
        $this->assertStringContainsString( "if ( !class_exists( 'expLayoutsUIEditorAddOns' ) && is_file( dirname( __DIR__, 3 ) . '/explayoutsuieditoraddons.php' ) )", $view );
        $this->assertFileExists( dirname( __DIR__ ) . '/classes/runnable/views/explayouts_ui_api/' . '../../../explayoutsuieditoraddons.php' );
        $this->assertStringContainsString( "if ( class_exists( 'expLayoutsUIEditorAddOns', false ) )", $view );
    }
}

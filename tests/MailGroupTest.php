<?php
/**
 * The layout group mail in the editor API (an explayouts with the mail group: Group=mail layout types, [MailBlockSettings]):
 * lists one group at a time with site as the default, the block types and layout types of the layout the editor
 * opens, view types limited for mail, blocks refused where they are not offered, rules of mail layouts marked as not
 * applied, and the group carried by the editor's page. Also: with an explayouts that knows no mail group nothing is
 * offered for mail and the site lists stay as they were.
 *
 * The explayouts classes are stand-ins: expLayoutsLayoutType and expLayoutsLayout from tests/bootstrap.php,
 * expLayoutsBlockHandlerFactory declared per test (with or without the mail methods).
 *
 * @license GPL-2.0-or-later
 */
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Opens the protected helpers of the dispatcher to the test. */
class expLayoutsUIApplicationApiMailProbe extends expLayoutsUIApplicationApi
{
    public static function group() { return self::requestedGroup(); }
    public static function editor() { return self::editorGroup(); }
    public static function inGroup( $layout, $group ) { return self::layoutInGroup( $layout, $group ); }
    public static function ruleIn( $rule, $group ) { return self::ruleInGroup( $rule, $group ); }
    public static function types() { return json_decode( self::layoutTypes()['content'], true ); }
    public static function blocks() { return json_decode( self::blockTypes()['content'], true ); }
}

/** A rule of the stand-ins' kind with targets and conditions. */
class MailGroupTestRule
{
    public $attributes;
    public function __construct( array $attributes ) { $this->attributes = $attributes; }
    public function attribute( $name ) { return isset( $this->attributes[$name] ) ? $this->attributes[$name] : null; }
    public function targets() { return array(); }
    public function conditions() { return array(); }
}

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
class MailGroupTest extends TestCase
{
    /** The block definitions of the stand-in factory: identifier => group, view types, mail view types (null: none) */
    const BLOCKS = array(
        'text' => array( 'site', array( 'default' ), array( 'default' ) ),
        'list' => array( 'site', array( 'list', 'grid', 'cards' ), array( 'list', 'grid' ) ),
        'carousel' => array( 'site', array( 'default' ), null ),
        'admin_logo' => array( 'admin', array( 'default' ), null ),
        'newsletter_articles' => array( 'mail', array( 'list' ), array( 'list' ) ),
    );

    protected function setUp(): void
    {
        $_GET = array();
        $_POST = array();
        // the names of the block types as configured and the icon addresses as they are, also where an
        // installation's autoloader would find the kernel's ezpI18n and eZURI
        spl_autoload_register( function ( $class ) {
            if ( $class === 'ezpI18n' )
                eval( 'class ezpI18n { public static function tr( $context, $source ) { return $source; } }' );
            if ( $class === 'eZURI' )
                eval( 'class eZURI { public static function transformURI( &$href, $ignoreIndexDir = false, $serverURL = null, $htmlEscape = true ) { return true; } }' );
        }, true, true );
        $name = method_exists( $this, 'name' ) ? $this->name() : $this->getName();
        self::declareFactory( $name !== 'testAnOlderExplayoutsOffersNothingForMailAndKeepsTheSiteList' );

        foreach ( array( 'expLayoutsLayout', 'expLayoutsLayoutType' ) as $standIn )
            $standIn::reset();
        // layouts 1 (site) and 2 (mail); a type named mail_* is a mail type
        expLayoutsLayout::$returns['fetch'] = function ( $id ) {
            $types = array( 1 => '1_column', 2 => 'mail_1_column' );
            return isset( $types[(int)$id] ) ? new expLayoutsLayout( array( 'id' => (int)$id, 'layout_type' => $types[(int)$id], 'status' => 1 ) ) : false;
        };
        expLayoutsLayoutType::$returns['getGroup'] = function ( $type ) { return strpos( (string)$type, 'mail_' ) === 0 ? 'mail' : 'site'; };
        expLayoutsLayoutType::$returns['getAvailableTypes'] = function ( $group = 'site' ) {
            $all = array( '1_column' => 'site', 'mail_1_column' => 'mail', 'admin_page' => 'admin' );
            $list = array();
            foreach ( $all as $identifier => $typeGroup )
                if ( $group === false || $typeGroup === $group )
                    $list[] = array( 'identifier' => $identifier, 'name' => $identifier, 'group' => $typeGroup );
            return $list;
        };
        expLayoutsLayoutType::$returns['getTypeInfo'] = function ( $identifier ) {
            return array( 'identifier' => $identifier, 'name' => $identifier, 'zones' => array( 'main' ),
                          'group' => strpos( $identifier, 'mail_' ) === 0 ? 'mail' : 'site' );
        };
    }

    protected function tearDown(): void
    {
        $_GET = array();
    }

    /**
     * The block handler factory of explayouts: with the mail methods ($mail), or as before. The mail
     * methods answer from BLOCKS as explayouts' own do from the settings.
     */
    protected static function declareFactory( $mail )
    {
        $code = 'class expLayoutsBlockHandlerFactory {
            public static function blocks() { return MailGroupTest::BLOCKS; }
            public static function getAvailableBlocks() { return array( "text", "list", "carousel", "newsletter_articles" ); }
            public static function getBlockInfo( $id ) { $b = self::blocks(); return isset( $b[$id] ) ? array( "identifier" => $id, "name" => $id, "view_types" => $b[$id][1], "view_type_names" => array(), "category" => "basic", "is_container" => false ) : false; }
            public static function get( $id ) { return false; }
            public static function settings() { return new MailGroupTestIni(); }';
        if ( $mail )
            $code .= '
            public static function blockGroup( $id ) { $b = self::blocks(); return isset( $b[$id] ) ? $b[$id][0] : "site"; }
            public static function getMailBlocks() { $r = array(); foreach ( self::blocks() as $id => $b ) if ( $b[2] !== null && $b[0] !== "admin" ) $r[] = $id; return $r; }
            public static function mailTemplates( $id ) { return in_array( $id, self::getMailBlocks(), true ) ? array( "html" => "design:m/$id.tpl", "text" => "design:t/$id.tpl" ) : false; }
            public static function mailViewTypes( $id ) { $b = self::blocks(); return self::mailTemplates( $id ) ? $b[$id][2] : array(); }
            public static function blocksForGroup( $group ) {
                if ( $group === "mail" ) return self::getMailBlocks();
                $r = array();
                foreach ( self::getAvailableBlocks() as $id ) { $g = self::blockGroup( $id ); if ( $g === "mail" || ( $group !== "admin" && $g === "admin" ) ) continue; $r[] = $id; }
                return $r;
            }
            public static function allowedInGroup( $id, $group ) { return $group === "mail" ? self::mailTemplates( $id ) !== false : self::blockGroup( $id ) !== "mail"; }';
        eval( $code . ' }' );
        if ( !class_exists( 'MailGroupTestIni', false ) )
            eval( 'class MailGroupTestIni {
                public function hasVariable( $group, $name ) { return $this->variable( $group, $name ) !== false; }
                public function variable( $group, $name ) {
                    $b = MailGroupTest::BLOCKS; $id = substr( $group, strlen( "BlockDefinition_" ) );
                    return $name === "Group" && isset( $b[$id] ) && $b[$id][0] !== "site" ? $b[$id][0] : false;
                }
            }' );
    }

    protected static function ids( array $list, $key = 'identifier' )
    {
        return array_map( function ( $entry ) use ( $key ) { return $entry[$key]; }, $list );
    }

    public function testSiteIsTheDefaultGroupAndMailIsAccepted()
    {
        $this->assertSame( 'site', expLayoutsUIApplicationApiMailProbe::group() );
        $_GET['group'] = 'mail';
        $this->assertSame( 'mail', expLayoutsUIApplicationApiMailProbe::group() );
        $_GET['group'] = 'mail<script>';
        $this->assertSame( 'site', expLayoutsUIApplicationApiMailProbe::group(), 'an unknown group is site' );
    }

    public function testSiteListUnchangedAndMailList()
    {
        $site = expLayoutsLayout::fetch( 1 );
        $mail = expLayoutsLayout::fetch( 2 );
        $this->assertTrue( expLayoutsUIApplicationApiMailProbe::inGroup( $site, 'site' ) );
        $this->assertFalse( expLayoutsUIApplicationApiMailProbe::inGroup( $mail, 'site' ), 'no mail layout in the site list' );
        $this->assertTrue( expLayoutsUIApplicationApiMailProbe::inGroup( $mail, 'mail' ) );
        $this->assertFalse( expLayoutsUIApplicationApiMailProbe::inGroup( $site, 'mail' ), 'no site layout in the mail list' );
        $this->assertSame( array( '1_column' ), self::ids( expLayoutsUIApplicationApiMailProbe::types()['values'] ), 'the site types by default' );
        $_GET['group'] = 'mail';
        $this->assertSame( array( 'mail_1_column' ), self::ids( expLayoutsUIApplicationApiMailProbe::types()['values'] ), 'only mail types for mail' );
    }

    public function testTheLayoutTheEditorOpensDecidesForMail()
    {
        $_GET['layout'] = '2';
        $this->assertSame( 'mail', expLayoutsUIApplicationApiMailProbe::editor() );
        $this->assertSame( array( 'mail_1_column' ), self::ids( expLayoutsUIApplicationApiMailProbe::types()['values'] ) );
        $_GET['group'] = 'site';
        $this->assertSame( 'mail', expLayoutsUIApplicationApiMailProbe::editor(), 'a mail layout gets the mail lists whatever the page says' );
        $_GET = array( 'layout' => '1' );
        $this->assertSame( 'site', expLayoutsUIApplicationApiMailProbe::editor() );
        $_GET = array( 'layout' => '99' );
        $this->assertSame( 'site', expLayoutsUIApplicationApiMailProbe::editor(), 'an unknown layout changes nothing' );
    }

    public function testMailOnlyBlockAndAdminBlockAreNotInTheSiteBlockList()
    {
        $_GET['layout'] = '1';
        $ids = self::ids( expLayoutsUIApplicationApiMailProbe::blocks()['block_types'] );
        $this->assertSame( array( 'text', 'list', 'carousel' ), $ids );
    }

    public function testTheMailBlockListHasTheMailBlocksOnly()
    {
        $_GET['layout'] = '2';
        $ids = self::ids( expLayoutsUIApplicationApiMailProbe::blocks()['block_types'] );
        $this->assertSame( array( 'text', 'list', 'newsletter_articles' ), $ids );
        $this->assertNotContains( 'carousel', $ids, 'a block without mail rendering is not offered' );
        $this->assertNotContains( 'admin_logo', $ids );
    }

    public function testViewTypesForMail()
    {
        $this->assertSame( array( 'list', 'grid' ), expLayoutsUIApplicationApi::viewTypesInLayout( 'list', array( 'list', 'grid', 'cards' ), 2 ) );
        $this->assertSame( array( 'list', 'grid', 'cards' ), expLayoutsUIApplicationApi::viewTypesInLayout( 'list', array( 'list', 'grid', 'cards' ), 1 ) );
        $this->assertSame( array( 'list', 'grid', 'cards' ), expLayoutsUIApplicationApi::viewTypesInLayout( 'list', array( 'list', 'grid', 'cards' ), 0 ) );
        if ( !class_exists( 'expLayoutsStandardDesignParameters', false ) )
            eval( 'class expLayoutsStandardDesignParameters { public static function get() { return array(); } }' );
        expLayoutsBlockParameter::reset();
        expLayoutsBlockParameter::$returns['fetchByBlock'] = array();
        $block = new expLayoutsBlock( array( 'id' => 9, 'layout_id' => 2, 'definition_identifier' => 'list', 'view_type' => 'list' ) );
        $this->assertSame( array( 'list', 'grid' ), expLayoutsUIApplicationApi::blockFormParameters( $block, 'design' )['view_types'],
            'the Design tab of a block in a mail layout' );
    }

    public function testABlockIsRefusedWhereItIsNotOffered()
    {
        $mail = expLayoutsLayout::fetch( 2 );
        $site = expLayoutsLayout::fetch( 1 );
        $this->assertNull( expLayoutsUIApplicationApi::blockRefusal( 'text', $mail ) );
        $this->assertNull( expLayoutsUIApplicationApi::blockRefusal( 'carousel', $site ) );
        $refused = expLayoutsUIApplicationApi::blockRefusal( 'carousel', $mail );
        $this->assertIsArray( $refused, 'the carousel in a mail layout' );
        $this->assertStringContainsString( 'not offered', json_decode( $refused['content'], true )['error'] );
        $this->assertIsArray( expLayoutsUIApplicationApi::blockRefusal( 'newsletter_articles', $site ), 'a mail-only block in a site layout' );
        $source = file_get_contents( dirname( __DIR__ ) . '/classes/explayoutsuiapplicationapi.php' );
        $this->assertSame( 2, substr_count( $source, '$refusal = self::blockRefusal( $definitionIdentifier, $layout )' ), 'both ways of adding a block ask' );
    }

    public function testARuleOfAMailLayoutIsMarkedAndListedWithTheSiteRules()
    {
        $toMail = new MailGroupTestRule( array( 'id' => 5, 'layout_id' => 2, 'priority' => 1, 'enabled' => 1 ) );
        $toSite = new MailGroupTestRule( array( 'id' => 6, 'layout_id' => 1, 'priority' => 1, 'enabled' => 1 ) );
        $this->assertFalse( expLayoutsUIApplicationApi::ruleToArray( $toMail )['applicable'] );
        $this->assertTrue( expLayoutsUIApplicationApi::ruleToArray( $toSite )['applicable'] );
        $this->assertTrue( expLayoutsUIApplicationApiMailProbe::ruleIn( $toMail, 'site' ), 'shown in the site rule list, so it can be found' );
        $rules = file_get_contents( dirname( __DIR__ ) . '/design/standard/templates/explayouts_ui_api/rules.tpl' );
        $this->assertStringContainsString( '{if $rule.applicable|not}', $rules );
    }

    public function testTheReturnAddressIsAPathOfThisSiteOnly()
    {
        $this->assertSame( '/newsletter/edition/12', expLayoutsUIApplicationApi::safeReturnTo( '/newsletter/edition/12' ) );
        foreach ( array( 'https://evil.example', '//evil.example', 'javascript:alert(1)', '/\\evil', "/a\nb" ) as $foreign )
            $this->assertSame( '', expLayoutsUIApplicationApi::safeReturnTo( $foreign ), json_encode( $foreign ) );
    }

    public function testTheEditorPageCarriesItsGroup()
    {
        $this->assertSame( '', expLayoutsUIApplicationApi::pageGroup( array() ) );
        $this->assertSame( 'mail', expLayoutsUIApplicationApi::pageGroup( array( 'group' => 'mail' ) ) );
        $this->assertSame( '', expLayoutsUIApplicationApi::pageGroup( array( 'group' => '"><x' ) ) );
        $this->assertSame( '', expLayoutsUIApplicationApi::pageGroup( array( 'group' => array( 'mail' ) ) ) );
        $root = dirname( __DIR__ );
        $view = file_get_contents( $root . '/classes/runnable/views/explayouts_ui_api/app.php' );
        $this->assertStringContainsString( "setVariable( 'editor_group', \\expLayoutsUIApplicationApi::pageGroup( \$_GET ) )", $view );
        $this->assertStringContainsString( "getAvailableTypes( \\expLayoutsUIApplicationApi::pageGroup( \$_GET ) ?: 'site' )", $view );
        $this->assertStringContainsString( "'group', \$editor_group", file_get_contents( $root . '/design/standard/templates/explayouts_ui_api/app.tpl' ) );
        $this->assertStringContainsString( 'explayoutsGroupUrl(', file_get_contents( $root . '/design/standard/javascript/explayouts-app.js' ) );
    }

    public function testAnOlderExplayoutsOffersNothingForMailAndKeepsTheSiteList()
    {
        $_GET['layout'] = '2';
        $this->assertSame( array(), expLayoutsUIApplicationApiMailProbe::blocks()['block_types'], 'no mail block without the mail settings' );
        $_GET['layout'] = '1';
        $this->assertSame( array( 'text', 'list', 'carousel' ), self::ids( expLayoutsUIApplicationApiMailProbe::blocks()['block_types'] ),
            'the site list skips the blocks of other groups by their Group= as before' );
        $this->assertNull( expLayoutsUIApplicationApi::blockRefusal( 'carousel', expLayoutsLayout::fetch( 2 ) ), 'nothing is refused' );
        $this->assertSame( array( 'list', 'grid', 'cards' ), expLayoutsUIApplicationApi::viewTypesInLayout( 'list', array( 'list', 'grid', 'cards' ), 2 ) );
    }
}

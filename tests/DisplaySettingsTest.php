<?php
/**
 * The display settings of blocks and items in the editor (expLayoutsUIDisplaySettings): what a form shows, what is
 * saved, what is refused, and that a page leaves the cache only by an explicit choice.
 *
 * @license GPL-2.0-or-later
 */
use PHPUnit\Framework\TestCase;

/** In processes of its own: it stands in for the settings, which no other test has. */
#[PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
class DisplaySettingsTest extends TestCase
{
    private string $timeZone = 'UTC';

    protected function setUp(): void
    {
        if ( !is_file( dirname( __DIR__, 2 ) . '/explayouts/classes/explayoutsextrafields.php' ) )
            $this->markTestSkipped( 'explayouts with display settings is not installed beside this extension' );
        require_once dirname( __DIR__, 2 ) . '/explayouts/classes/explayoutsextrafields.php';
        if ( !class_exists( 'eZINI', false ) )
            eval( 'class eZINI { static function instance() { return new self(); } function hasVariable( $group, $name ) { return false; } }' );
        if ( !class_exists( 'eZPersistentObject', false ) )
            eval( 'class eZPersistentObject { static function fetchObjectList() { return array(); } static function fetchObject() { return null; } static function removeObject() {} }' );
        $this->timeZone = date_default_timezone_get();
        date_default_timezone_set( 'Europe/Berlin' );
        foreach ( array( 'expLayoutsBlock', 'expLayoutsBlockParameter', 'expLayoutsCollection', 'expLayoutsCollectionItem' ) as $class )
            $class::reset();
        expLayoutsBlock::$extraColumns = true;
        expLayoutsBlockParameter::$returns = array( 'definition' => array(), 'fetchByBlock' => array(), 'set' => true );
        expLayoutsCollection::$returns = array( 'definition' => array(), 'fetchByBlock' => null, 'fetch' => null );
        expLayoutsCollectionItem::$returns = array( 'definition' => array(), 'fetchByCollection' => array() );
        eZDB::$statements = array();
    }

    protected function tearDown(): void
    {
        expLayoutsBlock::$extraColumns = false;
        date_default_timezone_set( $this->timeZone );
    }

    private static function block( array $config = array() ): expLayoutsBlock
    {
        return new expLayoutsBlock( array( 'id' => 7, 'config' => $config ? json_encode( $config ) : '{}', 'always_available' => 1, 'translatable' => 1 ) );
    }

    private static function config( $row ): array
    {
        return json_decode( $row->attribute( 'config' ), true );
    }

    public function testWithoutTheColumnsTheEditorOffersNothing(): void
    {
        expLayoutsBlock::$extraColumns = false;
        $this->assertFalse( expLayoutsUIDisplaySettings::isAvailable() );
    }

    public function testAFormSentUnchangedChangesNothing(): void
    {
        foreach ( array(
            array(),
            array( 'visibility' => array( 'visibility_status' => 'hidden', 'visible_from' => null, 'visible_to' => null ) ),
            array( 'visibility' => array( 'visibility_status' => 'scheduled', 'visible_from' => array( 'datetime' => '2027-01-01 08:00:30.000000', 'timezone' => 'America/New_York' ), 'visible_to' => null ),
                   'http_cache' => array( 'use_http_cache' => true, 'shared_max_age' => 300 ), 'other' => array( 'kept' => 1 ) ),
            array( 'http_cache' => array( 'use_http_cache' => false, 'shared_max_age' => null ) ),
        ) as $config )
        {
            $block = self::block( $config );
            $form = expLayoutsUIDisplaySettings::blockForm( $block );
            $this->assertSame( '', expLayoutsUIDisplaySettings::saveBlock( $block, $form ) );
            $this->assertEquals( $config, self::config( $block ) );
        }
    }

    public function testATimeIsThatOfTheServer(): void
    {
        $block = self::block();
        $sent = array( 'visibility' => 'scheduled', 'visible_from' => '2027-07-01T08:00', 'visible_to' => '' );
        $this->assertSame( '', expLayoutsUIDisplaySettings::saveBlock( $block, $sent ) );
        $this->assertSame( array( 'datetime' => '2027-07-01 08:00:00.000000', 'timezone' => 'Europe/Berlin' ), self::config( $block )['visibility']['visible_from'] );
        $this->assertNull( self::config( $block )['visibility']['visible_to'] );
        $form = expLayoutsUIDisplaySettings::blockForm( $block );
        $this->assertSame( array( 'scheduled', '2027-07-01T08:00', '', 'Europe/Berlin' ), array( $form['visibility'], $form['visible_from'], $form['visible_to'], $form['time_zone'] ) );
    }

    public function testWhatIsWrongIsRefusedAndNothingIsSaved(): void
    {
        foreach ( array(
            array( 'visibility' => 'gone' ),
            array( 'visibility' => array( 'hidden' ) ),
            array( 'visibility' => 'scheduled', 'visible_from' => '2027-02-30T08:00' ),
            array( 'visibility' => 'scheduled', 'visible_from' => array( 'x' ) ),
            array( 'visibility' => 'scheduled', 'visible_from' => '2027-02-02T08:00', 'visible_to' => '2027-02-01T08:00' ),
            array( 'cache' => 'never' ),
            array( 'cache' => 'lifetime', 'lifetime' => '-5' ),
            array( 'cache' => 'lifetime', 'lifetime' => '1e3' ),
        ) as $sent )
        {
            $block = self::block();
            $this->assertNotSame( '', expLayoutsUIDisplaySettings::saveBlock( $block, $sent ), json_encode( $sent ) );
            $this->assertSame( array( '{}', 0 ), array( $block->attribute( 'config' ), $block->stored ) );
        }
    }

    public function testOnlyTheChoiceOffSwitchesThePageCacheOff(): void
    {
        foreach ( array(
            array( array( 'cache' => 'off' ), false, null ),
            array( array( 'cache' => 'lifetime', 'lifetime' => '' ), true, 60 ),
            array( array( 'cache' => 'lifetime', 'lifetime' => '0' ), true, 60 ),
            array( array( 'cache' => 'lifetime', 'lifetime' => '600' ), true, 600 ),
        ) as list( $sent, $use, $lifetime ) )
        {
            $block = self::block();
            $this->assertSame( '', expLayoutsUIDisplaySettings::saveBlock( $block, $sent ) );
            $this->assertSame( array( 'use_http_cache' => $use, 'shared_max_age' => $lifetime ), self::config( $block )['http_cache'] );
        }
        $block = self::block( array( 'http_cache' => array( 'use_http_cache' => false, 'shared_max_age' => null ) ) );
        expLayoutsUIDisplaySettings::saveBlock( $block, array( 'visibility' => 'visible' ) );
        $this->assertFalse( self::config( $block )['http_cache']['use_http_cache'], 'what is not sent stays' );
        expLayoutsUIDisplaySettings::saveBlock( $block, array( 'cache' => 'default' ) );
        $this->assertSame( array(), self::config( $block ) );
    }

    public function testAnItemTakesAViewTypeOfItsBlock(): void
    {
        $item = new expLayoutsCollectionItem( array( 'id' => 4, 'collection_id' => 3, 'view_type' => 'removed_one', 'config' => '{}' ) );
        $types = array( 'standard' => 'Standard', 'overlay' => 'Overlay' );
        $this->assertSame( '', expLayoutsUIDisplaySettings::saveItem( $item, array( 'view_type' => 'removed_one', 'visibility' => 'hidden' ), $types ), 'the one it has already' );
        $this->assertSame( 'hidden', self::config( $item )['visibility']['visibility_status'] );
        $this->assertNotSame( '', expLayoutsUIDisplaySettings::saveItem( $item, array( 'view_type' => 'other' ), $types ) );
        $this->assertSame( 'removed_one', $item->attribute( 'view_type' ) );
        foreach ( array( 'overlay', '' ) as $type )
        {
            $this->assertSame( '', expLayoutsUIDisplaySettings::saveItem( $item, array( 'view_type' => $type ), $types ) );
            $this->assertSame( $type, $item->attribute( 'view_type' ) );
        }
    }

    /** The forms are in the design's own classes and say what the page cache option does to the whole page. */
    public function testTheFormsHaveNoInlineStylesAndNameTheConsequence(): void
    {
        $dir = dirname( __DIR__ ) . '/design/standard/templates/explayouts_ui_api/';
        foreach ( array( 'form_visibility', 'form_block_display', 'form_item_display', 'form_layout_edit' ) as $name )
        {
            $files = glob( $dir . '{,*/}' . $name . '.tpl', GLOB_BRACE );
            $this->assertCount( 1, $files, $name );
            $this->assertDoesNotMatchRegularExpression( '/<style|style=/', file_get_contents( $files[0] ), $name );
            if ( $name === 'form_block_display' )
                $this->assertStringContainsString( 'whole page', file_get_contents( $files[0] ) );
        }
    }
}

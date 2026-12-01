<?php
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

if ( !class_exists( 'ezpI18n', false ) )
{
    class ezpI18n
    {
        public static function tr( $context, $source ) { return $source; }
    }
}
if ( !class_exists( 'expLayoutsRenderer', false ) )
{
    class expLayoutsRenderer
    {
        public static $prepared = array();
        public static function prepareBlock( $block ) { return self::$prepared; }
    }
}
if ( !class_exists( 'expLayoutsBlockHandlerFactory', false ) )
{
    class expLayoutsBlockHandlerFactory
    {
        public static $info = array( 'name' => 'Two columns', 'view_types' => array( 'two_columns_50_50' ), 'is_container' => true );
        public static function getBlockInfo( $identifier ) { return self::$info; }
    }
}

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
class ContainerColumnsTest extends TestCase
{
    protected function setUp(): void
    {
        eZUser::$functions = array( 'explayouts_ui_api/read', 'explayouts_ui_api/edit' );
        eZUser::$asked = array();
        foreach ( array( 'expLayoutsLayout', 'expLayoutsZone', 'expLayoutsCollection', 'expLayoutsBlock' ) as $standIn )
            $standIn::reset();
        $_POST = array();
    }

    public function testEveryColumnOfAContainerIsADropTarget()
    {
        expLayoutsRenderer::$prepared = array( 'parameters' => array(), 'values' => array() );
        $block = new expLayoutsBlock( array( 'id' => 7, 'name' => '', 'definition_identifier' => 'two_columns', 'view_type' => 'two_columns_50_50' ) );

        $html = expLayoutsUIApplicationApi::renderBlockHtml( $block, array( array( 'identifier' => 'left' ), array( 'identifier' => 'right' ) ) );

        $this->assertSame( 2, preg_match_all( '#<div class="column-placeholder" data-placeholder="(left|right)" data-receiver #', $html ) );
    }

    public function testABlockDroppedIntoAColumnIsCreatedThereAndLeavesTheContainerAlone()
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array( 'layout_id' => 5, 'zone_identifier' => 'main', 'definition_identifier' => 'title',
                        'parent_block_id' => 7, 'parent_placeholder' => 'left', 'parent_position' => 0 );

        try
        {
            expLayoutsUIApplicationApi::handle( array( 'blocks', '7' ), false );
        }
        catch ( Throwable $e )
        {
        }

        $this->assertNotContains( 'fetch', expLayoutsBlock::$calls );
    }

    public function testAChangeOfTheContainerItselfIsStillAChange()
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array( 'view_type' => 'two_columns_66_33' );

        try
        {
            expLayoutsUIApplicationApi::handle( array( 'blocks', '7' ), false );
        }
        catch ( Throwable $e )
        {
        }

        $this->assertContains( 'fetch', expLayoutsBlock::$calls );
    }
}

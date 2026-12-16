<?php
/**
 * The edit policies of explayouts, explayouts_ui and explayouts_ui_api each offer the optional Language limitation,
 * declared as expLayoutsLanguageAccess describes it (the content languages of the site, by locale), and the read
 * policies offer none.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GPL-2.0-or-later
 */
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LanguageLimitationDeclarationTest extends TestCase
{
    public static function modules(): array
    {
        return array(
            'explayouts' => array( 'explayouts' ),
            'explayouts_ui' => array( 'explayouts_ui' ),
            'explayouts_ui_api' => array( 'explayouts_ui_api' ),
        );
    }

    /** The $FunctionList of a module.php, read in a scope of its own. */
    protected static function functionList( string $module ): array
    {
        $file = dirname( __DIR__, 2 ) . '/' . $module . '/modules/' . $module . '/module.php';
        $read = static function ( string $file ) {
            include $file;
            return isset( $FunctionList ) ? $FunctionList : array();
        };
        return $read( $file );
    }

    #[DataProvider( 'modules' )]
    public function testTheEditPolicyOffersTheLanguageLimitation( string $module )
    {
        $functions = self::functionList( $module );

        $this->assertArrayHasKey( 'edit', $functions );
        $this->assertSame( array( 'Language' => expLayoutsLanguageAccess::limitationDefinition() ), $functions['edit'] );
        $this->assertSame( array(), $functions['read'], 'reading is not limited by language' );
    }
}

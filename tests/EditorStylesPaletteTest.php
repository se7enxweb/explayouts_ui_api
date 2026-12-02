<?php
/**
 * The editor stylesheets of explayouts_ui_api and the editor page template take their colours from the
 * administration's palette: no bare colour outside var() and the definitions of own custom properties, every var()
 * fallback and every colour of an own custom property a colour of the Tailwind CSS 3.4 default palette (plus white,
 * black and the logo orange), and every own custom property has a dark value under html[data-a4-theme="dark"].
 *
 * Run: php vendor/bin/phpunit --no-coverage --bootstrap extension/explayouts_ui_api/tests/bootstrap.php extension/explayouts_ui_api/tests/EditorStylesPaletteTest.php
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 */
use PHPUnit\Framework\TestCase;

class EditorStylesPaletteTest extends TestCase
{
    const SHEETS = array(
        'design/standard/stylesheets/explayouts-editor.css',
        'design/standard/stylesheets/explayouts-mobile.css',
        'design/standard/stylesheets/explayouts-tiptap.css',
        'design/standard/stylesheets/explayouts-pages.css',
    );

    const TEMPLATE = 'design/standard/templates/explayouts_ui_api/app.tpl';

    // a hex colour, not an id selector or a hex escape; a colour function; the keywords white and black
    // the CSS colour keywords (not transparent, currentColor, inherit, none) and the colour functions
    const NAMED = 'aliceblue|antiquewhite|aqua|aquamarine|azure|beige|bisque|black|blanchedalmond|blue|blueviolet|brown|burlywood|cadetblue|chartreuse|chocolate|coral|cornflowerblue|cornsilk|crimson|cyan|darkblue|darkcyan|darkgoldenrod|darkgray|darkgreen|darkgrey|darkkhaki|darkmagenta|darkolivegreen|darkorange|darkorchid|darkred|darksalmon|darkseagreen|darkslateblue|darkslategray|darkslategrey|darkturquoise|darkviolet|deeppink|deepskyblue|dimgray|dimgrey|dodgerblue|firebrick|floralwhite|forestgreen|fuchsia|gainsboro|ghostwhite|gold|goldenrod|gray|green|greenyellow|grey|honeydew|hotpink|indianred|indigo|ivory|khaki|lavender|lavenderblush|lawngreen|lemonchiffon|lightblue|lightcoral|lightcyan|lightgoldenrodyellow|lightgray|lightgreen|lightgrey|lightpink|lightsalmon|lightseagreen|lightskyblue|lightslategray|lightslategrey|lightsteelblue|lightyellow|lime|limegreen|linen|magenta|maroon|mediumaquamarine|mediumblue|mediumorchid|mediumpurple|mediumseagreen|mediumslateblue|mediumspringgreen|mediumturquoise|mediumvioletred|midnightblue|mintcream|mistyrose|moccasin|navajowhite|navy|oldlace|olive|olivedrab|orange|orangered|orchid|palegoldenrod|palegreen|paleturquoise|palevioletred|papayawhip|peachpuff|peru|pink|plum|powderblue|purple|rebeccapurple|red|rosybrown|royalblue|saddlebrown|salmon|sandybrown|seagreen|seashell|sienna|silver|skyblue|slateblue|slategray|slategrey|snow|springgreen|steelblue|tan|teal|thistle|tomato|turquoise|violet|wheat|white|whitesmoke|yellow|yellowgreen';
    const COLOUR = '/#[0-9a-f]{3,8}\b(?!-)|\b(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color)\([^)]*\)|(?<![-\w])(?:' . self::NAMED . ')(?![-\w])/i';

    private static function palette(): array
    {
        $data = json_decode( file_get_contents( __DIR__ . '/fixtures/tailwind-palette.json' ), true );
        $palette = array( '#ffffff', '#000000', '#f15a28' );
        foreach ( $data['colors'] as $steps )
            foreach ( $steps as $hex )
                $palette[] = strtolower( $hex );
        return $palette;
    }

    private static function normal( string $hex ): string
    {
        $hex = strtolower( $hex );
        return strlen( $hex ) === 4 ? '#' . $hex[1] . $hex[1] . $hex[2] . $hex[2] . $hex[3] . $hex[3] : $hex;
    }

    private static function css( string $sheet ): string
    {
        $file = dirname( __DIR__ ) . '/' . $sheet;
        self::assertFileExists( $file );
        $css = preg_replace( '#/\*.*?\*/#s', '', file_get_contents( $file ) );
        // data: URLs carry their own colours (an icon); they are not stylesheet colours
        return preg_replace( '/url\(\s*([\'"]?)data:.*?\1\s*\)/s', 'url()', $css );
    }

    /** The CSS with every var( ... ) taken out; fallbacks are checked separately */
    private static function withoutVar( string $css ): string
    {
        return preg_replace( '/var\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)/', '', $css );
    }

    public function testPaletteCopyIsComplete()
    {
        $this->assertCount( 3 + 242, self::palette() );
    }

    public function testSheetsExist()
    {
        foreach ( self::SHEETS as $sheet )
            $this->assertNotSame( '', trim( self::css( $sheet ) ), $sheet );
    }

    public function testNoBareColourOutsideVar()
    {
        foreach ( self::SHEETS as $sheet )
        {
            // own custom properties are checked in testOwnPropertiesArePaletteColoursWithDarkValues
            $css = preg_replace( '/--(?!a4-)[\w-]+\s*:[^;}]*[;}]?/', '', self::css( $sheet ) );
            $this->assertDoesNotMatchRegularExpression( self::COLOUR, self::withoutVar( $css ), "$sheet has a bare colour" );
        }
    }

    public function testFallbacksArePaletteColours()
    {
        $palette = self::palette();
        foreach ( self::SHEETS as $sheet )
        {
            $css = self::css( $sheet );
            preg_match_all( '/var\(\s*--[\w-]+\s*,((?:[^()]|\((?:[^()]|\([^()]*\))*\))*)\)/', $css, $m );
            foreach ( $m[1] as $fallback )
            {
                $this->assertDoesNotMatchRegularExpression( '/\b(?:rgba?|hsla?)\(/i', $fallback, "$sheet fallback $fallback" );
                preg_match_all( self::COLOUR, $fallback, $colours );
                foreach ( $colours[0] as $colour )
                    $this->assertContains( self::normal( $colour ), $palette, "$sheet fallback $colour is not a palette colour" );
            }
        }
    }

    /**
     * Own custom properties are defined on :root or html (the light values) and again under
     * html[data-a4-theme="dark"]. The editor keeps one colour scheme in both modes, so its dark block repeats the light
     * values on purpose; the rule is only that the dark block exists. Likewise a fallback such as #ffedd5 for
     * --a4-accent-soft approximates a translucent token with the palette colour of the same hue.
     */
    public function testOwnPropertiesArePaletteColoursWithDarkValues()
    {
        $palette = self::palette();
        $defined = 0;
        foreach ( self::SHEETS as $sheet )
        {
            $css = self::css( $sheet );
            $light = $dark = '';
            preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER );
            foreach ( $rules as $rule )
            {
                $selector = trim( $rule[1] );
                if ( $selector === ':root' || $selector === 'html' )
                    $light .= $rule[2] . "\n";
                elseif ( preg_match( '/^html\[data-a4-theme="dark"\]$/', $selector ) )
                    $dark .= $rule[2] . "\n";
            }
            preg_match_all( '/(--(?!a4-)[\w-]+)\s*:(' . '(?:[^;}()]|\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\))*' . ')/', $css, $defs, PREG_SET_ORDER );
            foreach ( $defs as $def )
            {
                $defined++;
                preg_match_all( self::COLOUR, preg_replace( '/var\(\s*--[\w-]+\s*,/', '(', $def[2] ), $colours );
                foreach ( $colours[0] as $colour )
                    $this->assertContains( self::normal( $colour ), $palette, "$sheet {$def[1]} is not a palette colour" );
                // a property that carries no colour (a length) needs neither a root nor a dark definition
                if ( !$colours[0] && strpos( $def[2], 'var(' ) === false )
                    continue;
                $this->assertMatchesRegularExpression( '/' . preg_quote( $def[1], '/' ) . '\s*:/', $light, "$sheet {$def[1]} is not defined on :root or html" );
                $this->assertMatchesRegularExpression( '/' . preg_quote( $def[1], '/' ) . '\s*:/', $dark, "$sheet {$def[1]} has no dark value" );
            }
        }
        $this->assertGreaterThan( 0, $defined );
    }

    public function testEditorPageColoursArePaletteColours()
    {
        $file = dirname( __DIR__ ) . '/' . self::TEMPLATE;
        $this->assertFileExists( $file );
        $tpl = file_get_contents( $file );
        $palette = self::palette();
        // colour attributes of <meta>/<link> tags: content="#..." and color="#..."
        preg_match_all( '/\b(?:color|content)="(#[0-9a-f]{3,8})"/i', $tpl, $m );
        $this->assertNotEmpty( $m[1] );
        foreach ( $m[1] as $colour )
            $this->assertContains( self::normal( $colour ), $palette, self::TEMPLATE . " $colour is not a palette colour" );
    }
}

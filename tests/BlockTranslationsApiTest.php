<?php
/**
 * The translation routes of the layouts editor API: GET/PUT blocks/<id>/translations/<language>, POST/PUT
 * blocks/<id>/translations/<language>/confirm and GET layouts/<id>/translation-status. Reading needs the read policy
 * only (the view asks for it); every write needs explayouts_ui_api/edit and, with the form token switched on, the
 * token. Only the translatable parameters of the block's definition are written, never in the layout's main language
 * nor in a language the site does not have. A change of structure (blocks, zones, collections, rules) that names a
 * language other than the layout's main language is refused before anything is written.
 *
 * The edit policy may carry a Language limitation (expLayoutsLanguageAccess): a translator limited to English saves
 * English and nothing else, and changes structure only where the main language of the edited layout (its draft's) is
 * English. The answers tell the editor which languages it may edit.
 *
 * Each test runs in its own process: handle() sends headers and a status code.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GPL-2.0-or-later
 */
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

// The block definitions as a recording stand-in (see expLayoutsTestStandIn in the bootstrap).
if ( !class_exists( 'expLayoutsBlockHandlerFactory', false ) )
    eval( 'class expLayoutsBlockHandlerFactory { use expLayoutsTestStandIn; }' );

// The content languages of the site: German, English and French.
if ( !class_exists( 'eZContentLanguage', false ) )
{
    class eZContentLanguage
    {
        public static $locales = array( 'ger-DE', 'eng-GB', 'fre-FR' );
        protected $locale;
        public function __construct( $locale ) { $this->locale = $locale; }
        public function attribute( $name ) { return $name === 'locale' ? $this->locale : null; }
        public static function fetchByLocale( $locale, $createIfNotExist = false )
        {
            return in_array( $locale, self::$locales, true ) ? new self( $locale ) : false;
        }
        public static function fetchList( $forceReloading = false )
        {
            return array_map( function ( $locale ) { return new eZContentLanguage( $locale ); }, self::$locales );
        }
    }
}

// The translation rows in memory; $writes records every row written.
if ( !class_exists( 'expLayoutsBlockParameterTranslation', false ) )
{
    class expLayoutsBlockParameterTranslation
    {
        /** blockId => language => name => row */
        public static $rows = array();
        public static $writes = array();
        public $attributes = array();
        public function __construct( array $attributes = array() ) { $this->attributes = $attributes; }
        public function attribute( $name ) { return isset( $this->attributes[$name] ) ? $this->attributes[$name] : null; }
        public function setAttribute( $name, $value ) { $this->attributes[$name] = $value; }
        public function store()
        {
            self::$writes[] = $this->attributes;
            self::$rows[(int)$this->attributes['block_id']][$this->attributes['language_code']][$this->attributes['name']] = $this;
        }
        public static function isValidLanguageCode( string $code ): bool { return preg_match( '/^[A-Za-z0-9@_-]{1,20}$/D', $code ) === 1; }
        public static function set( int $blockId, string $name, string $languageCode, ?string $value, string $sourceHash )
        {
            $row = new self( array( 'block_id' => $blockId, 'name' => $name, 'language_code' => $languageCode,
                                    'value' => (string)$value, 'source_hash' => $sourceHash, 'outdated' => 0 ) );
            $row->store();
            return $row;
        }
        public static function fetchByBlockAndLanguage( int $blockId, string $languageCode ): array
        {
            return isset( self::$rows[$blockId][$languageCode] ) ? self::$rows[$blockId][$languageCode] : array();
        }
        public static function fetchByLayout( int $layoutId, int $status, string $languageCode ): array { return array(); }
    }
}

// eZPersistentObject::fetchObject() answers what a test puts in $answer (a closure over definition and conditions).
if ( !class_exists( 'eZPersistentObject', false ) )
{
    class eZPersistentObject
    {
        public static $answer = null;
        public static function fetchObject( $definition, $fieldFilters, $conditions, $asObject = true )
        {
            $answer = self::$answer;
            return $answer instanceof Closure ? $answer( $definition, $conditions ) : null;
        }
    }
}

// The status computation is the real one of explayouts.
if ( !class_exists( 'expLayoutsTranslationStatus', false ) )
    require_once dirname( __DIR__, 2 ) . '/explayouts/classes/explayoutstranslationstatus.php';

/** A layout whose main language is the stored one, as expLayoutsLayout::mainLanguageCode() answers it. */
class BlockTranslationsTestLayout extends expLayoutsLayout
{
    public function mainLanguageCode() { return (string)$this->attribute( 'main_language_code' ); }
}

#[RunTestsInSeparateProcesses]
class BlockTranslationsApiTest extends TestCase
{
    const TOKEN = 'f00dfeed';

    protected function setUp(): void
    {
        eZUser::$functions = array( 'explayouts_ui_api/read' );
        eZUser::$limited = array();
        eZUser::$asked = array();
        eZDebug::$enabled = false;
        eZLog::$lines = array();
        foreach ( array( 'expLayoutsLayout', 'expLayoutsZone', 'expLayoutsLayoutType', 'expLayoutsCollection', 'expLayoutsBlock',
                         'expLayoutsBlockParameter', 'expLayoutsCollectionItem', 'expLayoutsBlockHandlerFactory', 'expLayoutsRule',
                         'expLayoutsRuleTarget', 'expLayoutsRuleCondition' ) as $standIn )
            $standIn::reset();
        eZDB::$tables = array();
        eZDB::$statements = array();
        ezxFormToken::$enabled = false;
        ezxFormToken::$token = self::TOKEN;
        expLayoutsBlockParameterTranslation::$rows = array();
        expLayoutsBlockParameterTranslation::$writes = array();
        eZPersistentObject::$answer = null;
        $_POST = array();
        $_GET = array();
        unset( $_SERVER['HTTP_X_CSRF_TOKEN'] );
        $_SERVER['REQUEST_URI'] = '/explayouts_ui_api/app/api/blocks/7/translations/eng-GB';

        // Layout 5 (a draft, main language German) with block 7; layout 6 is published with block 8.
        expLayoutsLayout::$returns['fetch'] = function ( $id ) {
            if ( (int)$id === 5 )
                return new BlockTranslationsTestLayout( array( 'id' => 5, 'status' => 1, 'identifier' => 'l5', 'main_language_code' => 'ger-DE' ) );
            if ( (int)$id === 6 )
                return new BlockTranslationsTestLayout( array( 'id' => 6, 'status' => 2, 'identifier' => 'l6', 'main_language_code' => 'ger-DE' ) );
            return false;
        };
        expLayoutsBlock::$returns['fetch'] = function ( $id ) {
            if ( (int)$id === 7 )
                return new expLayoutsBlock( array( 'id' => 7, 'layout_id' => 5, 'zone_id' => 3, 'status' => 1, 'definition_identifier' => 'hero' ) );
            if ( (int)$id === 8 )
                return new expLayoutsBlock( array( 'id' => 8, 'layout_id' => 6, 'zone_id' => 4, 'status' => 2, 'definition_identifier' => 'hero' ) );
            return false;
        };
        // no collection and no collection item unless a test gives one
        expLayoutsCollection::$returns['fetch'] = false;
        expLayoutsCollectionItem::$returns['fetch'] = false;
        expLayoutsBlockHandlerFactory::$returns['getBlockInfo'] = function ( $identifier ) {
            return array( 'translatable_parameters' => array( 'title', 'items.title' ), 'view_types' => array( 'default' ) );
        };
        expLayoutsBlockParameter::$returns['fetchByBlock'] = function ( $blockId ) {
            return array(
                new expLayoutsBlockParameter( array( 'name' => 'title', 'value' => 'Hallo' ) ),
                new expLayoutsBlockParameter( array( 'name' => 'items', 'value' => "Eins|Text\nZwei|Mehr" ) ),
                new expLayoutsBlockParameter( array( 'name' => 'link_url', 'value' => '/kontakt' ) ),
            );
        };
    }

    /** A 200 answer: response() sets no status for it, so outside a web server the code stays unset (false). */
    protected static function assertAnsweredOk( array $result ): void
    {
        self::assertContains( http_response_code(), array( false, 200 ), $result['content'] );
        self::assertArrayNotHasKey( 'error', self::body( $result ), $result['content'] );
    }

    protected static function body( array $result ): array
    {
        $body = json_decode( $result['content'], true );
        return is_array( $body ) ? $body : array();
    }

    protected static function reason( array $result ): string
    {
        $body = self::body( $result );
        return isset( $body['error']['reason'] ) ? (string)$body['error']['reason'] : '';
    }

    protected static function field( array $body, string $name ): array
    {
        foreach ( $body['fields'] as $field )
            if ( $field['name'] === $name )
                return $field;
        return array();
    }

    /** Nothing of a layout was written: no store, create, set or remove on a stand-in, no translation row, no SQL. */
    protected function assertNothingWritten(): void
    {
        foreach ( array( 'expLayoutsLayout', 'expLayoutsZone', 'expLayoutsCollection', 'expLayoutsBlock',
                         'expLayoutsBlockParameter', 'expLayoutsCollectionItem', 'expLayoutsRule' ) as $standIn )
        {
            foreach ( array( 'store', 'create', 'set', 'remove', 'removeByBlock' ) as $write )
                $this->assertNotContains( $write, $standIn::$calls, $standIn . '::' . $write );
        }
        $this->assertSame( array(), expLayoutsBlockParameterTranslation::$writes, 'no translation row written' );
        $this->assertSame( array(), eZDB::$statements, 'no SQL sent' );
    }

    protected function giveEditAndToken(): void
    {
        eZUser::$functions[] = 'explayouts_ui_api/edit';
        ezxFormToken::$enabled = true;
        $_SERVER['HTTP_X_CSRF_TOKEN'] = self::TOKEN;
    }

    public function testReadingATranslationNeedsOnlyRead()
    {
        expLayoutsBlockParameterTranslation::$rows[7]['eng-GB']['title'] = new expLayoutsBlockParameterTranslation( array(
            'block_id' => 7, 'name' => 'title', 'language_code' => 'eng-GB', 'value' => 'Hello',
            'source_hash' => sha1( 'Hallo' ), 'outdated' => 0 ) );
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7', 'translations', 'eng-GB' ), false );
        $body = self::body( $result );

        self::assertAnsweredOk( $result );
        $this->assertSame( 'eng-GB', $body['language'] );
        $this->assertSame( 'ger-DE', $body['main_language'] );
        $this->assertSame( array( 'title', 'items.title' ), array_column( $body['fields'], 'name' ), 'the translatable parameters only' );
        $this->assertSame( array( 'name' => 'title', 'main' => 'Hallo', 'value' => 'Hello', 'status' => 'complete' ), self::field( $body, 'title' ) );
        $this->assertSame( 'missing', self::field( $body, 'items.title' )['status'] );
        $this->assertSame( "Eins|Text\nZwei|Mehr", self::field( $body, 'items.title' )['main'] );
        $this->assertFalse( $body['editable'], 'read alone: the answer says the translation cannot be changed' );
        $this->assertNothingWritten();
    }

    public function testSavingATranslationNeedsEdit()
    {
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_POST = array( 'values' => array( 'title' => 'Hello' ) );
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7', 'translations', 'eng-GB' ), false );

        $this->assertSame( 403, http_response_code() );
        $this->assertSame( 'access_denied', self::reason( $result ) );
        $this->assertNothingWritten();
    }

    public function testSavingATranslationNeedsTheFormToken()
    {
        $this->giveEditAndToken();
        unset( $_SERVER['HTTP_X_CSRF_TOKEN'] );
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_POST = array( 'values' => array( 'title' => 'Hello' ) );
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7', 'translations', 'eng-GB' ), false );

        $this->assertSame( 403, http_response_code() );
        $this->assertSame( 'form_token_missing', self::reason( $result ) );
        $this->assertNothingWritten();
    }

    public function testSavingATranslationWithAWrongTokenIsRefused()
    {
        $this->giveEditAndToken();
        $_SERVER['HTTP_X_CSRF_TOKEN'] = 'not-the-token';
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_POST = array( 'values' => array( 'title' => 'Hello' ) );
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7', 'translations', 'eng-GB' ), false );

        $this->assertSame( 403, http_response_code() );
        $this->assertSame( 'form_token_wrong', self::reason( $result ) );
        $this->assertNothingWritten();
    }

    public function testSavingATranslationWithEditAndTokenStoresItAgainstTheMainText()
    {
        $this->giveEditAndToken();
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        // The language parameter of the editor does not trip the structure guard on a translation route.
        $_GET = array( 'language' => 'eng-GB' );
        $_POST = array( 'values' => array( 'title' => 'Hello', 'items.title' => array( 'One', 'Two' ) ) );
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7', 'translations', 'eng-GB' ), false );
        $body = self::body( $result );

        self::assertAnsweredOk( $result );
        $this->assertCount( 2, expLayoutsBlockParameterTranslation::$writes );
        $title = expLayoutsBlockParameterTranslation::$rows[7]['eng-GB']['title'];
        $this->assertSame( 'Hello', $title->attribute( 'value' ) );
        $this->assertSame( sha1( 'Hallo' ), $title->attribute( 'source_hash' ) );
        $items = expLayoutsBlockParameterTranslation::$rows[7]['eng-GB']['items.title'];
        $this->assertSame( array( 'One', 'Two' ), json_decode( $items->attribute( 'value' ), true ), 'a list field is stored as a JSON list' );
        $this->assertSame( sha1( "Eins|Text\nZwei|Mehr" ), $items->attribute( 'source_hash' ) );
        $this->assertSame( 'complete', self::field( $body, 'title' )['status'] );
        $this->assertSame( array( 'BEGIN', 'COMMIT' ), eZDB::$statements, 'one transaction' );
        $this->assertNotContains( 'set', expLayoutsBlockParameter::$calls, 'the main-language values are not touched' );
    }

    public function testANonTranslatableParameterIsRefusedAndNothingIsWritten()
    {
        $this->giveEditAndToken();
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_POST = array( 'values' => array( 'title' => 'Hello', 'link_url' => '/contact' ) );
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7', 'translations', 'eng-GB' ), false );

        $this->assertSame( 422, http_response_code() );
        $this->assertSame( 'not_translatable', self::reason( $result ) );
        $this->assertStringContainsString( 'link_url', self::body( $result )['message'] );
        $this->assertNothingWritten();
    }

    public function testAValueOfTheWrongShapeIsRefused()
    {
        $this->giveEditAndToken();
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_POST = array( 'values' => array( 'title' => array( 'not', 'text' ) ) );
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7', 'translations', 'eng-GB' ), false );

        $this->assertSame( 422, http_response_code() );
        $this->assertSame( 'invalid_value', self::reason( $result ) );
        $this->assertNothingWritten();
    }

    public function testAListOfAnotherLengthThanTheMainListIsRefused()
    {
        $this->giveEditAndToken();
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_POST = array( 'values' => array( 'items.title' => array( 'One' ) ) );
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7', 'translations', 'eng-GB' ), false );

        $this->assertSame( 422, http_response_code() );
        $this->assertSame( 'invalid_value', self::reason( $result ) );
        $this->assertNothingWritten();
    }

    public function testATargetThatIsNoSingleValueIsRefusedForTheOtherIdentifiersToo()
    {
        $this->giveEditAndToken();
        foreach ( array( 'linked_layout_id', 'linked_zone_identifier', 'zone_identifier', 'definition_identifier', 'name' ) as $field )
        {
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = array( $field => array( 'x' ) );
            $result = expLayoutsUIApplicationApi::handle( array( 'blocks' ), false );
            $this->assertSame( 400, http_response_code(), $field );
            $this->assertSame( 'invalid_parameter', self::reason( $result ), $field );
        }
    }

    public static function readAndWrite(): array
    {
        return array( 'GET' => array( 'GET' ), 'PUT' => array( 'PUT' ) );
    }

    #[DataProvider( 'readAndWrite' )]
    public function testTheMainLanguageIsNotATranslation( string $method )
    {
        $this->giveEditAndToken();
        $_SERVER['REQUEST_METHOD'] = $method;
        $_POST = array( 'values' => array( 'title' => 'Hallo!' ) );
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7', 'translations', 'ger-DE' ), false );

        $this->assertSame( 409, http_response_code() );
        $this->assertSame( 'main_language', self::reason( $result ) );
        $this->assertNothingWritten();
    }

    public static function unknownLanguages(): array
    {
        return array(
            'not a language of the site' => array( 'dut-NL', 'unknown_language' ),
            'not a language code' => array( "eng GB'", 'invalid_language' ),
            'empty' => array( '', 'invalid_language' ),
        );
    }

    #[DataProvider( 'unknownLanguages' )]
    public function testALanguageTheSiteDoesNotHaveIsRefused( string $language, string $reason )
    {
        $this->giveEditAndToken();
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_POST = array( 'values' => array( 'title' => 'Hallo' ) );
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7', 'translations', $language ), false );

        $this->assertSame( 400, http_response_code() );
        $this->assertSame( $reason, self::reason( $result ) );
        $this->assertNothingWritten();
    }

    public function testATranslationOfAPublishedBlockIsRefused()
    {
        $this->giveEditAndToken();
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_POST = array( 'values' => array( 'title' => 'Hello' ) );
        expLayoutsUIApplicationApi::handle( array( 'blocks', '8', 'translations', 'eng-GB' ), false );

        $this->assertSame( 403, http_response_code() );
        $this->assertNothingWritten();
    }

    public function testAnUnknownBlockIsNotFound()
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        expLayoutsUIApplicationApi::handle( array( 'blocks', '99', 'translations', 'eng-GB' ), false );

        $this->assertSame( 404, http_response_code() );
    }

    protected static function outdatedTitle(): void
    {
        expLayoutsBlockParameterTranslation::$rows[7]['eng-GB']['title'] = new expLayoutsBlockParameterTranslation( array(
            'block_id' => 7, 'name' => 'title', 'language_code' => 'eng-GB', 'value' => 'Hello',
            'source_hash' => sha1( 'Hallo alt' ), 'outdated' => 1 ) );
    }

    public function testConfirmingNeedsEdit()
    {
        self::outdatedTitle();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array( 'names' => array( 'title' ) );
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7', 'translations', 'eng-GB', 'confirm' ), false );

        $this->assertSame( 403, http_response_code() );
        $this->assertSame( 'access_denied', self::reason( $result ) );
        $this->assertNothingWritten();
    }

    public function testConfirmingNeedsTheFormToken()
    {
        self::outdatedTitle();
        $this->giveEditAndToken();
        unset( $_SERVER['HTTP_X_CSRF_TOKEN'] );
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array( 'names' => array( 'title' ) );
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7', 'translations', 'eng-GB', 'confirm' ), false );

        $this->assertSame( 403, http_response_code() );
        $this->assertSame( 'form_token_missing', self::reason( $result ) );
        $this->assertNothingWritten();
    }

    public function testConfirmingKeepsTheValueAndMakesItCurrent()
    {
        self::outdatedTitle();
        $this->giveEditAndToken();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array( 'names' => array( 'title', 'items.title' ) );
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7', 'translations', 'eng-GB', 'confirm' ), false );
        $body = self::body( $result );

        self::assertAnsweredOk( $result );
        $title = expLayoutsBlockParameterTranslation::$rows[7]['eng-GB']['title'];
        $this->assertSame( 'Hello', $title->attribute( 'value' ) );
        $this->assertSame( sha1( 'Hallo' ), $title->attribute( 'source_hash' ) );
        $this->assertSame( 0, $title->attribute( 'outdated' ) );
        $this->assertSame( array( 'title' ), $body['confirmed'] );
        $this->assertSame( array( 'items.title' ), $body['not_confirmed'], 'nothing to confirm without a translation' );
        $this->assertSame( 'complete', self::field( $body, 'title' )['status'] );
    }

    public function testConfirmingANonTranslatableParameterIsRefused()
    {
        self::outdatedTitle();
        $this->giveEditAndToken();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array( 'names' => array( 'link_url' ) );
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7', 'translations', 'eng-GB', 'confirm' ), false );

        $this->assertSame( 422, http_response_code() );
        $this->assertSame( 'not_translatable', self::reason( $result ) );
        $this->assertNothingWritten();
    }

    public function testConfirmingIsNotAGet()
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7', 'translations', 'eng-GB', 'confirm' ), false );

        $this->assertSame( 405, http_response_code() );
        $this->assertSame( 'method_not_allowed', self::reason( $result ) );
    }

    public function testTheTranslationStatusOfALayoutNeedsOnlyRead()
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $result = expLayoutsUIApplicationApi::handle( array( 'layouts', '5', 'translation-status' ), false );
        $body = self::body( $result );

        self::assertAnsweredOk( $result );
        $this->assertSame( 5, $body['layout_id'] );
        $this->assertSame( 'ger-DE', $body['main_language'] );
        $this->assertSame( array( 'eng-GB', 'fre-FR' ), array_column( $body['languages'], 'language' ), 'every language but the main one' );
        $this->assertSame( array( 'complete', 'complete' ), array_column( $body['languages'], 'status' ) );
        $this->assertSame( array( false, false ), array_column( $body['languages'], 'editable' ), 'read alone: nothing to change' );
        $this->assertNothingWrittenButReads();
    }

    /** The status reads the blocks of the layout through eZDB; it writes nothing. */
    protected function assertNothingWrittenButReads(): void
    {
        $this->assertSame( array(), expLayoutsBlockParameterTranslation::$writes );
        foreach ( eZDB::$statements as $statement )
            $this->assertStringStartsWith( 'SELECT', $statement );
    }

    public function testTheTranslationStatusOfAnUnknownLayoutIsNotFound()
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        expLayoutsUIApplicationApi::handle( array( 'layouts', '99', 'translation-status' ), false );

        $this->assertSame( 404, http_response_code() );
    }

    /** Representative changes of structure: blocks, zones, collections, rules, the layout itself, an import. */
    public static function structureRoutes(): array
    {
        return array(
            'add a block' => array( 'POST', array( 'blocks' ), array( 'layout_id' => 5, 'zone_identifier' => 'main', 'definition_identifier' => 'hero' ) ),
            'add a block to a layout' => array( 'POST', array( 'layouts', '5', 'blocks' ), array( 'zone_identifier' => 'main', 'definition_identifier' => 'hero' ) ),
            'change a block' => array( 'PUT', array( 'blocks', '7' ), array( 'parameters' => array( 'link_url' => '/en/contact' ) ) ),
            'move a block' => array( 'POST', array( 'blocks', '7', 'move' ), array( 'position' => 2 ) ),
            'copy a block' => array( 'POST', array( 'blocks', '7', 'copy' ), array() ),
            'remove a block' => array( 'DELETE', array( 'blocks', '7' ), array() ),
            'change a collection of a block' => array( 'POST', array( 'blocks', '7', 'collections', 'default', 'items' ), array( 'items' => array() ) ),
            'link a zone' => array( 'POST', array( 'layouts', '5', 'zones', 'main', 'link' ), array( 'linked_layout_id' => 6, 'linked_zone_identifier' => 'main' ) ),
            'publish the layout' => array( 'POST', array( 'layouts', '5', 'publish' ), array() ),
            'discard the draft' => array( 'DELETE', array( 'layouts', '5', 'draft' ), array() ),
            'with a locale before the path' => array( 'DELETE', array( 'en', 'blocks', '7' ), array() ),
            'add a collection item' => array( 'POST', array( 'collections', '3', 'items' ), array() ),
            'add a rule' => array( 'POST', array( 'rules' ), array( 'layout_id' => 5 ) ),
            'import a layout' => array( 'POST', array( 'transfer', 'import' ), array( 'identifier' => 'x', 'layout_type' => '1_column' ) ),
        );
    }

    #[DataProvider( 'structureRoutes' )]
    public function testStructureIsRefusedInATranslation( string $method, array $parts, array $data )
    {
        $this->giveEditAndToken();
        $_SERVER['REQUEST_METHOD'] = $method;
        $_GET = array( 'language' => 'eng-GB' );
        $_POST = $data;
        $result = expLayoutsUIApplicationApi::handle( $parts, false );

        $this->assertSame( 409, http_response_code(), $result['content'] );
        $this->assertSame( 'structure_in_translation', self::reason( $result ) );
        $this->assertNotSame( '', self::body( $result )['message'] );
        $this->assertNothingWritten();
    }

    public function testTheLanguageInTheBodyCountsAsWell()
    {
        $this->giveEditAndToken();
        $_SERVER['REQUEST_METHOD'] = 'DELETE';
        $_POST = array( 'language' => 'fre-FR' );
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7' ), false );

        $this->assertSame( 409, http_response_code() );
        $this->assertSame( 'structure_in_translation', self::reason( $result ) );
        $this->assertNothingWritten();
    }

    public function testALanguageThatIsNoTextIsRefused()
    {
        $this->giveEditAndToken();
        $_SERVER['REQUEST_METHOD'] = 'DELETE';
        $_POST = array( 'language' => array( 'ger-DE' ) );
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7' ), false );

        $this->assertSame( 409, http_response_code() );
        $this->assertSame( 'structure_in_translation', self::reason( $result ) );
        $this->assertNothingWritten();
    }

    public static function mainOrNoLanguage(): array
    {
        return array( 'main language' => array( array( 'language' => 'ger-DE' ) ), 'no language' => array( array() ), 'empty' => array( array( 'language' => '' ) ) );
    }

    #[DataProvider( 'mainOrNoLanguage' )]
    public function testStructureInTheMainLanguagePassesTheGuard( array $query )
    {
        $this->giveEditAndToken();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_GET = $query;
        // Past the guard the route reaches the layout service, whose stand-in fails like a lost connection.
        $result = expLayoutsUIApplicationApi::handle( array( 'layouts', '5', 'zones', 'main', 'link' ), false );

        $this->assertSame( 500, http_response_code(), $result['content'] );
        $this->assertSame( 'Internal error', self::body( $result )['error'] );
    }

    public function testReadingWithALanguageIsNoChangeOfStructure()
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = array( 'language' => 'eng-GB' );
        $result = expLayoutsUIApplicationApi::handle( array( 'layouts', '5', 'zones', 'main', 'link' ), false );

        $this->assertNotSame( 'structure_in_translation', self::reason( $result ) );
    }

    // ---------------------------------------------------------------- the Language limitation of the edit policy

    /** Edit limited to $languages (one policy), with the form token. */
    protected function giveEditLimitedTo( array $languages ): void
    {
        eZUser::$limited['explayouts_ui_api/edit'] = array( 'p1' => array( 'Language' => $languages ) );
        ezxFormToken::$enabled = true;
        $_SERVER['HTTP_X_CSRF_TOKEN'] = self::TOKEN;
    }

    public function testATranslatorLimitedToEnglishSavesEnglish()
    {
        $this->giveEditLimitedTo( array( 'eng-GB' ) );
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_POST = array( 'values' => array( 'title' => 'Hello' ) );
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7', 'translations', 'eng-GB' ), false );

        self::assertAnsweredOk( $result );
        $this->assertSame( 'Hello', expLayoutsBlockParameterTranslation::$rows[7]['eng-GB']['title']->attribute( 'value' ) );
        $this->assertTrue( self::body( $result )['editable'] );
    }

    public static function frenchWrites(): array
    {
        return array(
            'save' => array( 'PUT', array( 'blocks', '7', 'translations', 'fre-FR' ), array( 'values' => array( 'title' => 'Bonjour' ) ) ),
            'confirm' => array( 'POST', array( 'blocks', '7', 'translations', 'fre-FR', 'confirm' ), array( 'names' => array( 'title' ) ) ),
        );
    }

    #[DataProvider( 'frenchWrites' )]
    public function testATranslatorLimitedToEnglishIsRefusedFrenchAndToldWhy( string $method, array $parts, array $data )
    {
        $this->giveEditLimitedTo( array( 'eng-GB' ) );
        $_SERVER['REQUEST_METHOD'] = $method;
        $_POST = $data;
        $result = expLayoutsUIApplicationApi::handle( $parts, false );

        $this->assertSame( 403, http_response_code() );
        $this->assertSame( 'language_access_denied', self::reason( $result ) );
        $this->assertStringContainsString( 'fre-FR', self::body( $result )['message'] );
        $this->assertNothingWritten();
    }

    public function testReadingFrenchTellsTheTranslatorItIsReadOnly()
    {
        $this->giveEditLimitedTo( array( 'eng-GB' ) );
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7', 'translations', 'fre-FR' ), false );
        $body = self::body( $result );

        self::assertAnsweredOk( $result );
        $this->assertFalse( $body['editable'] );
        $this->assertSame( array( 'eng-GB' ), $body['editable_languages'] );
    }

    public function testTheTranslationStatusNamesTheEditableLanguages()
    {
        $this->giveEditLimitedTo( array( 'eng-GB' ) );
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $result = expLayoutsUIApplicationApi::handle( array( 'layouts', '5', 'translation-status' ), false );
        $body = self::body( $result );

        self::assertAnsweredOk( $result );
        $this->assertSame( array( 'eng-GB' ), $body['editable_languages'] );
        $this->assertFalse( $body['structure_editable'], 'the main language German is not the translator\'s' );
        $this->assertSame( array( 'eng-GB' => true, 'fre-FR' => false ), array_column( $body['languages'], 'editable', 'language' ) );
    }

    public function testWithoutTheLimitationEveryLanguageIsEditableAsBefore()
    {
        $this->giveEditAndToken();
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_POST = array( 'values' => array( 'title' => 'Bonjour' ) );
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7', 'translations', 'fre-FR' ), false );

        self::assertAnsweredOk( $result );
        $this->assertSame( 'Bonjour', expLayoutsBlockParameterTranslation::$rows[7]['fre-FR']['title']->attribute( 'value' ) );
        $this->assertTrue( self::body( $result )['editable'] );
        $this->assertNull( self::body( $result )['editable_languages'] );

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $status = self::body( expLayoutsUIApplicationApi::handle( array( 'layouts', '5', 'translation-status' ), false ) );
        $this->assertTrue( $status['structure_editable'] );
        $this->assertNull( $status['editable_languages'] );
    }

    public function testReadingWithoutTheEditPolicyIsReadOnly()
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $body = self::body( expLayoutsUIApplicationApi::handle( array( 'blocks', '7', 'translations', 'eng-GB' ), false ) );

        $this->assertFalse( $body['editable'] );
        $this->assertSame( array(), $body['editable_languages'] );
    }

    public function testALimitationWithoutLanguagesIsNotEditEverywhere()
    {
        // a policy whose limitations name no language (the role is limited to a section) leaves the languages open
        eZUser::$limited['explayouts_ui_api/edit'] = array( 'p1' => array( 'User_Section' => array( 1 ) ) );
        ezxFormToken::$enabled = true;
        $_SERVER['HTTP_X_CSRF_TOKEN'] = self::TOKEN;
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_POST = array( 'values' => array( 'title' => 'Bonjour' ) );
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7', 'translations', 'fre-FR' ), false );

        self::assertAnsweredOk( $result );
    }

    public static function limitationsThatDoNotAllowEnglish(): array
    {
        return array(
            'no language named' => array( array() ),
            'an empty language' => array( array( '' ) ),
            'another case' => array( array( 'ENG-GB', 'eng-gb' ) ),
            'a language the site does not have' => array( array( 'dut-NL' ) ),
        );
    }

    #[DataProvider( 'limitationsThatDoNotAllowEnglish' )]
    public function testOnlyTheExactLocaleOfASiteLanguageCounts( array $values )
    {
        $this->giveEditLimitedTo( $values );
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_POST = array( 'values' => array( 'title' => 'Hello' ) );
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7', 'translations', 'eng-GB' ), false );

        $this->assertSame( 403, http_response_code() );
        $this->assertSame( 'language_access_denied', self::reason( $result ) );
        $this->assertNothingWritten();
    }

    public function testSeveralLanguagesAndSeveralPoliciesEachCount()
    {
        eZUser::$limited['explayouts_ui_api/edit'] = array(
            'p1' => array( 'Language' => array( 'dut-NL' ) ),
            'p2' => array( 'Language' => array( 'eng-GB', 'fre-FR' ) ),
        );
        ezxFormToken::$enabled = true;
        $_SERVER['HTTP_X_CSRF_TOKEN'] = self::TOKEN;
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_POST = array( 'values' => array( 'title' => 'Bonjour' ) );
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7', 'translations', 'fre-FR' ), false );

        self::assertAnsweredOk( $result );
        $this->assertSame( array( 'eng-GB', 'fre-FR' ), self::body( $result )['editable_languages'] );
    }

    #[DataProvider( 'structureRoutes' )]
    public function testATranslatorLimitedToEnglishChangesNoStructureOfAGermanLayout( string $method, array $parts, array $data )
    {
        $this->giveEditLimitedTo( array( 'eng-GB' ) );
        expLayoutsCollection::$returns['fetch'] = function ( $id ) { return new expLayoutsCollection( array( 'id' => 3, 'block_id' => 7 ) ); };
        $_SERVER['REQUEST_METHOD'] = $method;
        $_POST = $data;
        $result = expLayoutsUIApplicationApi::handle( $parts, false );

        $this->assertSame( 403, http_response_code(), $result['content'] );
        $this->assertSame( 'language_access_denied', self::reason( $result ) );
        $this->assertNothingWritten();
    }

    public function testATranslatorLimitedToEnglishAlsoChangesNoStructureInEnglish()
    {
        // the structure guard lets the main language through; the language right is the main language's, not the request's
        $this->giveEditLimitedTo( array( 'eng-GB' ) );
        $_SERVER['REQUEST_METHOD'] = 'DELETE';
        $_GET = array( 'language' => 'ger-DE' );
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7' ), false );

        $this->assertSame( 403, http_response_code() );
        $this->assertSame( 'language_access_denied', self::reason( $result ) );
        $this->assertNothingWritten();
    }

    public function testAnEditorOfTheMainLanguageChangesStructure()
    {
        $this->giveEditLimitedTo( array( 'ger-DE' ) );
        $_SERVER['REQUEST_METHOD'] = 'POST';
        // past both checks the route reaches the layout service, whose stand-in fails like a lost connection
        $result = expLayoutsUIApplicationApi::handle( array( 'layouts', '5', 'zones', 'main', 'link' ), false );

        $this->assertSame( 500, http_response_code(), $result['content'] );
    }

    /** Layout 6 is published in German; its draft 9 was switched to English. */
    protected static function draftInEnglish(): void
    {
        expLayoutsLayout::$returns['fetchByIdentifier'] = function ( $identifier, $status = 2 ) {
            if ( $identifier === 'l6' && (int)$status === 1 )
                return new BlockTranslationsTestLayout( array( 'id' => 9, 'status' => 1, 'identifier' => 'l6', 'main_language_code' => 'eng-GB' ) );
            return false;
        };
    }

    public function testTheMainLanguageOfTheDraftCountsForStructure()
    {
        self::draftInEnglish();
        $this->giveEditLimitedTo( array( 'eng-GB' ) );
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_GET = array( 'language' => 'eng-GB' );
        $result = expLayoutsUIApplicationApi::handle( array( 'layouts', '6', 'zones', 'main', 'link' ), false );

        $this->assertSame( 500, http_response_code(), $result['content'] );
    }

    public function testTheMainLanguageOfThePublishedLayoutNoLongerCountsAfterTheDraftChangedIt()
    {
        self::draftInEnglish();
        $this->giveEditLimitedTo( array( 'ger-DE' ) );
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_GET = array( 'language' => 'ger-DE' );
        $result = expLayoutsUIApplicationApi::handle( array( 'layouts', '6', 'zones', 'main', 'link' ), false );

        $this->assertSame( 409, http_response_code(), $result['content'] );
        $this->assertSame( 'structure_in_translation', self::reason( $result ) );
        $this->assertNothingWritten();
    }

    public function testAChangeOfNoSingleLanguageNeedsEditWithoutLimitation()
    {
        $this->giveEditLimitedTo( array( 'ger-DE', 'eng-GB', 'fre-FR' ) );
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array( 'identifier' => 'x', 'layout_type' => '1_column' );
        $result = expLayoutsUIApplicationApi::handle( array( 'transfer', 'import' ), false );

        $this->assertSame( 403, http_response_code() );
        $this->assertSame( 'language_access_denied', self::reason( $result ) );
        $this->assertNothingWritten();
    }

    public function testTheLanguageOfTheAddressAndOfTheBodyMustAgree()
    {
        $this->giveEditAndToken();
        $_SERVER['REQUEST_METHOD'] = 'DELETE';
        $_GET = array( 'language' => 'ger-DE' );
        $_POST = array( 'language' => 'fre-FR' );
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7' ), false );

        $this->assertSame( 400, http_response_code() );
        $this->assertSame( 'language_conflict', self::reason( $result ) );
        $this->assertNothingWritten();
    }

    public function testATranslationRouteTakesNoOtherLanguageBesideItsOwn()
    {
        $this->giveEditLimitedTo( array( 'eng-GB' ) );
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_GET = array( 'language' => 'fre-FR' );
        $_POST = array( 'values' => array( 'title' => 'Hello' ) );
        $result = expLayoutsUIApplicationApi::handle( array( 'blocks', '7', 'translations', 'eng-GB' ), false );

        $this->assertSame( 400, http_response_code() );
        $this->assertSame( 'language_conflict', self::reason( $result ) );
        $this->assertNothingWritten();
    }

    // ---------------------------------------------------------------- changes that reach into a second layout

    /** Beside layouts 5 and 6: layout 10, a draft in English, with block 11. */
    protected static function englishLayoutBeside(): void
    {
        $layouts = expLayoutsLayout::$returns['fetch'];
        expLayoutsLayout::$returns['fetch'] = function ( $id ) use ( $layouts ) {
            if ( (int)$id === 10 )
                return new BlockTranslationsTestLayout( array( 'id' => 10, 'status' => 1, 'identifier' => 'l10', 'main_language_code' => 'eng-GB' ) );
            return $layouts( $id );
        };
        $blocks = expLayoutsBlock::$returns['fetch'];
        expLayoutsBlock::$returns['fetch'] = function ( $id ) use ( $blocks ) {
            if ( (int)$id === 11 )
                return new expLayoutsBlock( array( 'id' => 11, 'layout_id' => 10, 'zone_id' => 12, 'status' => 1, 'definition_identifier' => 'columns' ) );
            return $blocks( $id );
        };
    }

    /** Changes addressed to the German layout 5 whose body places a block in the English layout 10. */
    public static function crossLayoutRoutes(): array
    {
        return array(
            'move a block into a zone of another layout' => array( array( 'blocks', '7', 'move' ), array( 'layout_id' => 10, 'zone_identifier' => 'main' ) ),
            'move a block under a block of another layout' => array( array( 'blocks', '7', 'move' ), array( 'parent_block_id' => 11 ) ),
            'copy a block under a block of another layout' => array( array( 'blocks', '7', 'copy' ), array( 'parent_block_id' => 11 ) ),
            'add a block under a block of another layout' => array( array( 'blocks' ), array( 'layout_id' => 5, 'zone_identifier' => 'main', 'definition_identifier' => 'hero', 'parent_block_id' => 11 ) ),
            'add a block to a layout under a block of another' => array( array( 'layouts', '5', 'blocks' ), array( 'zone_identifier' => 'main', 'definition_identifier' => 'hero', 'parent_block_id' => 11 ) ),
        );
    }

    #[DataProvider( 'crossLayoutRoutes' )]
    public function testAnEditorOfOneLayoutLanguageChangesNoOtherLayoutThroughTheBody( array $parts, array $data )
    {
        self::englishLayoutBeside();
        $this->giveEditLimitedTo( array( 'ger-DE' ) );
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $data;
        $result = expLayoutsUIApplicationApi::handle( $parts, false );

        $this->assertSame( 403, http_response_code(), $result['content'] );
        $this->assertSame( 'language_access_denied', self::reason( $result ) );
        $this->assertStringContainsString( 'eng-GB', self::body( $result )['message'] );
        $this->assertNothingWritten();
    }

    #[DataProvider( 'crossLayoutRoutes' )]
    public function testTheMainLanguageMustBeThatOfEveryLayoutAChangeReaches( array $parts, array $data )
    {
        self::englishLayoutBeside();
        $this->giveEditAndToken();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_GET = array( 'language' => 'ger-DE' );
        $_POST = $data;
        $result = expLayoutsUIApplicationApi::handle( $parts, false );

        $this->assertSame( 409, http_response_code(), $result['content'] );
        $this->assertSame( 'structure_in_translation', self::reason( $result ) );
        $this->assertNothingWritten();
    }

    // ---------------------------------------------------------------- target parameters that are not one value

    /** Changes whose body names the target layout or parent block as a list: the handlers would read it as 1. */
    public static function listTargetRoutes(): array
    {
        return array(
            'move into a zone of a layout given as a list' => array( array( 'blocks', '7', 'move' ), array( 'layout_id' => array( 10 ), 'zone_identifier' => 'main' ) ),
            'move under a parent block given as a list' => array( array( 'blocks', '7', 'move' ), array( 'parent_block_id' => array( 11 ) ) ),
            'copy under a parent block given as a list' => array( array( 'blocks', '7', 'copy' ), array( 'parent_block_id' => array( 11 ) ) ),
            'add a block to a layout given as a list' => array( array( 'blocks' ), array( 'layout_id' => array( 10 ), 'zone_identifier' => 'main', 'definition_identifier' => 'hero' ) ),
            'add a block under a parent block given as a list' => array( array( 'blocks' ), array( 'layout_id' => 5, 'zone_identifier' => 'main', 'definition_identifier' => 'hero', 'parent_block_id' => array( 11 ) ) ),
            'add a block to a layout under a parent block given as a list' => array( array( 'layouts', '5', 'blocks' ), array( 'zone_identifier' => 'main', 'definition_identifier' => 'hero', 'parent_block_id' => array( 11 ) ) ),
        );
    }

    #[DataProvider( 'listTargetRoutes' )]
    public function testATargetGivenAsAListIsRefusedBeforeTheLanguageRight( array $parts, array $data )
    {
        self::englishLayoutBeside();
        $this->giveEditLimitedTo( array( 'ger-DE' ) );
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $data;
        $result = expLayoutsUIApplicationApi::handle( $parts, false );

        $this->assertSame( 400, http_response_code(), $result['content'] );
        $this->assertSame( 'invalid_parameter', self::reason( $result ) );
        $this->assertNothingWritten();
    }

    #[DataProvider( 'listTargetRoutes' )]
    public function testATargetGivenAsAListIsRefusedInTheMainLanguageAsWell( array $parts, array $data )
    {
        self::englishLayoutBeside();
        $this->giveEditAndToken();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_GET = array( 'language' => 'ger-DE' );
        $_POST = $data;
        $result = expLayoutsUIApplicationApi::handle( $parts, false );

        $this->assertSame( 400, http_response_code(), $result['content'] );
        $this->assertSame( 'invalid_parameter', self::reason( $result ) );
        $this->assertNothingWritten();
    }

    // ---------------------------------------------------------------- changes across layouts that are allowed

    /** Beside layouts 5 and 6: layout 15, a second German draft, with block 16. */
    protected static function germanLayoutBeside(): void
    {
        $layouts = expLayoutsLayout::$returns['fetch'];
        expLayoutsLayout::$returns['fetch'] = function ( $id ) use ( $layouts ) {
            if ( (int)$id === 15 )
                return new BlockTranslationsTestLayout( array( 'id' => 15, 'status' => 1, 'identifier' => 'l15', 'main_language_code' => 'ger-DE' ) );
            return $layouts( $id );
        };
        $blocks = expLayoutsBlock::$returns['fetch'];
        expLayoutsBlock::$returns['fetch'] = function ( $id ) use ( $blocks ) {
            if ( (int)$id === 16 )
                return new expLayoutsBlock( array( 'id' => 16, 'layout_id' => 15, 'zone_id' => 17, 'status' => 1, 'definition_identifier' => 'columns' ) );
            return $blocks( $id );
        };
    }

    /** Changes addressed to the German layout 5 whose body places a block in the German layout 15. */
    public static function germanCrossLayoutRoutes(): array
    {
        return array(
            'move a block into a zone of another layout' => array( array( 'blocks', '7', 'move' ), array( 'layout_id' => 15, 'zone_identifier' => 'main' ) ),
            'move a block under a block of another layout' => array( array( 'blocks', '7', 'move' ), array( 'parent_block_id' => 16 ) ),
            'copy a block under a block of another layout' => array( array( 'blocks', '7', 'copy' ), array( 'parent_block_id' => 16 ) ),
            'add a block under a block of another layout' => array( array( 'blocks' ), array( 'layout_id' => 5, 'zone_identifier' => 'main', 'definition_identifier' => 'hero', 'parent_block_id' => 16 ) ),
            'add a block to a layout under a block of another' => array( array( 'layouts', '5', 'blocks' ), array( 'zone_identifier' => 'main', 'definition_identifier' => 'hero', 'parent_block_id' => 16 ) ),
        );
    }

    #[DataProvider( 'germanCrossLayoutRoutes' )]
    public function testAnEditorOfOneLanguageReachesEveryLayoutInThatLanguage( array $parts, array $data )
    {
        self::germanLayoutBeside();
        $this->giveEditLimitedTo( array( 'ger-DE' ) );
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $data;
        $result = expLayoutsUIApplicationApi::handle( $parts, false );

        // Past the guards the route reaches the stand-ins, which may fail like a lost connection.
        $this->assertNotContains( http_response_code(), array( 400, 403, 409 ), $result['content'] );
        $this->assertSame( '', self::reason( $result ), $result['content'] );
    }

    #[DataProvider( 'crossLayoutRoutes' )]
    public function testAnEditorWithoutTheLimitationReachesLayoutsOfEveryLanguage( array $parts, array $data )
    {
        self::englishLayoutBeside();
        $this->giveEditAndToken();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $data;
        $result = expLayoutsUIApplicationApi::handle( $parts, false );

        $this->assertNotContains( http_response_code(), array( 400, 403, 409 ), $result['content'] );
        $this->assertSame( '', self::reason( $result ), $result['content'] );
    }

    // ---------------------------------------------------------------- an item addressed through a collection

    /**
     * Collection 3 belongs to block 7 of the German layout 5 and holds item 4; collection 13 belongs to block 11 of the
     * English layout 10 and holds item 14.
     */
    protected static function collectionsInBothLayouts(): void
    {
        self::englishLayoutBeside();
        expLayoutsCollection::$returns['definition'] = array( 'class_name' => 'expLayoutsCollection' );
        expLayoutsCollectionItem::$returns['definition'] = array( 'class_name' => 'expLayoutsCollectionItem' );
        $collections = array(
            3 => new expLayoutsCollection( array( 'id' => 3, 'block_id' => 7 ) ),
            13 => new expLayoutsCollection( array( 'id' => 13, 'block_id' => 11 ) ),
        );
        $items = array(
            4 => new expLayoutsCollectionItem( array( 'id' => 4, 'collection_id' => 3 ) ),
            14 => new expLayoutsCollectionItem( array( 'id' => 14, 'collection_id' => 13 ) ),
        );
        expLayoutsCollection::$returns['fetch'] = function ( $id ) use ( $collections ) {
            return isset( $collections[(int)$id] ) ? $collections[(int)$id] : null;
        };
        expLayoutsCollectionItem::$returns['fetch'] = function ( $id ) use ( $items ) {
            return isset( $items[(int)$id] ) ? $items[(int)$id] : null;
        };
        eZPersistentObject::$answer = function ( $definition, $conditions ) use ( $collections, $items ) {
            $id = (int)$conditions['id'];
            $list = $definition['class_name'] === 'expLayoutsCollection' ? $collections : $items;
            return isset( $list[$id] ) ? $list[$id] : null;
        };
    }

    public static function itemRequests(): array
    {
        return array(
            'read' => array( 'GET', array() ),
            'change' => array( 'PUT', array( 'value_id' => 99 ) ),
            'remove' => array( 'DELETE', array() ),
        );
    }

    #[DataProvider( 'itemRequests' )]
    public function testAnItemOfAnotherCollectionIsNotFoundThroughThisOne( string $method, array $data )
    {
        self::collectionsInBothLayouts();
        $this->giveEditLimitedTo( array( 'ger-DE' ) );
        $_SERVER['REQUEST_METHOD'] = $method;
        $_POST = $data;
        $result = expLayoutsUIApplicationApi::handle( array( 'collections', '3', 'items', '14' ), false );

        $this->assertSame( 404, http_response_code(), $result['content'] );
        $this->assertSame( 'Item does not belong to this collection.', self::body( $result )['error'] );
        $this->assertNothingWritten();
    }

    public function testAnItemOfThisCollectionIsRemovedThroughIt()
    {
        self::collectionsInBothLayouts();
        $this->giveEditLimitedTo( array( 'ger-DE' ) );
        $_SERVER['REQUEST_METHOD'] = 'DELETE';
        $result = expLayoutsUIApplicationApi::handle( array( 'collections', '3', 'items', '4' ), false );

        self::assertAnsweredOk( $result );
        $this->assertSame( array( 'deleted' => 4 ), self::body( $result ) );
        $this->assertSame( array( 'DELETE FROM explayouts_collection_item WHERE id = 4' ), eZDB::$statements );
    }

    public function testAnItemAddressedByItselfIsCheckedInTheLanguageOfItsOwnLayout()
    {
        self::collectionsInBothLayouts();
        $this->giveEditLimitedTo( array( 'ger-DE' ) );
        $_SERVER['REQUEST_METHOD'] = 'DELETE';
        $result = expLayoutsUIApplicationApi::handle( array( 'collections', 'items', '14' ), false );

        $this->assertSame( 403, http_response_code(), $result['content'] );
        $this->assertSame( 'language_access_denied', self::reason( $result ) );
        $this->assertStringContainsString( 'eng-GB', self::body( $result )['message'] );
        $this->assertNothingWritten();
    }
}

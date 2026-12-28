<?php
/**
 * The JSON API of the layouts editor (app/api/...). Reading needs explayouts_ui_api/read, every change also
 * explayouts_ui_api/edit and, with the form token switched on, the token.
 *
 * Translations of a layout into a language other than its main language:
 *   GET      blocks/:id/translations/:language          translatable fields: main text, translation, status
 *                                                       (complete, outdated, missing; null for an empty main text)
 *   PUT      blocks/:id/translations/:language          {"values": {"title": "...", "items.title": ["...", ...]}}
 *   POST|PUT blocks/:id/translations/:language/confirm  {"names": ["title", ...]}
 *   GET      layouts/:id/translation-status             status of every other content language of the site
 * Any other change that carries a `language` (query or body) other than the main language of the layout it
 * addresses is refused with 409 (structure_in_translation): structure is changed in the main language only.
 * The edit policy may be limited by Language (expLayoutsLanguageAccess): a translation needs the right to its
 * language, a change of structure the right to the main language of the edited layout (its draft's) and of every
 * layout the body places a block in (layout_id of a move, the layout of a parent_block_id), and a change
 * that addresses no layout a policy without the limitation; refused with 403 (language_access_denied). A query and a
 * body naming different languages are refused with 400 (language_conflict), a layout_id or parent_block_id that is
 * not a single value with 400 (invalid_parameter).
 */
class expLayoutsUIApplicationApi
{
    /**
     * The layout a request of the editor is about: layouts/<id>/..., the layout of blocks/<id>/... (also the block
     * forms below app/, eng/blocks/<id>/form), or ?layout=<id> (the block types, which the editor asks for with the
     * layout it opens). 0 when the request names none.
     *
     * @param array $parts the path below app/api/, or below app/
     * @param array $query the query of the request ($_GET)
     * @return int
     */
    public static function layoutIdOfRequest( array $parts, array $query = array() )
    {
        $layoutsIndex = array_search( 'layouts', $parts, true );
        if ( $layoutsIndex !== false && isset( $parts[$layoutsIndex + 1] ) && ctype_digit( (string)$parts[$layoutsIndex + 1] ) )
            return (int)$parts[$layoutsIndex + 1];

        $blocksIndex = array_search( 'blocks', $parts, true );
        if ( $blocksIndex !== false && isset( $parts[$blocksIndex + 1] ) && ctype_digit( (string)$parts[$blocksIndex + 1] ) )
        {
            $block = expLayoutsBlock::fetch( (int)$parts[$blocksIndex + 1] );
            if ( is_object( $block ) && (int)$block->attribute( 'layout_id' ) > 0 )
                return (int)$block->attribute( 'layout_id' );
        }

        if ( isset( $query['layout'] ) && is_scalar( $query['layout'] ) && ctype_digit( (string)$query['layout'] ) )
            return (int)$query['layout'];

        return 0;
    }

    /**
     * The parts of the editor's path below app/ that tell which layout a request is about (layoutIdOfRequest()):
     * below app/api/ for the API, below app/ for the block forms (eng/blocks/<id>/form, ...); none for the editor's
     * page itself.
     *
     * @param string $appPath the path below app/ (api/layouts/7, eng/blocks/41/form, '')
     * @return array
     */
    public static function requestParts( $appPath )
    {
        $appPath = (string)$appPath;
        if ( $appPath === '' )
            return array();
        return explode( '/', strpos( $appPath, 'api/' ) === 0 ? substr( $appPath, 4 ) : $appPath );
    }

    /**
     * The siteaccess whose block settings the editor reads for a request (expLayoutsBlockHandlerFactory::
     * useSiteAccess()): the site of the layout the request is about, so an administration that serves several sites
     * offers each layout the view types of its own site (se7enxweb/exponential#364); the preview siteaccess of the
     * administration for a request about no layout, or with an explayouts that cannot tell a layout's site.
     *
     * @param array $parts the path below app/api/, empty for the editor's page
     * @param array $query the query of the request ($_GET)
     * @return string|false
     */
    public static function previewSiteAccessOfRequest( array $parts, array $query = array() )
    {
        $layoutId = empty( $parts ) ? 0 : self::layoutIdOfRequest( $parts, $query );
        if ( $layoutId > 0 && method_exists( 'expLayoutsPreviewSiteAccess', 'resolveForLayout' ) )
            return expLayoutsPreviewSiteAccess::resolveForLayout( $layoutId );
        return expLayoutsPreviewSiteAccess::resolve();
    }

    /**
     * @param array     $parts            the path below app/api/
     * @param bool|null $showErrorDetails whether a 500 answer may carry the error's message, file and line: true
     *                                    only when debug output is on for the request. The view switches debug
     *                                    output off before it calls handle(), so it asks first and passes the
     *                                    answer; null asks eZDebug here.
     */
    public static function handle( $parts, $showErrorDetails = null )
    {
        if ( $showErrorDetails === null )
            $showErrorDetails = eZDebug::isDebugEnabled();
        $showErrorDetails = (bool)$showErrorDetails;
        eZDebug::updateSettings( array( 'debug-enabled' => false ) );
        eZDebug::setHandleType( eZDebug::HANDLE_NONE );
        header( 'Content-Type: application/json' );

        $refusal = self::checkFormToken();
        if ( $refusal !== null )
            return $refusal;

        $refusal = self::checkEditAccess();
        if ( $refusal !== null )
            return $refusal;

        try
        {
            $refusal = self::refuseTargetThatIsNoSingleValue();
            if ( $refusal !== null )
                return $refusal;
            $refusal = self::refuseStructureInTranslation( $parts );
            if ( $refusal !== null )
                return $refusal;
            $refusal = self::refuseStructureWithoutLanguageRight( $parts );
            if ( $refusal !== null )
                return $refusal;

            $resource = isset( $parts[0] ) ? $parts[0] : '';

            if ( $resource === 'config' )
                return self::handleConfig( array_slice( $parts, 1 ) );

            $layoutsIndex = array_search( 'layouts', $parts );
            $blocksIndex = array_search( 'blocks', $parts );

            if ( $layoutsIndex !== false )
            {
                $layoutSegment = isset( $parts[$layoutsIndex + 1] ) ? $parts[$layoutsIndex + 1] : '';
                if ( $layoutSegment === 'shared' )
                    return self::handleSharedLayouts();

                $subResource = isset( $parts[$layoutsIndex + 2] ) ? $parts[$layoutsIndex + 2] : '';
                if ( $subResource === 'blocks' )
                    return self::handleBlocks( $parts, $layoutsIndex );
                if ( $subResource === 'zones' )
                    return self::handleZones( $parts, $layoutsIndex );
                if ( $subResource === 'versions' )
                    return self::handleHistory( (int)$layoutSegment, array_slice( $parts, $layoutsIndex + 3 ) );

                return self::handleLayouts( $parts, $layoutsIndex );
            }

            if ( $blocksIndex !== false )
            {
                return self::handleBlock( $parts, $blocksIndex );
            }

            if ( $resource === 'rules' )
                return self::handleRules( array_slice( $parts, 1 ) );

            if ( $resource === 'mappings' )
                return self::handleMappings( array_slice( $parts, 1 ) );

            if ( $resource === 'transfer' )
                return self::handleTransfer( array_slice( $parts, 1 ) );

            if ( $resource === 'collections' )
                return self::handleCollections( array_slice( $parts, 1 ) );

            if ( $resource === 'content_browser' )
                return self::handleContentBrowser( array_slice( $parts, 1 ) );

            if ( $resource === 'forms' )
                return self::handleForms( array_slice( $parts, 1 ) );

            if ( $resource === 'parameters' )
                return self::handleParameters( array_slice( $parts, 1 ) );

            if ( $resource === 'versions' )
                return self::handleVersions( array_slice( $parts, 1 ) );

            if ( $resource === 'share' )
                return self::handleShare( array_slice( $parts, 1 ) );

            return self::response( array( 'error' => 'Unknown resource.' ), 404 );
        }
        catch ( Throwable $e )
        {
            $server = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '?';
            $uri = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '';
            eZLog::write( 'expLayoutsUIApplicationApi fatal (' . $server . ' ' . $uri . '): ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() . "\n" . $e->getTraceAsString(), 'error.log' );
            // Message, file and line are in the log above. The client gets them only
            // with debug output on: they carry server paths and database errors.
            $body = array( 'error' => 'Internal error' );
            if ( $showErrorDetails )
                $body['details'] = $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine();
            return self::response( $body, 500 );
        }
    }

    /**
     * Which group of layouts a list is about: 'site' (default), 'admin', 'mail' or 'all'.
     * The admin and the mail layouts are groups of their own in the editor: only listed
     * when asked for, so the site's layout list never shows them and the other way round.
     */
    protected static function requestedGroup()
    {
        $group = isset( $_GET['group'] ) && is_string( $_GET['group'] ) ? $_GET['group'] : 'site';
        return in_array( $group, array( 'site', 'admin', 'mail', 'all' ), true ) ? $group : 'site';
    }

    /**
     * The group of the lists the editor shows for the layout it opens (block types, layout types, shared layouts):
     * the mail group when ?layout=<id> names a mail layout, whatever else the request says, so a mail layout is never
     * offered web blocks; else requestedGroup().
     */
    protected static function editorGroup()
    {
        $layoutId = isset( $_GET['layout'] ) && is_scalar( $_GET['layout'] ) && ctype_digit( (string)$_GET['layout'] ) ? (int)$_GET['layout'] : 0;
        if ( $layoutId > 0 && self::layoutGroupOfId( $layoutId ) === 'mail' )
            return 'mail';
        return self::requestedGroup();
    }

    /** The group of a layout ('site', 'admin' or 'mail'), 'site' for one that does not exist. */
    protected static function layoutGroupOfId( $layoutId )
    {
        $layout = (int)$layoutId > 0 ? expLayoutsLayout::fetch( (int)$layoutId ) : false;
        return $layout ? (string)expLayoutsLayoutType::getGroup( $layout->attribute( 'layout_type' ) ) : 'site';
    }

    /**
     * The group the editor's page was opened for (?group=mail or admin), for the page's own requests; '' for the
     * site, the default.
     *
     * @param array $query the query of the request ($_GET)
     * @return string
     */
    public static function pageGroup( array $query )
    {
        $group = isset( $query['group'] ) && is_string( $query['group'] ) ? $query['group'] : '';
        return in_array( $group, array( 'admin', 'mail' ), true ) ? $group : '';
    }

    protected static function layoutInGroup( $layout, $group )
    {
        if ( $group === 'all' )
            return true;
        return expLayoutsLayoutType::getGroup( $layout->attribute( 'layout_type' ) ) === $group;
    }

    protected static function ruleInGroup( $rule, $group )
    {
        if ( $group === 'all' )
            return true;
        $layout = expLayoutsLayout::fetch( (int)$rule->attribute( 'layout_id' ) );
        if ( !$layout )
            return $group === 'site';
        // a rule naming a mail layout is never applied (ruleToArray(): applicable false); it is listed with the
        // site's rules, where rules are made, so it can be found and changed
        if ( $group === 'site' && expLayoutsLayoutType::getGroup( $layout->attribute( 'layout_type' ) ) === 'mail' )
            return true;
        return self::layoutInGroup( $layout, $group );
    }

    protected static function loadLayoutForApi( $service, $layoutId, $fallback = 'load' )
    {
        $published = isset( $_GET['published'] ) ? (string)$_GET['published'] : '';
        if ( $published === 'false' )
        {
            $draft = $service->loadDraft( $layoutId );
            // Opt-in for the editor: a layout without a draft answers with its published version ("published": true)
            // instead of a 404, which the browser logs as an error although "no draft" is expected. Without the
            // parameter the answer stays a 404, as callers of the upstream layouts API expect.
            if ( !$draft && isset( $_GET['fallback'] ) && $_GET['fallback'] === 'published' )
                return $service->loadPublished( $layoutId );
            return $draft;
        }
        if ( $published === 'true' )
            return $service->loadPublished( $layoutId );
        if ( $fallback === 'loadDraft' )
            return $service->loadDraft( $layoutId );
        if ( $fallback === 'loadPublished' )
            return $service->loadPublished( $layoutId );
        return $service->load( $layoutId );
    }

    protected static function handleConfig( $parts )
    {
        $sub = isset( $parts[0] ) ? $parts[0] : '';
        if ( $sub === 'layout_types' )
            return self::layoutTypes();
        if ( $sub === 'block_types' )
            return self::blockTypes();
        return self::config();
    }

    protected static function config()
    {
        return self::response( array(
            'csrf_token' => ezxFormToken::getToken(),
            'automatic_cache_clear' => true,
            'edition' => 'Open Source',
        ) );
    }

    protected static function layoutTypes()
    {
        $types = array();
        $group = self::editorGroup();
        foreach ( expLayoutsLayoutType::getAvailableTypes( $group === 'all' ? false : $group ) as $type )
        {
            $info = expLayoutsLayoutType::getTypeInfo( $type['identifier'] );
            $zones = array();
            if ( $info && is_array( $info['zones'] ) )
            {
                foreach ( $info['zones'] as $zoneId )
                {
                    $zones[] = array( 'identifier' => $zoneId, 'name' => $zoneId );
                }
            }
            $types[] = array(
                'identifier' => $info['identifier'],
                'name' => $info['name'],
                'group' => $info['group'],
                'zones' => $zones,
            );
        }
        return self::response( array( 'values' => $types, 'total' => count( $types ) ) );
    }

    /**
     * The editor's icon for each block type.
     *
     * The block_types/item template renders an <img> when a block type
     * declares an icon and falls back to a CSS font glyph when it does not.
     * The font only maps a glyph for eighteen of the forty types offered, so
     * anything left undeclared drew the font's default box - which is what
     * made the plus menu look nothing like the reference installation.
     *
     * The files are the reference installation's own icons, copied into this
     * extension's design by
     * ai/bin/one/copy_nexus_block_icons_into_explayouts_ui_api.sh. Three
     * identifiers are named differently here than upstream: video is
     * external_video, html is html_snippet, and tpl_block is twig_block.
     *
     * The base is relative to the installation's web root; blockIcon() puts
     * the root in front (rootUrl()), as the bundle uses the value as it is.
     */
    const BLOCK_ICON_BASE = '/extension/explayouts_ui_api/design/standard/images/';

    protected static function blockIconMap()
    {
        return array(
            // Basic
            'title' => 'blocks/icon-title.svg',
            'text' => 'blocks/icon-text.svg',
            'button' => 'blocks/icon-button.svg',
            'rich_text' => 'blocks/icon-rich_text.svg',
            'markdown' => 'blocks/icon-markdown.svg',
            'map' => 'blocks/icon-map.svg',
            'html' => 'blocks/icon-html_snippet.svg',
            'video' => 'blocks/icon-external_video.svg',

            // Listing
            'list' => 'blocks/icon-list.svg',
            'grid' => 'blocks/icon-grid.svg',
            'list_zigzag' => 'blocks/icon-list-zig-zag.svg',
            'list_accordion' => 'blocks/icon-list-accordion.svg',

            // Gallery
            'gallery' => 'blocks/icon-gallery.svg',
            'slider' => 'blocks/icon-slider.svg',
            'thumb_gallery' => 'blocks/icon-thumb_gallery.svg',
            'grid_gallery' => 'blocks/icon-grid_gallery.svg',
            'sushi_bar' => 'blocks/icon-sushi_bar.svg',

            // Containers
            'column' => 'blocks/icon-column.svg',
            'two_columns' => 'blocks/icon-two_columns.svg',
            'three_columns' => 'blocks/icon-three_columns.svg',
            'four_columns' => 'blocks/icon-four_columns.svg',

            // Placeholders
            'full_view' => 'blocks/icon-full_view.svg',
            'tpl_block' => 'blocks/icon-twig_block.svg',

            // Components, and the exp_component_* blocks of the same thing
            'about' => 'components/icon-component-about.svg',
            'features' => 'components/icon-component-features.svg',
            'hero' => 'components/icon-component-hero.svg',
            'lead' => 'components/icon-component-lead.svg',
            'logos' => 'components/icon-component-logos.svg',
            'quote' => 'components/icon-component-quote.svg',
            'exp_component_about' => 'components/icon-component-about.svg',
            'exp_component_features' => 'components/icon-component-features.svg',
            'exp_component_hero' => 'components/icon-component-hero.svg',
            'exp_component_lead' => 'components/icon-component-lead.svg',
            'exp_component_logos' => 'components/icon-component-logos.svg',
            'exp_component_quote' => 'components/icon-component-quote.svg',
        );
    }

    /**
     * Blocks this installation offers that the reference installation has no
     * icon for. They take the upstream generic component icon rather than a
     * borrowed one, so the menu stays legible without implying a block is
     * something it is not.
     */
    const BLOCK_ICON_FALLBACK = 'components/icon-component-generic.svg';

    protected static function blockIcon( $identifier )
    {
        $map = self::blockIconMap();
        $file = isset( $map[$identifier] ) ? $map[$identifier] : self::BLOCK_ICON_FALLBACK;
        return self::rootUrl( self::BLOCK_ICON_BASE . $file );
    }

    /**
     * A file below the installation's web root as the browser has to ask for
     * it, as the template operator ezroot('no') gives it: the web root in
     * front (an installation served from a sub path has its files there,
     * not at /extension/...), or the address of the cluster's file server
     * where one is configured. An absolute http(s) address stays as it is.
     */
    protected static function rootUrl( $path )
    {
        eZURI::transformURI( $path, true, 'relative', false );
        return $path;
    }

    /**
     * The item view types of a block definition, as identifier => label:
     * explayouts' factory's itemViewTypes() (the handler's list, then
     * ItemViewTypes[] of [BlockDefinition_<identifier>]); with an explayouts
     * that has no itemViewTypes() yet, the handler's own list.
     */
    public static function blockItemViewTypes( $definitionIdentifier )
    {
        if ( method_exists( 'expLayoutsBlockHandlerFactory', 'itemViewTypes' ) )
            return (array)expLayoutsBlockHandlerFactory::itemViewTypes( (string)$definitionIdentifier );

        $handler = expLayoutsBlockHandlerFactory::get( (string)$definitionIdentifier );
        return is_object( $handler ) && method_exists( $handler, 'getItemViewTypes' ) ? (array)$handler->getItemViewTypes() : array();
    }

    /**
     * explayouts.ini the block definitions are read from: the one explayouts'
     * factory reads (the settings of the siteaccess the editor previews in,
     * see useSiteAccess()), or the current siteaccess's.
     */
    protected static function blockSettings()
    {
        return method_exists( 'expLayoutsBlockHandlerFactory', 'settings' )
            ? expLayoutsBlockHandlerFactory::settings()
            : eZINI::instance( 'explayouts.ini' );
    }

    /**
     * The translation context of the names the editor shows for block types and their groups: the Name= of a
     * [BlockDefinition_*] section of explayouts.ini and the group names below. A name without a translation is
     * shown as configured.
     */
    const BLOCK_TYPE_NAME_CONTEXT = 'design/standard/explayouts_ui_api/block_types';

    /**
     * The name of a block type (or of a group of block types) in the interface language.
     */
    public static function blockTypeName( $name )
    {
        $name = (string)$name;
        if ( $name === '' || !class_exists( 'ezpI18n' ) )
            return $name;
        return (string)ezpI18n::tr( self::BLOCK_TYPE_NAME_CONTEXT, $name );
    }

    /**
     * The blocks the layouts of a group offer: explayouts' blocksForGroup() (mail: the blocks with a mail rendering;
     * site: without admin and mail-only blocks; admin: without mail-only blocks); 'all' every block of the settings.
     * With an explayouts that has no mail group, nothing for mail, and the site and admin lists leave out the blocks
     * whose definition says Group=admin (site) or Group=mail, as before.
     *
     * @param string $group
     * @return string[]
     */
    protected static function blockIdentifiersForGroup( $group )
    {
        if ( $group === 'all' )
            return expLayoutsBlockHandlerFactory::getAvailableBlocks();
        if ( method_exists( 'expLayoutsBlockHandlerFactory', 'blocksForGroup' ) )
            return (array)expLayoutsBlockHandlerFactory::blocksForGroup( $group );
        if ( $group === 'mail' )
            return array();

        $blockIni = self::blockSettings();
        $blocks = array();
        foreach ( expLayoutsBlockHandlerFactory::getAvailableBlocks() as $identifier )
        {
            $section = 'BlockDefinition_' . $identifier;
            $blockGroup = $blockIni->hasVariable( $section, 'Group' ) ? $blockIni->variable( $section, 'Group' ) : '';
            if ( $blockGroup === 'mail' || ( $group === 'site' && $blockGroup === 'admin' ) )
                continue;
            $blocks[] = $identifier;
        }
        return $blocks;
    }

    /**
     * The view types a block of the definition offers in a layout: in a mail layout those explayouts offers for mail
     * (mailViewTypes(): [MailBlock_<identifier>] ViewTypes[]), else $viewTypes, the definition's own.
     *
     * @param string $definitionIdentifier
     * @param array $viewTypes the view types of the definition
     * @param int $layoutId 0 for none
     * @return array
     */
    public static function viewTypesInLayout( $definitionIdentifier, array $viewTypes, $layoutId )
    {
        if ( (int)$layoutId <= 0 || !method_exists( 'expLayoutsBlockHandlerFactory', 'mailViewTypes' )
             || self::layoutGroupOfId( (int)$layoutId ) !== 'mail' )
            return $viewTypes;
        $mail = array_values( (array)expLayoutsBlockHandlerFactory::mailViewTypes( (string)$definitionIdentifier ) );
        return empty( $mail ) ? $viewTypes : $mail;
    }

    /**
     * The answer that refuses adding a block of the definition to the layout, null when it may be added: a mail
     * layout takes only blocks with a mail rendering, any other layout no mail-only block (explayouts'
     * allowedInGroup(); with an explayouts that has none, nothing is refused).
     *
     * @param string $definitionIdentifier
     * @param expLayoutsLayout $layout
     * @return array|null
     */
    public static function blockRefusal( $definitionIdentifier, $layout )
    {
        if ( !method_exists( 'expLayoutsBlockHandlerFactory', 'allowedInGroup' ) || !$layout )
            return null;
        $group = expLayoutsLayoutType::getGroup( $layout->attribute( 'layout_type' ) );
        if ( expLayoutsBlockHandlerFactory::allowedInGroup( (string)$definitionIdentifier, $group ) )
            return null;
        return self::response( array( 'error' => 'This block type is not offered in this layout.' ), 422 );
    }

    protected static function blockTypes()
    {
        $groupNames = array(
            'basic' => 'Basic',
            'components' => 'Components',
            'listing' => 'Listing',
            'gallery' => 'Gallery',
            'containers' => 'Containers',
            'placeholders' => 'Placeholders',
            'standard' => 'Standard',
        );

        $groupBlockTypes = array();
        $groups = array();
        $blockTypes = array();

        foreach ( self::blockIdentifiersForGroup( self::editorGroup() ) as $identifier )
        {
            $info = expLayoutsBlockHandlerFactory::getBlockInfo( $identifier );
            if ( !$info )
                continue;

            $category = !empty( $info['category'] ) ? (string)$info['category'] : 'standard';
            $groupName = isset( $groupNames[$category] ) ? $groupNames[$category] : ucwords( str_replace( '_', ' ', $category ) );

            if ( !isset( $groups[$category] ) )
            {
                $groups[$category] = array(
                    'identifier' => $category,
                    'name' => self::blockTypeName( $groupName ),
                    'enabled' => true,
                    'block_types' => array(),
                );
            }

            $groups[$category]['block_types'][] = (string)$identifier;
            $blockTypes[] = array(
                'identifier' => (string)$identifier,
                'name' => self::blockTypeName( $info['name'] ),
                'definition_identifier' => (string)$identifier,
                'group_name' => $category,
                'enabled' => true,
                'is_container' => !empty( $info['is_container'] ),
                'icon' => self::blockIcon( (string)$identifier ),
                'parameters' => '{}',
                'defaults' => array(),
            );
        }

        $orderedGroups = array();
        foreach ( array_keys( $groupNames ) as $category )
        {
            if ( isset( $groups[$category] ) )
                $orderedGroups[] = $groups[$category];
        }

        foreach ( $groups as $category => $group )
        {
            if ( !in_array( $category, array_keys( $groupNames ), true ) )
                $orderedGroups[] = $group;
        }

        return self::response( array(
            'block_types' => $blockTypes,
            'block_type_groups' => $orderedGroups,
        ) );
    }

    protected static function handleLayouts( $parts, $layoutsIndex = 0 )
    {
        $id = isset( $parts[$layoutsIndex + 1] ) ? (int)$parts[$layoutsIndex + 1] : 0;
        $sub = isset( $parts[$layoutsIndex + 2] ) ? $parts[$layoutsIndex + 2] : '';
        $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : 'GET';
        if ( $id > 0 && $sub === 'translation-status' )
            return self::handleTranslationStatus( $id );

        $service = new expLayoutsCoreLayoutService();

        if ( $method === 'POST' && $id === 0 )
        {
            $data = self::requestData();
            $identifier = isset( $data['identifier'] ) ? trim( $data['identifier'] ) : '';
            $name = isset( $data['name'] ) ? trim( $data['name'] ) : '';
            $layoutType = isset( $data['layout_type'] ) ? trim( $data['layout_type'] ) : '';

            if ( $layoutType === '' )
                return self::response( array( 'error' => 'Layout type is required.' ), 422 );

            if ( $identifier === '' )
                $identifier = self::slugify( $name !== '' ? $name : $layoutType );

            if ( $name === '' )
                $name = $identifier;

            $layout = $service->create( $identifier, $name, $layoutType );
            if ( $layout && isset( $data['description'] ) && is_string( $data['description'] ) && trim( $data['description'] ) !== '' )
                $layout = $service->update( (int)$layout->attribute( 'id' ), array( 'description' => trim( $data['description'] ) ) );
            return self::response( self::layoutToArray( $layout ), 201 );
        }

        if ( $id > 0 && $sub === 'publish' && $method === 'POST' )
        {
            $layout = $service->publish( $id );
            if ( !$layout )
                return self::response( array( 'error' => 'Layout not found or could not be published.' ), 404 );
            return self::response( self::layoutToArray( $layout ) );
        }

        if ( $id > 0 && $sub === 'draft' && $method === 'DELETE' )
        {
            $layout = $service->discard( $id );
            return self::response( self::layoutToArray( $layout ), 200 );
        }

        if ( $id > 0 && $sub === 'draft' && $method === 'POST' )
        {
            $layout = $service->createDraft( $id );
            if ( !$layout )
                return self::response( array( 'error' => 'Layout not found.' ), 404 );
            return self::response( self::layoutToArray( $layout ), 201 );
        }

        // the name and the description, from the dialog of the header (layouts/:id/form/edit)
        if ( $id > 0 && $sub === '' && in_array( $method, array( 'POST', 'PUT', 'PATCH' ), true ) )
        {
            $data = array_intersect_key( self::requestData(), array( 'name' => 1, 'description' => 1 ) );
            $data = array_map( 'trim', array_filter( $data, 'is_string' ) );
            $draft = $data ? self::loadLayoutForApi( $service, $id, 'loadDraft' ) : null;
            if ( $data && ( !$draft || (int)$draft->attribute( 'status' ) !== 1 ) )
                return self::response( array( 'error' => 'Layout not found.' ), 404 );
            if ( isset( $data['name'] ) && $data['name'] === '' )
                return self::response( array( 'error' => 'Name is required.' ), 422 );
            if ( $draft )
                return self::response( self::layoutToArray( $service->update( (int)$draft->attribute( 'id' ), $data ) ) );
        }

        if ( $id > 0 )
        {
            $layout = self::loadLayoutForApi( $service, $id );
            return self::response( $layout ? self::layoutToArray( $layout ) : array( 'error' => 'Layout not found.' ), $layout ? 200 : 404 );
        }

        $group = self::requestedGroup();
        $layouts = array();
        foreach ( $service->listAll() as $candidate )
        {
            if ( self::layoutInGroup( $candidate, $group ) )
                $layouts[] = $candidate;
        }
        return self::response( array( 'values' => array_map( array( __CLASS__, 'layoutToArray' ), $layouts ), 'total' => count( $layouts ) ) );
    }

    /**
     * GET layouts/shared - the layouts a zone may be linked to.
     *
     * Only published shared layouts: a zone links to shared content that is
     * live, never to somebody's unpublished draft of it.
     */
    protected static function handleSharedLayouts()
    {
        // a zone of a mail layout links only to a shared mail layout (?layout=<id> of the layout the editor opens)
        $group = self::editorGroup();
        $layouts = array();
        foreach ( expLayoutsLayout::fetchShared( 2 ) as $candidate )
        {
            if ( self::layoutInGroup( $candidate, $group ) )
                $layouts[] = $candidate;
        }
        return self::response( array(
            'values' => array_map( array( __CLASS__, 'layoutToArray' ), $layouts ),
            'total' => count( $layouts ),
        ) );
    }

    /**
     * Zone-scoped routes:
     *   GET    [:locale/]layouts/:id/zones/:identifier/blocks
     *   POST   layouts/:id/zones/:identifier/link
     *   DELETE layouts/:id/zones/:identifier/link
     */
    protected static function handleZones( $parts, $layoutsIndex )
    {
        $layoutId = isset( $parts[$layoutsIndex + 1] ) ? (int)$parts[$layoutsIndex + 1] : 0;
        $zoneIdentifier = isset( $parts[$layoutsIndex + 3] ) ? trim( $parts[$layoutsIndex + 3] ) : '';
        $action = isset( $parts[$layoutsIndex + 4] ) ? $parts[$layoutsIndex + 4] : '';
        $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : 'GET';

        if ( $layoutId <= 0 || $zoneIdentifier === '' )
            return self::response( array( 'error' => 'Missing layout id or zone identifier.' ), 400 );

        $service = new expLayoutsCoreLayoutService();
        $zoneService = new expLayoutsCoreZoneService();

        if ( $action === 'blocks' && $method === 'GET' )
        {
            // The zone whose blocks are being asked for is a zone of the
            // shared layout, so it is read straight off the published row.
            // A bare array, not the usual values/total envelope: the editor
            // plucks the ids straight off this response to remember which
            // blocks belong to the linked zone.
            $layout = self::loadLayoutForApi( $service, $layoutId, 'loadPublished' );
            if ( !$layout )
                return self::response( array() );

            $zone = expLayoutsZone::fetchByLayoutAndIdentifier(
                (int)$layout->attribute( 'id' ), $zoneIdentifier, (int)$layout->attribute( 'status' ) );
            if ( !$zone )
                $zone = expLayoutsZone::fetchByLayoutAndIdentifier( (int)$layout->attribute( 'id' ), $zoneIdentifier, null );
            if ( !$zone )
                return self::response( array() );

            $blocks = self::fetchTopLevelBlocksForZone( $zone );
            return self::response( array_values( array_map( array( __CLASS__, 'blockToArray' ), $blocks ) ) );
        }

        if ( $action !== 'link' )
            return self::response( array( 'error' => 'Unknown zone action.' ), 404 );

        // Linking is an edit, so it happens on the draft like every other one.
        $layout = self::loadLayoutForApi( $service, $layoutId, 'loadDraft' );
        if ( !$layout )
            return self::response( array( 'error' => 'Layout not found.' ), 404 );

        $zone = expLayoutsZone::fetchByLayoutAndIdentifier(
            (int)$layout->attribute( 'id' ), $zoneIdentifier, (int)$layout->attribute( 'status' ) );
        if ( !$zone )
            return self::response( array( 'error' => 'Zone not found.' ), 404 );

        if ( $method === 'DELETE' )
        {
            $zone = $zoneService->unlink( (int)$zone->attribute( 'id' ) );
            return self::response( self::zoneToArray( $zone ) );
        }

        if ( $method === 'POST' || $method === 'PATCH' || $method === 'PUT' )
        {
            $data = self::requestData();
            $linkedLayoutId = isset( $data['linked_layout_id'] ) ? (int)$data['linked_layout_id'] : 0;
            $linkedZoneIdentifier = isset( $data['linked_zone_identifier'] ) ? trim( $data['linked_zone_identifier'] ) : '';

            $linked = $zoneService->link( (int)$zone->attribute( 'id' ), $linkedLayoutId, $linkedZoneIdentifier );
            if ( !$linked )
                return self::response( array( 'error' => 'Zone could not be linked to that layout zone.' ), 422 );

            return self::response( self::zoneToArray( $linked ) );
        }

        return self::response( array( 'error' => 'Unsupported method.' ), 405 );
    }

    protected static function zoneToArray( $zone )
    {
        $blockIds = array();
        foreach ( self::fetchOwnTopLevelBlocksForZone( $zone ) as $block )
            $blockIds[] = (int)$block->attribute( 'id' );

        return array(
            'identifier' => (string)$zone->attribute( 'identifier' ),
            'name' => (string)$zone->attribute( 'identifier' ),
            'layout_id' => (int)$zone->attribute( 'layout_id' ),
            'block_ids' => $blockIds,
            'allowed_block_definitions' => true,
            'linked_layout_id' => $zone->isLinked() ? self::publishedLayoutId( (int)$zone->attribute( 'linked_layout_id' ) ) : null,
            'linked_zone_identifier' => $zone->isLinked() ? (string)$zone->attribute( 'linked_zone_identifier' ) : null,
        );
    }

    protected static function handleBlocks( $parts, $layoutsIndex )
    {
        $layoutId = isset( $parts[$layoutsIndex + 1] ) ? (int)$parts[$layoutsIndex + 1] : 0;
        $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : 'GET';

        if ( $method === 'POST' )
        {
            $zone = isset( $_POST['zone_identifier'] ) ? trim( $_POST['zone_identifier'] ) : '';
            $definitionIdentifier = isset( $_POST['definition_identifier'] ) ? trim( $_POST['definition_identifier'] ) : '';

            if ( $definitionIdentifier === '' )
                return self::response( array( 'error' => 'Block type is required.' ), 422 );

            $service = new expLayoutsCoreLayoutService();
            $layout = self::loadLayoutForApi( $service, $layoutId, 'loadDraft' );
            if ( !$layout )
                return self::response( array( 'error' => 'Layout not found.' ), 404 );
            $layoutId = (int)$layout->attribute( 'id' );
            $refusal = self::blockRefusal( $definitionIdentifier, $layout );
            if ( $refusal )
                return $refusal;

            $parentBlockId = isset( $_POST['parent_block_id'] ) ? (int)$_POST['parent_block_id'] : 0;
            $parentPlaceholder = isset( $_POST['parent_placeholder'] ) ? trim( $_POST['parent_placeholder'] ) : '';

            $zoneObject = null;
            if ( $parentBlockId > 0 )
            {
                $parentBlock = expLayoutsBlock::fetch( $parentBlockId );
                if ( $parentBlock && (int)$parentBlock->attribute( 'status' ) !== (int)$layout->attribute( 'status' ) )
                    return self::publishedBlockRefusal();
                if ( $parentBlock )
                {
                    $zoneObject = expLayoutsZone::fetch( (int)$parentBlock->attribute( 'zone_id' ) );
                    $layoutId = (int)$parentBlock->attribute( 'layout_id' );
                }
            }

            if ( !$zoneObject && $zone !== '' )
            {
                $zoneObject = self::findZoneByIdentifier( $layoutId, $zone, (int)$layout->attribute( 'status' ) ) ?: null;
            }

            if ( !$zoneObject )
                return self::response( array( 'error' => 'Zone not found.' ), 404 );

            if ( $zoneObject->isLinked() )
                return self::response( array( 'error' => 'This zone is linked to a shared layout and cannot take blocks of its own.' ), 403 );

            $block = expLayoutsBlock::create(
                (int)$zoneObject->attribute( 'id' ),
                $layoutId,
                $definitionIdentifier,
                isset( $_POST['name'] ) ? trim( $_POST['name'] ) : ''
            );
            // A new block gets the first view type of its definition, as a
            // block type of the reference does; 'default' is not among the
            // view types of e.g. the gallery blocks, so their Design tab showed
            // none of them selected and the header read DEFAULT. In a mail layout the first one offered for mail.
            $blockInfo = expLayoutsBlockHandlerFactory::getBlockInfo( $definitionIdentifier );
            if ( is_array( $blockInfo ) && !empty( $blockInfo['view_types'] ) && is_array( $blockInfo['view_types'] ) )
            {
                $offered = self::viewTypesInLayout( $definitionIdentifier, $blockInfo['view_types'], $layoutId );
                $block->setAttribute( 'view_type', (string)reset( $offered ) );
            }
            $requestedPosition = isset( $_POST['parent_position'] ) ? (int)$_POST['parent_position'] : null;
            $block->setAttribute( 'position', $requestedPosition === null ? 0 : $requestedPosition );
            if ( $parentBlockId > 0 )
            {
                $block->setAttribute( 'parent_id', $parentBlockId );
                $block->setAttribute( 'placeholder', $parentPlaceholder );
            }
            $block->store();

            self::placeBlockAt( $block, $requestedPosition === null ? PHP_INT_MAX : $requestedPosition );

            return self::response( self::blockToArray( $block ), 201 );
        }

        $service = new expLayoutsCoreLayoutService();
        $layout = self::loadLayoutForApi( $service, $layoutId, 'loadDraft' );
        if ( !$layout )
            return self::response( array( 'values' => array(), 'total' => 0 ) );

        // Only the layout's own blocks. The editor asks for the blocks behind
        // a linked zone separately, against the shared layout they belong to.
        $zoneBlocks = array();
        $layoutId = (int)$layout->attribute( 'id' );
        $zones = expLayoutsZone::fetchByLayout( $layoutId, null );
        foreach ( $zones as $zone )
        {
            foreach ( self::fetchOwnTopLevelBlocksForZone( $zone ) as $block )
            {
                $zoneBlocks[] = $block;
            }
        }

        return self::response( array( 'values' => array_map( array( __CLASS__, 'blockToArray' ), $zoneBlocks ), 'total' => count( $zoneBlocks ) ) );
    }

    protected static function handleBlock( $parts, $blocksIndex )
    {
        $id = isset( $parts[$blocksIndex + 1] ) ? (int)$parts[$blocksIndex + 1] : 0;
        $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : 'GET';

        if ( $method === 'POST' && $id > 0 && !isset( $parts[$blocksIndex + 2] ) )
        {
            $data = self::requestData();
            if ( isset( $data['parent_block_id'] ) && (int)$data['parent_block_id'] === $id
                 && ( isset( $data['definition_identifier'] ) || isset( $data['block_type'] ) ) )
            {
                $id = 0;
            }
        }

        if ( $method === 'POST' && $id === 0 )
        {
            $data = self::requestData();
            $layoutId = isset( $data['layout_id'] ) ? (int)$data['layout_id'] : 0;
            $zoneIdentifier = isset( $data['zone_identifier'] ) ? trim( $data['zone_identifier'] ) : '';
            $definitionIdentifier = isset( $data['definition_identifier'] ) ? trim( $data['definition_identifier'] ) : '';

            if ( $layoutId === 0 || $zoneIdentifier === '' || $definitionIdentifier === '' )
                return self::response( array( 'error' => 'Missing required block fields.' ), 422 );

            $service = new expLayoutsCoreLayoutService();
            $layout = self::loadLayoutForApi( $service, $layoutId, 'loadDraft' );
            if ( !$layout )
                return self::response( array( 'error' => 'Layout not found.' ), 404 );
            $layoutId = (int)$layout->attribute( 'id' );
            $refusal = self::blockRefusal( $definitionIdentifier, $layout );
            if ( $refusal )
                return $refusal;

            $zoneObject = self::findZoneByIdentifier( $layoutId, $zoneIdentifier, (int)$layout->attribute( 'status' ) ) ?: null;
            if ( !$zoneObject )
                return self::response( array( 'error' => 'Zone not found.' ), 404 );

            if ( $zoneObject->isLinked() )
                return self::response( array( 'error' => 'This zone is linked to a shared layout and cannot take blocks of its own.' ), 403 );

            $parentBlockId = isset( $data['parent_block_id'] ) ? (int)$data['parent_block_id'] : 0;
            $parentPlaceholder = isset( $data['parent_placeholder'] ) ? trim( $data['parent_placeholder'] ) : '';

            if ( $parentBlockId > 0 )
            {
                $parentBlock = expLayoutsBlock::fetch( $parentBlockId );
                if ( $parentBlock && (int)$parentBlock->attribute( 'status' ) !== (int)$layout->attribute( 'status' ) )
                    return self::publishedBlockRefusal();
                if ( $parentBlock )
                {
                    $zoneObject = expLayoutsZone::fetch( (int)$parentBlock->attribute( 'zone_id' ) );
                    $layoutId = (int)$parentBlock->attribute( 'layout_id' );
                }
            }

            $block = expLayoutsBlock::create(
                $zoneObject ? (int)$zoneObject->attribute( 'id' ) : 0,
                $layoutId,
                $definitionIdentifier,
                isset( $data['name'] ) ? trim( $data['name'] ) : ''
            );
            // the first view type of its definition (in a mail layout, the first offered for mail), as in handleBlocks()
            $blockInfo = expLayoutsBlockHandlerFactory::getBlockInfo( $definitionIdentifier );
            if ( is_array( $blockInfo ) && !empty( $blockInfo['view_types'] ) && is_array( $blockInfo['view_types'] ) )
            {
                $offered = self::viewTypesInLayout( $definitionIdentifier, $blockInfo['view_types'], $layoutId );
                $block->setAttribute( 'view_type', (string)reset( $offered ) );
            }
            $requestedPosition = isset( $data['parent_position'] ) ? (int)$data['parent_position'] : null;
            $block->setAttribute( 'status', (int)$layout->attribute( 'status' ) );
            $block->setAttribute( 'position', $requestedPosition === null ? 0 : $requestedPosition );
            if ( $parentBlockId > 0 )
            {
                $block->setAttribute( 'parent_id', $parentBlockId );
                $block->setAttribute( 'placeholder', $parentPlaceholder );
            }
            $block->store();

            self::placeBlockAt( $block, $requestedPosition === null ? PHP_INT_MAX : $requestedPosition );

            self::saveBlockParameters( $block, isset( $data['parameters'] ) && is_array( $data['parameters'] ) ? $data['parameters'] : array() );

            return self::response( self::blockToArray( $block ), 201 );
        }

        $sub = isset( $parts[$blocksIndex + 2] ) ? $parts[$blocksIndex + 2] : '';

        // Every write addressed to one block, its collections included, is
        // for a block of a draft. A published block changes only when its
        // layout's draft is published.
        if ( $id > 0 && !in_array( $method, array( 'GET', 'HEAD', 'OPTIONS' ) ) )
        {
            $refusal = self::refuseWriteToPublishedBlock( expLayoutsBlock::fetch( $id ) );
            if ( $refusal )
                return $refusal;
        }

        if ( $id > 0 && $sub === 'translations' )
            return self::handleBlockTranslations( $id, $parts, $blocksIndex );

        if ( $id > 0 && $sub === 'collections' )
        {
            return self::handleBlockCollections( $parts, $blocksIndex );
        }

        if ( $id > 0 )
        {
            $block = expLayoutsBlock::fetch( $id );
            if ( !$block )
                return self::response( array( 'error' => 'Block not found.' ), 404 );

            if ( $method !== 'GET' && self::blockIsInherited( $block ) )
            {
                return self::response( array(
                    'error' => 'This block belongs to a shared layout and cannot be edited from a layout that links to it.',
                ), 403 );
            }

            if ( $method === 'DELETE' )
            {
                $originZoneId = (int)$block->attribute( 'zone_id' );
                $originParentId = (int)$block->attribute( 'parent_id' );
                $originPlaceholder = $block->attribute( 'placeholder' );
                $blockStatus = (int)$block->attribute( 'status' );

                self::deleteBlock( $block );
                self::compactSiblings( $originZoneId, $originParentId, $originPlaceholder, $blockStatus );

                return self::response( array( 'id' => $id ), 200 );
            }

            if ( $method === 'POST' && $sub === 'copy' )
            {
                $data = self::requestData();
                $parentBlockId = isset( $data['parent_block_id'] ) ? (int)$data['parent_block_id'] : 0;
                $parentPlaceholder = isset( $data['parent_placeholder'] ) ? trim( $data['parent_placeholder'] ) : '';

                $newZoneId = (int)$block->attribute( 'zone_id' );
                $newLayoutId = (int)$block->attribute( 'layout_id' );
                if ( $parentBlockId > 0 )
                {
                    $parentBlock = expLayoutsBlock::fetch( $parentBlockId );
                    if ( $parentBlock && (int)$parentBlock->attribute( 'status' ) !== (int)$block->attribute( 'status' ) )
                        return self::publishedBlockRefusal();
                    if ( $parentBlock )
                    {
                        $newZoneId = (int)$parentBlock->attribute( 'zone_id' );
                        $newLayoutId = (int)$parentBlock->attribute( 'layout_id' );
                    }
                }

                $requestedPosition = isset( $data['parent_position'] )
                    ? (int)$data['parent_position']
                    : (int)$block->attribute( 'position' ) + 1;

                // The whole block: parameters, collections with their items
                // and query, child blocks with theirs. Copying only the block
                // row left the copy with an empty collection.
                $blockService = new expLayoutsCoreBlockService();
                $newBlock = $blockService->copy( $block, array(
                    'zone_id' => $newZoneId,
                    'layout_id' => $newLayoutId,
                    'parent_id' => $parentBlockId,
                    'placeholder' => $parentPlaceholder,
                    'position' => $requestedPosition,
                    'status' => (int)$block->attribute( 'status' ),
                ) );
                if ( !$newBlock )
                    return self::response( array( 'error' => 'A block cannot be copied into itself.' ), 422 );

                self::placeBlockAt( $newBlock, $requestedPosition );

                return self::response( self::blockToArray( $newBlock ), 201 );
            }

            if ( $method === 'POST' && $sub === 'move' )
            {
                $data = self::requestData();

                // Remember where the block came from so the gap it leaves
                // behind can be closed once it has been stored elsewhere.
                $originZoneId = (int)$block->attribute( 'zone_id' );
                $originParentId = (int)$block->attribute( 'parent_id' );
                $originPlaceholder = $block->attribute( 'placeholder' );
                $blockStatus = (int)$block->attribute( 'status' );

                if ( isset( $data['zone_identifier'] ) && isset( $data['layout_id'] ) )
                {
                    $zone = self::findZoneByIdentifier( (int)$data['layout_id'], trim( $data['zone_identifier'] ), $blockStatus );
                    if ( $zone )
                    {
                        $block->setAttribute( 'layout_id', (int)$data['layout_id'] );
                        $block->setAttribute( 'zone_id', (int)$zone->attribute( 'id' ) );
                    }
                }

                $requestedPosition = null;
                if ( isset( $data['parent_position'] ) )
                    $requestedPosition = (int)$data['parent_position'];
                elseif ( isset( $data['position'] ) )
                    $requestedPosition = (int)$data['position'];

                if ( $requestedPosition !== null )
                    $block->setAttribute( 'position', $requestedPosition );

                if ( isset( $data['parent_block_id'] ) )
                {
                    $parentBlockId = (int)$data['parent_block_id'];
                    if ( $parentBlockId > 0 )
                    {
                        $block->setAttribute( 'parent_id', $parentBlockId );
                        $block->setAttribute( 'placeholder', isset( $data['parent_placeholder'] ) ? trim( $data['parent_placeholder'] ) : '' );

                        $parentBlock = expLayoutsBlock::fetch( $parentBlockId );
                        if ( $parentBlock && (int)$parentBlock->attribute( 'status' ) !== $blockStatus )
                            return self::publishedBlockRefusal();
                        if ( $parentBlock )
                        {
                            $block->setAttribute( 'zone_id', (int)$parentBlock->attribute( 'zone_id' ) );
                            $block->setAttribute( 'layout_id', (int)$parentBlock->attribute( 'layout_id' ) );
                        }
                    }
                    else
                    {
                        $block->setAttribute( 'parent_id', 0 );
                        $block->setAttribute( 'placeholder', '' );
                    }
                }
                else
                {
                    $block->setAttribute( 'parent_id', 0 );
                    $block->setAttribute( 'placeholder', '' );
                }

                $block->store();

                self::placeBlockAt( $block, $requestedPosition === null ? PHP_INT_MAX : $requestedPosition );

                $movedGroups = $originZoneId !== (int)$block->attribute( 'zone_id' )
                    || $originParentId !== (int)$block->attribute( 'parent_id' )
                    || self::normalizedPlaceholder( $originPlaceholder ) !== self::normalizedPlaceholder( $block->attribute( 'placeholder' ) );
                if ( $movedGroups )
                    self::compactSiblings( $originZoneId, $originParentId, $originPlaceholder, $blockStatus );

                return self::response( self::blockToArray( $block ) );
            }

            if ( in_array( $method, array( 'PUT', 'PATCH', 'POST' ) ) )
            {
                $data = self::requestData();
                // Only a view type of the block's definition (ViewTypes[]), or
                // the one it already has (a block stored as 'default' sends that
                // back with every other change). Any other value was stored as
                // given, and the frontend templates of a gallery block include
                // the template named by it.
                if ( isset( $data['view_type'] ) )
                {
                    $requestedViewType = is_string( $data['view_type'] ) ? trim( $data['view_type'] ) : '';
                    $viewTypeInfo = expLayoutsBlockHandlerFactory::getBlockInfo( (string)$block->attribute( 'definition_identifier' ) );
                    $allowedViewTypes = is_array( $viewTypeInfo ) && isset( $viewTypeInfo['view_types'] ) && is_array( $viewTypeInfo['view_types'] )
                        ? $viewTypeInfo['view_types']
                        : array( 'default' );
                    // in a mail layout only the view types offered for mail
                    $allowedViewTypes = self::viewTypesInLayout( (string)$block->attribute( 'definition_identifier' ), $allowedViewTypes,
                        (int)$block->attribute( 'layout_id' ) );
                    if ( $requestedViewType !== (string)$block->attribute( 'view_type' ) && !in_array( $requestedViewType, $allowedViewTypes, true ) )
                        return self::response( array( 'error' => 'Unknown view type for this block.' ), 400 );
                }
                // Only an item view type of the definition (the handler's list
                // and ItemViewTypes[], offered by every view type), none ('',
                // the view type's own), or the one the block already has. The
                // frontend templates include the template named by it, as they
                // do with the view type.
                if ( isset( $data['item_view_type'] ) )
                {
                    $requestedItemViewType = is_string( $data['item_view_type'] ) ? trim( $data['item_view_type'] ) : false;
                    if ( $requestedItemViewType === false
                         || ( $requestedItemViewType !== ''
                              && $requestedItemViewType !== (string)$block->attribute( 'item_view_type' )
                              && !isset( self::blockItemViewTypes( (string)$block->attribute( 'definition_identifier' ) )[$requestedItemViewType] ) ) )
                        return self::response( array( 'error' => 'Unknown item view type for this block.' ), 400 );
                }
                if ( isset( $data['name'] ) )
                    $block->setAttribute( 'name', trim( $data['name'] ) );
                if ( isset( $data['view_type'] ) )
                    $block->setAttribute( 'view_type', $requestedViewType );
                if ( isset( $data['item_view_type'] ) )
                    $block->setAttribute( 'item_view_type', $requestedItemViewType );
                $requestedPosition = isset( $data['position'] ) ? (int)$data['position'] : null;
                if ( $requestedPosition !== null )
                    $block->setAttribute( 'position', $requestedPosition );
                $block->store();

                if ( $requestedPosition !== null )
                    self::placeBlockAt( $block, $requestedPosition );

                self::saveBlockParameters( $block, isset( $data['parameters'] ) && is_array( $data['parameters'] ) ? $data['parameters'] : array() );

                if ( isset( $data['settings'] ) && is_array( $data['settings'] ) && expLayoutsUIDisplaySettings::isAvailable() )
                {
                    $error = expLayoutsUIDisplaySettings::saveBlock( $block, $data['settings'] );
                    if ( $error !== '' )
                        return self::response( array( 'error' => $error ), 422 );
                }
            }

            return self::response( self::blockToArray( $block ) );
        }

        return self::response( array( 'error' => 'Unknown block request.' ), 404 );
    }

    /**
     * The translations of one block into one language that is not the layout's main language:
     *   GET  blocks/:id/translations/:language          every translatable parameter of the block's definition with
     *                                                   its main-language text, the translation and its status
     *   PUT  blocks/:id/translations/:language          {"values": {"<name>": "<text>", "<list>.<field>": ["...", ...]}}
     *   POST blocks/:id/translations/:language/confirm  {"names": ["<name>", ...]} (PUT as well): the translations stay
     *                                                   as they are and count as current for today's main text
     * Writes need explayouts_ui_api/edit (and the form token, checked in handle()), are for blocks of a draft only,
     * and write nothing unless every name is a translatable parameter and every value has the right shape.
     */
    protected static function handleBlockTranslations( $blockId, array $parts, $blocksIndex )
    {
        $language = isset( $parts[$blocksIndex + 3] ) ? (string)$parts[$blocksIndex + 3] : '';
        $action = isset( $parts[$blocksIndex + 4] ) ? (string)$parts[$blocksIndex + 4] : '';
        $method = self::requestMethod();

        if ( $action !== '' && $action !== 'confirm' )
            return self::response( array( 'error' => 'Unknown translation request.' ), 404 );

        $allowed = $action === 'confirm' ? array( 'POST', 'PUT' ) : array( 'GET', 'HEAD', 'PUT' );
        if ( !in_array( $method, $allowed, true ) )
        {
            header( 'Allow: ' . implode( ', ', $allowed ) );
            return self::refusal( 405, 'method_not_allowed', 'This action needs ' . implode( ' or ', $allowed ) . '.', $method );
        }
        $isWrite = $method === 'POST' || $method === 'PUT';
        if ( $isWrite )
        {
            $refusal = self::checkChangeRequest( $action === 'confirm' ? array( 'POST', 'PUT' ) : array( 'PUT' ) );
            if ( $refusal !== null )
                return $refusal;
        }

        $block = expLayoutsBlock::fetch( (int)$blockId );
        if ( !$block instanceof expLayoutsBlock )
            return self::response( array( 'error' => 'Block not found.' ), 404 );
        $layout = expLayoutsLayout::fetch( (int)$block->attribute( 'layout_id' ) );
        if ( !$layout instanceof expLayoutsLayout )
            return self::response( array( 'error' => 'Layout not found.' ), 404 );

        $refusal = self::translationLanguageRefusal( $language, self::mainLanguageOf( $layout ), $method );
        if ( $refusal !== null )
            return $refusal;
        if ( $isWrite )
        {
            $requested = self::requestedLanguage();
            if ( !is_string( $requested ) || ( $requested !== '' && $requested !== $language ) )
                return self::refusal( 400, 'language_conflict', 'The request names another language than the translation it changes.', $method );
            if ( !expLayoutsLanguageAccess::canEdit( 'explayouts_ui_api', $language ) )
                return self::languageRefusal( $language, $method );
        }

        $paths = self::translatablePaths( $block );
        $blockId = (int)$block->attribute( 'id' );

        if ( $action === 'confirm' )
        {
            $data = self::requestData();
            $names = isset( $data['names'] ) ? $data['names'] : ( isset( $data['name'] ) ? array( $data['name'] ) : array() );
            if ( !is_array( $names ) || !$names )
                return self::refusal( 422, 'invalid_value', 'Name the translated parameters to confirm in "names".', $method );
            $refusal = self::untranslatableRefusal( $names, $paths, $method );
            if ( $refusal !== null )
                return $refusal;

            $confirmed = array();
            $notConfirmed = array();
            foreach ( array_values( array_unique( $names ) ) as $name )
            {
                if ( expLayoutsTranslationStatus::confirm( $blockId, $name, $language ) )
                    $confirmed[] = $name;
                else
                    $notConfirmed[] = $name;
            }
            $answer = self::blockTranslationToArray( $block, $layout, $language, $paths );
            $answer['confirmed'] = $confirmed;
            $answer['not_confirmed'] = $notConfirmed;
            return self::response( $answer );
        }

        if ( $method === 'PUT' )
        {
            $data = self::requestData();
            $values = isset( $data['values'] ) ? $data['values'] : null;
            if ( !is_array( $values ) || !$values )
                return self::refusal( 422, 'invalid_value', 'Send the translated texts in "values", by parameter name.', $method );
            $refusal = self::untranslatableRefusal( array_map( 'strval', array_keys( $values ) ), $paths, $method );
            if ( $refusal !== null )
                return $refusal;

            $prepared = array();
            foreach ( $values as $name => $value )
            {
                $stored = self::translationValue( (string)$name, $value, $blockId );
                if ( $stored === null )
                {
                    $shape = strpos( (string)$name, '.' ) === false ? 'a text' : 'a list of texts';
                    return self::refusal( 422, 'invalid_value', 'The translation of "' . $name . '" must be ' . $shape . '.', $method );
                }
                $prepared[(string)$name] = $stored;
            }

            $db = eZDB::instance();
            $db->begin();
            try
            {
                foreach ( $prepared as $name => $value )
                {
                    $hash = expLayoutsTranslationStatus::hashOf( expLayoutsTranslationStatus::mainValue( $blockId, $name ) );
                    expLayoutsBlockParameterTranslation::set( $blockId, $name, $language, $value, $hash );
                }
                $db->commit();
            }
            catch ( Throwable $e )
            {
                $db->rollback();
                throw $e;
            }
        }

        return self::response( self::blockTranslationToArray( $block, $layout, $language, $paths ) );
    }

    /**
     * GET layouts/:id/translation-status - for each content language of the site but the layout's main language, the
     * worst status of the layout's translatable fields and the fields that are not complete.
     */
    protected static function handleTranslationStatus( $layoutId )
    {
        $method = self::requestMethod();
        if ( $method !== 'GET' && $method !== 'HEAD' )
        {
            header( 'Allow: GET, HEAD' );
            return self::refusal( 405, 'method_not_allowed', 'This action needs GET.', $method );
        }

        $layout = expLayoutsLayout::fetch( (int)$layoutId );
        if ( !$layout instanceof expLayoutsLayout )
            return self::response( array( 'error' => 'Layout not found.' ), 404 );

        $main = self::mainLanguageOf( $layout );
        $languages = array();
        foreach ( eZContentLanguage::fetchList() as $contentLanguage )
        {
            $locale = (string)$contentLanguage->attribute( 'locale' );
            if ( $locale === '' || $locale === $main )
                continue;
            $status = expLayoutsTranslationStatus::layoutStatus( $layout, (int)$layout->attribute( 'status' ), $locale );
            $languages[] = array( 'language' => $locale, 'status' => $status['status'], 'fields' => $status['fields'],
                                  'editable' => expLayoutsLanguageAccess::canEdit( 'explayouts_ui_api', $locale ) );
        }

        return self::response( array(
            'layout_id' => (int)$layout->attribute( 'id' ),
            'main_language' => $main,
            'languages' => $languages,
            // what the current user may change: structure (the main language of the edited layout) and which
            // languages, null for every language
            'structure_editable' => expLayoutsLanguageAccess::canEditLayout( 'explayouts_ui_api', $layout ),
            'editable_languages' => expLayoutsLanguageAccess::editableLanguages( 'explayouts_ui_api' ),
        ) );
    }

    /**
     * Refuses a change of structure that names a language other than the layout's main language, before anything is
     * read for the change or written. Blocks, zones, collections, rules and the layout itself are changed in the main
     * language only; a translation changes translatable texts, through blocks/:id/translations. Every change but those
     * passes here: a request without a language, or with the main language of the layout it addresses, goes on. When
     * the request names a language but addresses no layout (rules, collections, imports), it is refused as well.
     *
     * @return array|null null when the request may go on, else the refusal
     */
    protected static function refuseStructureInTranslation( array $parts )
    {
        $method = self::requestMethod();
        if ( $method === 'GET' || $method === 'HEAD' || $method === 'OPTIONS' || self::isTranslationRoute( $parts ) )
            return null;

        $language = self::requestedLanguage();
        if ( $language === null )
            return self::refusal( 400, 'language_conflict', 'The address and the body of the request name different languages.', $method );
        if ( $language === '' )
            return null;

        if ( $language !== false )
        {
            // every layout the change reaches must have the named language as its main language
            $layouts = self::layoutsReachedBy( $parts );
            $inMainLanguage = $layouts !== array();
            foreach ( $layouts as $layout )
            {
                if ( $language !== expLayoutsLanguageAccess::structureLanguageOf( $layout ) )
                    $inMainLanguage = false;
            }
            if ( $inMainLanguage )
                return null;
        }

        return self::refusal( 409, 'structure_in_translation',
            'Blocks, zones, collections and rules are changed in the main language of the layout. Switch to the main language, or change only the translated texts.',
            $method );
    }

    /**
     * Refuses a change the user's edit policy does not allow in its language (expLayoutsLanguageAccess): a change of
     * a layout is a change in the main language of what is edited, a change that addresses no layout belongs to no
     * single language. Translation routes check their own language. Users whose policy has no Language limitation
     * pass without a lookup.
     *
     * @return array|null null when the request may go on, else the refusal
     */
    protected static function refuseStructureWithoutLanguageRight( array $parts )
    {
        $method = self::requestMethod();
        if ( $method === 'GET' || $method === 'HEAD' || $method === 'OPTIONS' || self::isTranslationRoute( $parts ) )
            return null;
        if ( expLayoutsLanguageAccess::editableLanguages( 'explayouts_ui_api' ) === null )
            return null;

        $layouts = self::layoutsReachedBy( $parts );
        if ( $layouts !== array() )
        {
            // a change that places a block in a second layout changes the structure of both
            foreach ( $layouts as $layout )
            {
                if ( !expLayoutsLanguageAccess::canEditLayout( 'explayouts_ui_api', $layout ) )
                    return self::languageRefusal( expLayoutsLanguageAccess::structureLanguageOf( $layout ), $method );
            }
            return null;
        }
        if ( expLayoutsLanguageAccess::canEdit( 'explayouts_ui_api', null ) )
            return null;
        return self::refusal( 403, 'language_access_denied',
            'Your right to change layouts is limited to some languages; this change belongs to no single layout language.', $method );
    }

    /**
     * Refuses a change whose body gives layout_id or parent_block_id as anything but a single value (a list, an
     * object). The handlers read both as integers, and a list reads as 1: the language checks would look at one layout
     * while the handler writes to another. Refused with 400 (invalid_parameter) before any other check.
     *
     * @return array|null null when the request may go on, else the refusal
     */
    protected static function refuseTargetThatIsNoSingleValue()
    {
        $method = self::requestMethod();
        if ( $method === 'GET' || $method === 'HEAD' || $method === 'OPTIONS' )
            return null;
        $data = self::requestData();
        foreach ( array( 'layout_id', 'parent_block_id', 'linked_layout_id', 'linked_zone_identifier', 'zone_identifier', 'definition_identifier', 'name' ) as $name )
        {
            if ( isset( $data[$name] ) && !is_scalar( $data[$name] ) )
                return self::refusal( 400, 'invalid_parameter', $name . ' must be a single number.', $method );
        }
        return null;
    }

    /** The refusal of a change in a language the user's edit policy does not name. */
    protected static function languageRefusal( $language, $method )
    {
        return self::refusal( 403, 'language_access_denied',
            'You are not allowed to change layouts in ' . $language . '. Blocks, zones and settings are changed in the main language of the layout.', $method );
    }

    /**
     * The language a change names in the query or the body: '' when neither names one, the language when one names it
     * or both name the same, null when they name different ones, false when one is not a text.
     *
     * @return string|null|false
     */
    protected static function requestedLanguage()
    {
        $named = array();
        if ( isset( $_GET['language'] ) )
            $named[] = $_GET['language'];
        $data = self::requestData();
        if ( isset( $data['language'] ) )
            $named[] = $data['language'];

        $language = '';
        foreach ( $named as $value )
        {
            if ( !is_string( $value ) )
                return false;
            if ( trim( $value ) === '' )
                continue;
            if ( $language !== '' && $language !== $value )
                return null;
            $language = $value;
        }
        return $language;
    }

    /** Whether the request goes to blocks/:id/translations, as handle() dispatches it. */
    protected static function isTranslationRoute( array $parts )
    {
        if ( array_search( 'layouts', $parts ) !== false )
            return false;
        $blocksIndex = array_search( 'blocks', $parts );
        return $blocksIndex !== false
            && isset( $parts[$blocksIndex + 2] ) && $parts[$blocksIndex + 2] === 'translations'
            && (int)( isset( $parts[$blocksIndex + 1] ) ? $parts[$blocksIndex + 1] : 0 ) > 0;
    }

    /**
     * The layout a request addresses through layouts/:id, blocks/:id, the layout_id of a new block, collections/:id or
     * collections/items/:id, else null.
     */
    protected static function layoutAddressedBy( array $parts )
    {
        $layoutId = 0;
        $layoutsIndex = array_search( 'layouts', $parts );
        $blocksIndex = array_search( 'blocks', $parts );
        if ( $layoutsIndex !== false )
            $layoutId = isset( $parts[$layoutsIndex + 1] ) ? (int)$parts[$layoutsIndex + 1] : 0;
        else if ( $blocksIndex !== false )
        {
            $blockId = isset( $parts[$blocksIndex + 1] ) ? (int)$parts[$blocksIndex + 1] : 0;
            if ( $blockId > 0 )
            {
                $block = expLayoutsBlock::fetch( $blockId );
                $layoutId = $block instanceof expLayoutsBlock ? (int)$block->attribute( 'layout_id' ) : 0;
            }
            else
            {
                $data = self::requestData();
                $layoutId = isset( $data['layout_id'] ) && is_scalar( $data['layout_id'] ) ? (int)$data['layout_id'] : 0;
            }
        }
        else if ( isset( $parts[0] ) && $parts[0] === 'collections' )
            $layoutId = self::layoutIdOfCollection( $parts );
        if ( $layoutId <= 0 )
            return null;
        $layout = expLayoutsLayout::fetch( $layoutId );
        return $layout instanceof expLayoutsLayout ? $layout : null;
    }

    /**
     * Every layout a change reaches: the one it addresses (layoutAddressedBy()) and, for a block route, the layouts the
     * body places the block in: the layout_id of a move and the layout of a parent_block_id (add, copy, move). Layouts
     * that do not exist are left out; an empty list means the change addresses no layout.
     *
     * @return expLayoutsLayout[]
     */
    protected static function layoutsReachedBy( array $parts )
    {
        $layouts = array();
        $addressed = self::layoutAddressedBy( $parts );
        if ( $addressed instanceof expLayoutsLayout )
            $layouts[(int)$addressed->attribute( 'id' )] = $addressed;
        if ( array_search( 'blocks', $parts ) === false )
            return array_values( $layouts );

        $data = self::requestData();
        $layoutIds = array();
        if ( isset( $data['layout_id'] ) && is_scalar( $data['layout_id'] ) )
            $layoutIds[] = (int)$data['layout_id'];
        if ( isset( $data['parent_block_id'] ) && is_scalar( $data['parent_block_id'] ) && (int)$data['parent_block_id'] > 0 )
        {
            $parentBlock = expLayoutsBlock::fetch( (int)$data['parent_block_id'] );
            if ( $parentBlock instanceof expLayoutsBlock )
                $layoutIds[] = (int)$parentBlock->attribute( 'layout_id' );
        }
        foreach ( $layoutIds as $layoutId )
        {
            if ( $layoutId <= 0 || isset( $layouts[$layoutId] ) )
                continue;
            $layout = expLayoutsLayout::fetch( $layoutId );
            if ( $layout instanceof expLayoutsLayout )
                $layouts[$layoutId] = $layout;
        }
        return array_values( $layouts );
    }

    /** The layout of the block a collection route (collections/:id, collections/items/:id) changes, else 0. */
    protected static function layoutIdOfCollection( array $parts )
    {
        $collectionId = 0;
        if ( isset( $parts[1] ) && $parts[1] === 'items' )
        {
            $item = isset( $parts[2] ) ? expLayoutsCollectionItem::fetch( (int)$parts[2] ) : null;
            $collectionId = is_object( $item ) ? (int)$item->attribute( 'collection_id' ) : 0;
        }
        else if ( isset( $parts[1] ) )
            $collectionId = (int)$parts[1];
        if ( $collectionId <= 0 )
            return 0;
        $collection = expLayoutsCollection::fetch( $collectionId );
        $block = is_object( $collection ) ? expLayoutsBlock::fetch( (int)$collection->attribute( 'block_id' ) ) : null;
        return is_object( $block ) ? (int)$block->attribute( 'layout_id' ) : 0;
    }

    protected static function mainLanguageOf( $layout )
    {
        return (string)$layout->mainLanguageCode();
    }

    /** The refusal of a language that cannot take a translation of the layout, or null. */
    protected static function translationLanguageRefusal( $language, $mainLanguage, $method )
    {
        if ( !expLayoutsBlockParameterTranslation::isValidLanguageCode( (string)$language ) )
            return self::refusal( 400, 'invalid_language', 'This is not a language code.', $method );
        if ( $mainLanguage === '' )
            return self::refusal( 409, 'main_language', 'The layout has no main language, so it has no translations.', $method );
        if ( $language === $mainLanguage )
            return self::refusal( 409, 'main_language', 'The main language of the layout is edited in the block itself, not as a translation.', $method );
        if ( !eZContentLanguage::fetchByLocale( $language ) )
            return self::refusal( 400, 'unknown_language', 'The site has no content language ' . $language . '.', $method );
        return null;
    }

    /** @return string[] the translatable parameters of the block's definition, list fields as "<list>.<field>" */
    protected static function translatablePaths( $block )
    {
        $info = expLayoutsBlockHandlerFactory::getBlockInfo( (string)$block->attribute( 'definition_identifier' ) );
        if ( !is_array( $info ) || !isset( $info['translatable_parameters'] ) || !is_array( $info['translatable_parameters'] ) )
            return array();
        return array_values( array_filter( $info['translatable_parameters'], 'is_string' ) );
    }

    /** The refusal when one of $names is not a translatable parameter of the block, or null. */
    protected static function untranslatableRefusal( array $names, array $paths, $method )
    {
        $refused = array();
        foreach ( $names as $name )
        {
            if ( !is_string( $name ) || !in_array( $name, $paths, true ) )
                $refused[] = is_scalar( $name ) ? (string)$name : '?';
        }
        if ( !$refused )
            return null;
        return self::refusal( 422, 'not_translatable',
            'These parameters cannot be translated for this block: ' . implode( ', ', array_unique( $refused ) ) . '. Nothing was saved.', $method );
    }

    /**
     * The stored form of a translated value: the text for a parameter, a JSON list of texts for a field of a list
     * parameter ("<list>.<field>", one entry per item in the order of the main list). Null for any other shape.
     */
    protected static function translationValue( $path, $value, $blockId )
    {
        if ( strpos( $path, '.' ) === false )
        {
            if ( $value === null )
                return '';
            return is_string( $value ) ? $value : null;
        }

        if ( $value === null || $value === '' )
            return '';
        if ( is_string( $value ) )
            $value = json_decode( $value, true );
        if ( !is_array( $value ) || array_values( $value ) !== $value )
            return null;
        foreach ( $value as $index => $item )
        {
            if ( $item === null )
                $value[$index] = '';
            else if ( !is_string( $item ) )
                return null;
        }
        $mainCount = 0;
        foreach ( preg_split( '/\r\n|\r|\n/', (string)expLayoutsTranslationStatus::mainValue( (int)$blockId, $path ) ) as $line )
        {
            if ( trim( $line ) !== '' )
                $mainCount++;
        }
        if ( count( $value ) !== $mainCount )
            return null;
        return json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    }

    /** The answer of the translation routes: each translatable field with main text, translation and status. */
    protected static function blockTranslationToArray( $block, $layout, $language, array $paths )
    {
        $blockId = (int)$block->attribute( 'id' );
        $rows = expLayoutsBlockParameterTranslation::fetchByBlockAndLanguage( $blockId, $language );
        $fields = array();
        foreach ( $paths as $path )
        {
            $main = expLayoutsTranslationStatus::mainValue( $blockId, $path );
            $row = isset( $rows[$path] ) ? $rows[$path] : null;
            $fields[] = array(
                'name' => $path,
                'main' => (string)$main,
                'value' => $row ? (string)$row->attribute( 'value' ) : '',
                'status' => expLayoutsTranslationStatus::fieldStatus( $main, $row ),
            );
        }
        return array(
            'block_id' => $blockId,
            'layout_id' => (int)$layout->attribute( 'id' ),
            'language' => (string)$language,
            'main_language' => self::mainLanguageOf( $layout ),
            'fields' => $fields,
            // whether the current user's edit policy allows this language, and which it allows (null: every language)
            'editable' => expLayoutsLanguageAccess::canEdit( 'explayouts_ui_api', (string)$language ),
            'editable_languages' => expLayoutsLanguageAccess::editableLanguages( 'explayouts_ui_api' ),
        );
    }

    protected static function handleBlockCollections( $parts, $blocksIndex )
    {
        $blockId = isset( $parts[$blocksIndex + 1] ) ? (int)$parts[$blocksIndex + 1] : 0;
        $collectionIdentifier = isset( $parts[$blocksIndex + 3] ) ? $parts[$blocksIndex + 3] : '';
        $sub = isset( $parts[$blocksIndex + 4] ) ? $parts[$blocksIndex + 4] : '';
        $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : 'GET';

        $block = expLayoutsBlock::fetch( $blockId );
        if ( !$block )
            return self::response( array( 'error' => 'Block not found.' ), 404 );

        $collection = self::getCollectionByIdentifier( $blockId, $collectionIdentifier );
        if ( !$collection )
            return self::response( array( 'error' => 'Collection not found.' ), 404 );

        $collectionId = (int)$collection->attribute( 'id' );

        if ( $sub === 'result' && $method === 'GET' )
        {
            return self::response( self::collectionResult( $collection, $block ) );
        }

        if ( $sub === 'change_type' && ( $method === 'POST' || $method === 'PATCH' ) )
        {
            $data = self::requestData();
            $collectionType = '';
            if ( isset( $data['collection_type'] ) && trim( $data['collection_type'] ) !== '' )
                $collectionType = trim( $data['collection_type'] );
            elseif ( isset( $data['new_type'] ) && trim( $data['new_type'] ) !== '' )
                $collectionType = trim( $data['new_type'] );
            elseif ( isset( $data['block_collection']['new_type'] ) && trim( $data['block_collection']['new_type'] ) !== '' )
                $collectionType = trim( $data['block_collection']['new_type'] );

            if ( $collectionType !== '' )
            {
                $oldType = (string)$collection->attribute( 'collection_type' );

                $queryType = '';
                if ( isset( $data['block_collection']['query_type'] ) && trim( $data['block_collection']['query_type'] ) !== '' )
                    $queryType = trim( $data['block_collection']['query_type'] );
                elseif ( isset( $data['query_type'] ) && trim( $data['query_type'] ) !== '' )
                    $queryType = trim( $data['query_type'] );

                $collection->setAttribute( 'collection_type', $collectionType );
                $collection->store();

                if ( $collectionType === 'dynamic' )
                {
                    if ( $queryType === '' )
                        $queryType = 'exponential_content_search';

                    $query = expLayoutsCollectionQuery::fetchByCollection( $collectionId, true );

                    if ( $oldType !== 'dynamic' || !$query || $query->attribute( 'query_type' ) !== $queryType )
                    {
                        $handler = expLayoutsQueryHandlerFactory::get( $queryType );
                        $defaultParameters = self::defaultQueryParameters( $handler );

                        if ( $query && $query->attribute( 'query_type' ) === $queryType )
                        {
                            $existing = @json_decode( (string)$query->attribute( 'parameters' ), true );
                            if ( is_array( $existing ) )
                                $defaultParameters = array_merge( $defaultParameters, $existing );
                        }

                        expLayoutsCollectionQuery::set( $collectionId, $queryType, json_encode( $defaultParameters ) );
                    }
                }
                elseif ( $oldType === 'dynamic' )
                {
                    expLayoutsCollectionQuery::removeByCollection( $collectionId );
                }
            }
            return self::response( self::collectionResult( $collection, $block ) );
        }

        if ( $sub === 'query' && ( $method === 'POST' || $method === 'PATCH' ) )
        {
            $data = self::requestData();
            if ( (string)$collection->attribute( 'collection_type' ) !== 'dynamic' )
            {
                $collection->setAttribute( 'collection_type', 'dynamic' );
            }

            $queryType = 'exponential_content_search';
            if ( isset( $data['query_type'] ) && trim( $data['query_type'] ) !== '' )
                $queryType = trim( $data['query_type'] );

            $parameters = isset( $data['parameters'] ) && is_array( $data['parameters'] ) ? $data['parameters'] : array();
            if ( isset( $data['query_edit']['parameters'] ) && is_array( $data['query_edit']['parameters'] ) )
                $parameters = $data['query_edit']['parameters'];

            $offset = isset( $data['offset'] ) ? (int)$data['offset'] : 0;
            if ( isset( $data['query_edit']['offset'] ) )
                $offset = (int)$data['query_edit']['offset'];
            $limit = isset( $data['limit'] ) ? (int)$data['limit'] : 0;
            if ( isset( $data['query_edit']['limit'] ) )
                $limit = (int)$data['query_edit']['limit'];

            $collection->setAttribute( 'offset_value', $offset );
            $collection->setAttribute( 'limit_value', $limit );
            $collection->store();

            $handler = expLayoutsQueryHandlerFactory::get( $queryType );
            $parameters = self::normalizeQueryParameters( $handler, $parameters );
            expLayoutsCollectionQuery::set( $collectionId, $queryType, json_encode( $parameters ) );

            return self::response( self::blockToArray( $block ) );
        }

        if ( $sub === 'items' )
        {
            $itemId = isset( $parts[$blocksIndex + 5] ) ? (int)$parts[$blocksIndex + 5] : 0;
            $action = isset( $parts[$blocksIndex + 6] ) ? $parts[$blocksIndex + 6] : '';
            return self::handleBlockCollectionItems( $collection, $block, $itemId, $action );
        }

        return self::response( array( 'error' => 'Unknown collection request.' ), 404 );
    }

    protected static function handleBlockCollectionItems( $collection, $block, $itemId, $action )
    {
        $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : 'GET';
        $collectionId = (int)$collection->attribute( 'id' );

        if ( $itemId > 0 )
        {
            $def = expLayoutsCollectionItem::definition();
            $item = eZPersistentObject::fetchObject( $def, null, array( 'id' => $itemId ) );
            if ( !$item instanceof expLayoutsCollectionItem )
                return self::response( array( 'error' => 'Collection item not found.' ), 404 );

            if ( $item->attribute( 'collection_id' ) != $collectionId )
                return self::response( array( 'error' => 'Item does not belong to this collection.' ), 404 );

            if ( $method === 'GET' )
                return self::response( self::resolveCollectionItem( $item, $collection ) );

            self::beforeItemsChange( $collectionId );
            if ( $method === 'PUT' )
            {
                $data = self::requestData();
                if ( isset( $data['value'] ) )
                    $item->setAttribute( 'value_id', (int)$data['value'] );
                if ( isset( $data['value_type'] ) )
                    $item->setAttribute( 'value_type', trim( $data['value_type'] ) );
                if ( isset( $data['item_type'] ) )
                    $item->setAttribute( 'item_type', trim( $data['item_type'] ) );
                $item->store();
                if ( isset( $data['position'] ) )
                    self::placeCollectionItem( $collection, $item, (int)$data['position'] );
                self::afterItemsChange( $collectionId );
                return self::response( self::resolveCollectionItem( $item, $collection ) );
            }

            if ( $method === 'DELETE' )
            {
                $item->remove();
                self::afterItemsChange( $collectionId );
                return self::response( self::collectionResult( $collection, $block ) );
            }

            return self::response( array( 'error' => 'Unsupported method.' ), 405 );
        }

        if ( $method === 'GET' )
        {
            return self::response( self::collectionResult( $collection, $block ) );
        }

        if ( $method === 'POST' )
        {
            $data = self::requestData();
            $created = array();
            self::beforeItemsChange( $collectionId );

            if ( isset( $data['items'] ) && is_array( $data['items'] ) )
            {
                foreach ( $data['items'] as $itemData )
                {
                    $valueId = isset( $itemData['value'] ) ? (int)$itemData['value'] : 0;
                    $valueType = isset( $itemData['value_type'] ) ? $itemData['value_type'] : 'ez_content';
                    $itemType = isset( $itemData['item_type'] ) ? $itemData['item_type'] : 'manual';
                    $position = isset( $itemData['position'] ) && $itemData['position'] !== '' ? (int)$itemData['position'] : null;
                    if ( $valueId <= 0 )
                        continue;

                    // Each item goes in at its position and the items from there on move down, so items added at
                    // one position (the editor sends all of them at the collection's offset) do not share it.
                    $newItem = expLayoutsCollectionItem::create( $collectionId, $valueId, $valueType, $itemType );
                    $newItem->store();
                    self::placeCollectionItem( $collection, $newItem, $position );
                    $created[] = self::resolveCollectionItem( $newItem, $collection );
                }
            }
            self::afterItemsChange( $collectionId );

            return self::response( self::collectionResult( $collection, $block ) );
        }

        if ( $method === 'DELETE' && $action === 'remove_all' )
        {
            $db = eZDB::instance();
            $db->query( 'DELETE FROM explayouts_collection_item WHERE collection_id = ' . $collectionId );
            self::afterItemsChange( $collectionId );
            return self::response( self::collectionResult( $collection, $block ) );
        }

        return self::response( array( 'error' => 'Unsupported collection items request.' ), 405 );
    }

    /**
     * The positions a collection's items take when one of them is put at $position: a new item (already stored, so
     * it is in $items) or a moved one. Answers id => position for every item.
     *
     * A manual collection is a list: the positions are its order, 0, 1, 2 ... without gaps. The item goes in at
     * $position (0 = first; past the end = last; null = last) and the items from there on move down one. Items that
     * shared a position before keep their order (position, then id) and get positions of their own.
     *
     * In a dynamic collection a manual item is pinned to a slot of the query's results, so the positions are slots
     * and gaps are kept. The item takes slot $position (null = the slot after the last one); a pinned item already
     * there moves down one, and so does the run of pinned items directly behind it, up to the first free slot.
     *
     * Adding several items at one position one after the other, last first (what the editor's "+ Add items" sends),
     * leaves them in the order they were chosen, in front of the items that were there.
     *
     * @param array $items list of array( 'id' => int, 'position' => int ), in any order
     * @param int $itemId the item that is put at $position
     * @param int|null $position
     * @param bool $pinned true for a dynamic collection
     * @return array id => position
     */
    public static function collectionItemPositions( array $items, $itemId, $position, $pinned )
    {
        $itemId = (int)$itemId;
        $others = array();
        foreach ( $items as $item )
        {
            if ( (int)$item['id'] !== $itemId )
                $others[] = array( 'id' => (int)$item['id'], 'position' => (int)$item['position'] );
        }
        usort( $others, function ( $a, $b ) {
            return $a['position'] === $b['position'] ? $a['id'] - $b['id'] : $a['position'] - $b['position'];
        } );

        $result = array();
        if ( !$pinned )
        {
            $count = count( $others );
            $at = $position === null ? $count : max( 0, min( (int)$position, $count ) );
            array_splice( $others, $at, 0, array( array( 'id' => $itemId, 'position' => $at ) ) );
            foreach ( $others as $index => $item )
                $result[$item['id']] = $index;
            return $result;
        }

        // Slots: two items in one slot (stored before this was fixed) get slots of their own, in their order.
        $slots = array();
        $next = 0;
        foreach ( $others as $item )
        {
            $slot = max( $item['position'], $next );
            $slots[$slot] = $item['id'];
            $next = $slot + 1;
        }
        $at = $position === null ? $next : max( 0, (int)$position );
        if ( isset( $slots[$at] ) )
        {
            $end = $at;
            while ( isset( $slots[$end] ) )
                $end++;
            for ( $slot = $end; $slot > $at; $slot-- )
                $slots[$slot] = $slots[$slot - 1];
        }
        $slots[$at] = $itemId;
        foreach ( $slots as $slot => $id )
            $result[$id] = $slot;
        return $result;
    }

    /**
     * The number of placeholder rows the editor draws for a block whose collection is a query on the page the layout is
     * shown on (use_current_location, or the topic of the current content): the editor shows no page, so the query finds
     * nothing there. The collection's limit, at most 12; 12 without one, as the reference editor draws them. 0 for any
     * other block.
     *
     * @param int $blockId
     * @return int
     */
    public static function contextualQueryPlaceholders( $blockId )
    {
        if ( $blockId <= 0 || !class_exists( 'expLayoutsCollection' ) || !class_exists( 'expLayoutsCollectionQuery' ) )
            return 0;
        $collection = expLayoutsCollection::fetchByBlock( (int)$blockId );
        if ( !is_object( $collection ) || (string)$collection->attribute( 'collection_type' ) !== 'dynamic' )
            return 0;
        $query = expLayoutsCollectionQuery::fetchByCollection( (int)$collection->attribute( 'id' ), true );
        $parameters = is_object( $query ) ? json_decode( (string)$query->attribute( 'parameters' ), true ) : null;
        if ( !is_array( $parameters ) || ( empty( $parameters['use_current_location'] ) && empty( $parameters['use_topic_from_current_content'] ) ) )
            return 0;
        $limit = (int)$collection->attribute( 'limit_value' );
        return $limit > 0 ? min( $limit, 12 ) : 12;
    }

    /**
     * Placeholder rows for the items a query on the current page will find (contextualQueryPlaceholders()): a grey
     * thumbnail and two grey lines each, as the reference editor draws them.
     *
     * @param int $rows
     * @return string
     */
    public static function contextualPlaceholderHtml( $rows )
    {
        $html = '<div class="contextual-placeholder" role="img" aria-label="Items of the page this layout is shown on">';
        for ( $i = 0; $i < (int)$rows; $i++ )
            $html .= '<div class="contextual-placeholder-row"><span class="image"></span><span class="lines"><span></span><span></span></span></div>';
        return $html . '</div>';
    }

    /**
     * Puts a stored item of a collection at $position (see collectionItemPositions()) and stores every item whose
     * position changes.
     */
    protected static function placeCollectionItem( $collection, $item, $position )
    {
        $collectionId = (int)$collection->attribute( 'id' );
        $itemId = (int)$item->attribute( 'id' );
        $byId = array( $itemId => $item );
        $items = array();
        foreach ( (array)expLayoutsCollectionItem::fetchByCollection( $collectionId, true ) as $stored )
        {
            $id = (int)$stored->attribute( 'id' );
            if ( $id !== $itemId )
                $byId[$id] = $stored;
            $items[] = array( 'id' => $id, 'position' => (int)$stored->attribute( 'position' ) );
        }
        $pinned = (string)$collection->attribute( 'collection_type' ) === 'dynamic';
        foreach ( self::collectionItemPositions( $items, $itemId, $position === null ? null : (int)$position, $pinned ) as $id => $newPosition )
        {
            if ( !isset( $byId[$id] ) )
                continue;
            if ( $id === $itemId || (int)$byId[$id]->attribute( 'position' ) !== $newPosition )
            {
                $byId[$id]->setAttribute( 'position', $newPosition );
                $byId[$id]->store();
            }
        }
    }

    /** The mark in the header of a block that is hidden or shown between two times only; '' for any other. */
    protected static function blockDisplayBadge( $block )
    {
        if ( !$block instanceof expLayoutsBlock || !expLayoutsUIDisplaySettings::isAvailable() )
            return '';
        $settings = expLayoutsExtraFields::ofBlock( $block );
        $state = expLayoutsUIDisplaySettings::state( $settings['config'] );
        if ( $state['visibility'] === 'visible' )
            return '';
        $text = $state['visibility'] === 'hidden' ? ezpI18n::tr( 'design/standard/explayouts_ui_api/form_display', 'Hidden' )
            : ( $state['shown'] ? ezpI18n::tr( 'design/standard/explayouts_ui_api/form_display', 'Scheduled, shown now' )
                : ezpI18n::tr( 'design/standard/explayouts_ui_api/form_display', 'Scheduled, not shown now' ) );
        return '<div class="exp-display-badge">' . htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 ) . '</div>';
    }

    public static function renderBlockHtml( $block, $placeholders = array() )
    {
        $name = (string)$block->attribute( 'name' );
        // also what a hidden block holds: it is edited here
        $prepared = expLayoutsRenderer::prepareBlock( $block, true, null, true );
        $badge = self::blockDisplayBadge( $block );
        $values = is_array( $prepared ) && isset( $prepared['values'] ) ? $prepared['values'] : array();
        $definition = (string)$block->attribute( 'definition_identifier' );

        if ( $name === '' )
        {
            // Prefer the definition's configured Name. Falling back to the
            // identifier surfaced internals in the editor - a component block
            // was labelled with a name built from its identifier.
            $blockInfo = expLayoutsBlockHandlerFactory::getBlockInfo( $definition );
            if ( is_array( $blockInfo ) && isset( $blockInfo['name'] ) && (string)$blockInfo['name'] !== ''
                 && (string)$blockInfo['name'] !== $definition )
            {
                $name = self::blockTypeName( $blockInfo['name'] );
            }
            elseif ( $definition === 'tpl_block' )
            {
                $name = self::blockTypeName( 'Template block' );
            }
            else
            {
                $name = ucwords( str_replace( '_', ' ', $definition ) );
            }
        }

        if ( is_array( $placeholders ) && !empty( $placeholders ) )
        {
            $viewType = (string)$block->attribute( 'view_type' );
            $content = '<div class="block-content container-content" style="display:flex;gap:8px;">';

            foreach ( $placeholders as $placeholder )
            {
                $identifier = htmlspecialchars( (string)$placeholder['identifier'], ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 );
                $style = '';
                if ( $definition === 'two_columns' )
                {
                    if ( $viewType === 'two_columns_66_33' )
                        $style = $identifier === 'left' ? 'flex:2' : 'flex:1';
                    elseif ( $viewType === 'two_columns_33_66' )
                        $style = $identifier === 'left' ? 'flex:1' : 'flex:2';
                    else
                        $style = 'flex:1';
                }
                else
                {
                    $style = 'flex:1';
                }

                $content .= '<div class="column-placeholder" data-placeholder="' . $identifier . '" data-receiver style="' . $style . ';"></div>';
            }

            $content .= '</div>';

            return
                '<div class="block-header">' .
                    '<div class="handle" title="Move block"><i class="material-icons">drag_handle</i></div>' .
                    '<div class="template_name">' . htmlspecialchars( $viewType, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 ) . '</div>' .
                    '<div class="name">' . htmlspecialchars( $name, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 ) . '</div>' . $badge .
                    '<div class="dropdown">' .
                        '<button class="dropdown-toggle" type="button" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">' .
                            '<i class="material-icons">more_horiz</i>' .
                        '</button>' .
                        '<ul class="dropdown-menu dropdown-menu-right">' .
                            '<li class="js-modal-mode"><a title="Edit in modal">Edit in modal</a></li>' .
                            '<li class="divider"></li>' .
                            '<li class="js-revert"><a title="Revert block">Revert block</a></li>' .
                            '<li class="js-copy"><a title="Duplicate block">Duplicate block</a></li>' .
                            '<li class="js-destroy"><a title="Delete block">Delete block</a></li>' .
                        '</ul>' .
                    '</div>' .
                '</div>' . $content;
        }

        $content = '';
        $isInlineDefinition = in_array( $definition, array( 'title', 'text', 'rich_text' ) );
        $isCodeDefinition = in_array( $definition, array( 'html', 'html_snippet', 'markdown' ), true );
        if ( $definition === 'title' )
        {
            $level = isset( $values['level'] ) ? max( 1, min( 6, (int)$values['level'] ) ) : 2;
            $titleContent = !empty( $values['title'] ) ? (string)$values['title'] : '';
            $titleHint = !empty( $values['title'] ) ? '' : ' data-hint="Title"';
            $content .= '<h' . $level . ' data-inline-child data-attr="title"' . $titleHint . '>' . $titleContent . '</h' . $level . '>';
        }
        elseif ( $definition === 'rich_text' )
        {
            $richContent = isset( $values['content'] ) ? (string)$values['content'] : '';
            if ( $richContent === '' )
                $richContent = '<p></p>';
            $content .= '<div class="rich-text-editor" data-attr="content" data-ck-editor="1">' . $richContent . '</div>';
        }
        elseif ( $definition === 'tpl_block' )
        {
            $blockName = isset( $values['block_name'] ) ? (string)$values['block_name'] : '';
            if ( $blockName === '' )
                $blockName = '..........................';
            $content .= '<div class="tpl-block-info" data-attr="block_name">' .
                '<span class="tpl-block-icon"><i class="material-icons">code</i></span>' .
                '<span class="tpl-block-label">Template block:</span> ' .
                '<strong>' . htmlspecialchars( $blockName, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 ) . '</strong>' .
            '</div>';
        }
        elseif ( $isCodeDefinition )
        {
            // Mirrors the reference app/block/html_snippet.html.twig and
            // markdown.html.twig: the editor builds its code editor on this
            // element and saves it into the sidebar field named by data-attr.
            // Without it the block had no editor, and opening its sidebar
            // or the modal failed on the missing editor.
            $code = isset( $values['content'] ) ? (string)$values['content'] : '';
            $content .= '<div data-attr="content" class="ace-editor">' . htmlspecialchars( $code, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 ) . '</div>';
        }
        elseif ( $definition === 'text' )
        {
            $textContent = isset( $values['content'] ) ? (string)$values['content'] : '';
            $textHint = $textContent === '' ? ' data-hint="No content"' : '';
            $content .= '<span data-inline-child data-attr="content"' . $textHint . '>' . ( $textContent === '' ? '' : nl2br( htmlspecialchars( $textContent, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 ) ) ) . '</span>';
        }
        elseif ( strpos( $definition, 'exp_component' ) === 0 || strpos( $definition, 'ibexa_component_' ) === 0 )
        {
            // Mirrors the reference app/block/ibexa_component.html.twig: the
            // referenced component rendered as a single list item, or a notice
            // when nothing is picked.
            $contentId = isset( $values['content'] ) ? (int)$values['content'] : 0;
            $componentNode = self::componentPreviewNode( $contentId );

            if ( $componentNode instanceof eZContentObjectTreeNode )
            {
                $content .= '<div class="list-row"><div class="list-item">' .
                    self::renderItemPreview( $componentNode, (string)$componentNode->attribute( 'name' ) ) .
                    '</div></div>';
            }
            else
            {
                $notice = $contentId > 0
                    ? 'Component ' . $contentId . ' could not be resolved'
                    : 'No component selected';
                $content .= '<p class="block-notice">' . htmlspecialchars( $notice, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 ) . '</p>';
            }
        }
        elseif ( isset( $values['items'] ) && is_array( $values['items'] ) && !empty( $values['items'] ) )
        {
            // Mirror the reference editor preview
            // (@nglayouts_admin app/parts/collection.html.twig): a grid view
            // lays its items out in `number_of_columns` across, so changing
            // that setting is visible in the editor at a glance. Anything with
            // one column falls back to the stacked list markup.
            $parameters = is_array( $prepared ) && isset( $prepared['parameters'] ) ? $prepared['parameters'] : array();
            $columns = isset( $parameters['number_of_columns'] ) ? (int)$parameters['number_of_columns'] : 0;
            if ( $columns <= 0 )
                $columns = 1;
            if ( $columns > 12 )
                $columns = 12;

            // The reference registers only two list previews in the editor
            // (layouts-standard block_view.yaml, app context): list\grid gets
            // the column grid, list\list gets the stacked list. Every other
            // view type - grid_featured included, which has no editor template
            // there - falls back to the stacked list.
            $blockViewType = (string)$block->attribute( 'view_type' );
            if ( $blockViewType !== 'grid' )
                $columns = 1;

            $isGrid = $columns > 1;
            $rowClass = $isGrid ? 'grid-row' : 'list-row';
            $itemClass = $isGrid ? 'grid-item cols-' . $columns : 'list-item';

            $content .= '<div class="' . $rowClass . '">';
            $renderedItems = 0;
            foreach ( $values['items'] as $item )
            {
                $title = '';
                $itemNode = null;
                if ( is_object( $item ) && method_exists( $item, 'attribute' ) )
                {
                    $title = (string)$item->attribute( 'name' );
                    if ( $title === '' && method_exists( $item, 'Name' ) )
                        $title = (string)$item->Name;
                    if ( $item instanceof eZContentObjectTreeNode )
                        $itemNode = $item;
                }
                elseif ( is_array( $item ) )
                {
                    if ( isset( $item['name'] ) )
                        $title = (string)$item['name'];
                    // A gallery item (expLayoutsGalleryBlockHandler) carries its
                    // node under 'node' and its name as 'alt'; only name and
                    // node_id were read, so every gallery item was skipped and a
                    // gallery with items showed "No content".
                    if ( isset( $item['node'] ) && $item['node'] instanceof eZContentObjectTreeNode )
                        $itemNode = $item['node'];
                    elseif ( isset( $item['node_id'] ) && (int)$item['node_id'] > 0 )
                        $itemNode = eZContentObjectTreeNode::fetch( (int)$item['node_id'] );
                    if ( $title === '' && isset( $item['alt'] ) )
                        $title = (string)$item['alt'];
                }

                if ( $title === '' && $itemNode instanceof eZContentObjectTreeNode )
                    $title = (string)$itemNode->attribute( 'name' );
                if ( $title === '' )
                    continue;

                $content .= '<div class="' . $itemClass . '">' .
                    self::renderItemPreview( $itemNode, $title ) .
                    '</div>';
                $renderedItems++;
            }
            $content .= '</div>';

            // Items that are no content items (the title|content pairs of tabs
            // and accordion) give no preview row: the block's template instead.
            if ( $renderedItems === 0 )
                $content = self::renderBlockTemplatePreview( $prepared, $definition );
        }
        elseif ( !empty( $values ) && !( isset( $values['items'] ) && is_array( $values['items'] ) ) )
        {
            // The block as the site draws it, as the reference editor shows
            // it: its frontend template, made inert for the canvas. Else a
            // short preview of its title, text and image. The values were
            // dumped as "title: ... content: ... image_url: ..." before. A
            // block with items (a list, a gallery) and none to show is empty.
            $content .= self::renderBlockTemplatePreview( $prepared, $definition );
            if ( $content === '' )
                $content .= self::renderBlockShortPreview( $values );
        }

        if ( $content === '' || ( trim( strip_tags( $content, '<img>' ) ) === '' && !$isInlineDefinition && !$isCodeDefinition ) )
        {
            // A query on the page the layout is shown on finds nothing in the editor, which shows no page: placeholder
            // rows, as the reference editor draws them, say that items come there
            $placeholderRows = self::contextualQueryPlaceholders( (int)$block->attribute( 'id' ) );
            $content = $placeholderRows > 0
                ? self::contextualPlaceholderHtml( $placeholderRows )
                : '<p class="block-empty">No content</p>';
        }

        $viewType = (string)$block->attribute( 'view_type' );
        $viewTypeName = htmlspecialchars( $viewType === 'tpl_block' ? 'TPL_BLOCK' : $viewType, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 );

        $header =
            '<div class="block-header">' .
                '<div class="handle" title="Move block"><i class="material-icons">drag_handle</i></div>' .
                '<div class="template_name">' . $viewTypeName . '</div>' .
                '<div class="name">' . htmlspecialchars( $name, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 ) . '</div>' . $badge .
                '<div class="dropdown">' .
                    '<button class="dropdown-toggle" type="button" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">' .
                        '<i class="material-icons">more_horiz</i>' .
                    '</button>' .
                    '<ul class="dropdown-menu dropdown-menu-right">' .
                        '<li class="js-modal-mode"><a title="Edit in modal">Edit in modal</a></li>' .
                        '<li class="divider"></li>' .
                        '<li class="js-revert"><a title="Revert block">Revert block</a></li>' .
                        '<li class="js-copy"><a title="Duplicate block">Duplicate block</a></li>' .
                        '<li class="js-destroy"><a title="Delete block">Delete block</a></li>' .
                    '</ul>' .
                '</div>' .
            '</div>';

        return $header . '<div class="block-content">' . $content . '</div>';
    }

    /**
     * The block's frontend template (design:explayouts/block/<definition>.tpl)
     * rendered for the editor canvas, made inert by sanitizePreviewHtml().
     * Empty when there is no template engine, no such template, the template
     * reports errors or draws nothing visible: the caller then shows the short
     * preview. The engine is the shared eZTemplate::factory() instance, and
     * fetch() resets its error and warning logs and its list of fetched
     * templates: those, and its variable 'block', are put back as they were,
     * so that neither the errors gathered before nor this preview's own reach
     * whoever uses the engine next.
     */
    protected static function renderBlockTemplatePreview( $prepared, $definition )
    {
        if ( !class_exists( 'eZTemplate' ) || !is_array( $prepared ) || !preg_match( '/^[a-z0-9_]+$/', (string)$definition ) )
            return '';

        $html = '';
        $tpl = null;
        $state = null;
        try
        {
            $tpl = eZTemplate::factory();
            $state = array(
                'errors' => $tpl->ErrorLog,
                'warnings' => $tpl->WarningLog,
                'fetched' => $tpl->TemplateFetchList,
                'had_block' => $tpl->hasVariable( 'block' ),
            );
            $state['block'] = $state['had_block'] ? $tpl->variable( 'block' ) : null;

            $tpl->setVariable( 'block', $prepared );
            $html = (string)$tpl->fetch( 'design:explayouts/block/' . $definition . '.tpl' );
            if ( $tpl->hasErrors() )
                $html = '';
        }
        catch ( Throwable $e )
        {
            $html = '';
        }

        if ( $tpl && $state !== null )
        {
            $tpl->ErrorLog = $state['errors'];
            $tpl->WarningLog = $state['warnings'];
            $tpl->TemplateFetchList = $state['fetched'];
            if ( $state['had_block'] )
                $tpl->setVariable( 'block', $state['block'] );
            else
                $tpl->unsetVariable( 'block' );
        }

        return $html === '' ? '' : self::sanitizePreviewHtml( $html );
    }

    /** Elements kept in the canvas preview; any other element is left out and its text kept. */
    const PREVIEW_ELEMENTS = array(
        'div', 'span', 'p', 'br', 'hr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'strong', 'em', 'b', 'i', 'u', 'small',
        'blockquote', 'cite', 'figure', 'figcaption', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'a', 'img', 'table', 'thead',
        'tbody', 'tr', 'th', 'td', 'code', 'pre', 'section', 'article', 'header', 'footer', 'details', 'summary', 'label',
    );

    /** Elements left out together with their content. */
    const PREVIEW_DROPPED = array(
        'script', 'style', 'template', 'noscript', 'textarea', 'title', 'svg', 'math', 'xmp', 'noembed', 'noframes',
        'plaintext', 'select', 'option', 'optgroup', 'datalist', 'head', 'base', 'link', 'meta', 'input', 'param',
        'source', 'track', 'canvas', 'map', 'area', 'frameset', 'dialog', 'slot',
    );

    /** Elements replaced by a placeholder naming their host. */
    const PREVIEW_EMBEDS = array( 'iframe', 'frame', 'object', 'embed', 'video', 'audio', 'picture' );

    /** Classes the editor finds its own parts by. */
    const PREVIEW_RESERVED_CLASSES = array(
        'block-content', 'block-header', 'block-empty', 'handle', 'name', 'template_name', 'dropdown',
        'dropdown-toggle', 'dropdown-menu', 'container-content', 'column-placeholder', 'rich-text-editor',
        'ace-editor', 'tpl-block-info', 'list-row', 'grid-row', 'list-item', 'grid-item', 'collection-items',
        'ngc', 'ngl-tooltip', 'xeditable',
    );

    /**
     * Frontend markup made inert for the editor canvas, which is part of the
     * editor's own page. The markup is parsed (HTML5 with \Dom\HTMLDocument
     * where PHP has it, else libxml's HTML parser, or that one with
     * $legacyParser) and the output is built anew from the tree, never
     * serialized from it, so that no difference between the parser and the
     * browser can bring markup back: only the elements of PREVIEW_ELEMENTS,
     * with class (without the editor's own classes and js-*), title, href on a
     * (http(s), /... or #...; always target="_blank" rel="noopener noreferrer"),
     * src (http(s) or /...), alt, width and height on img, colspan and rowspan;
     * text and attribute values escaped. Elements of PREVIEW_DROPPED go with
     * their content, embedded frames and objects become a placeholder naming
     * their host, any other element is left out with its text kept; comments,
     * CDATA and processing instructions go. No form, form control, id, name,
     * style, data-* or event handler reaches the editor's page (the editor
     * serializes every form of its page, binds itself to data-* attributes,
     * and a name or id could shadow its globals). Empty when nothing visible
     * is left.
     */
    public static function sanitizePreviewHtml( $html, $legacyParser = false )
    {
        $html = (string)$html;
        if ( trim( $html ) === '' )
            return '';

        $root = self::parsePreviewMarkup( $html, (bool)$legacyParser );
        if ( !$root )
            return '';

        $out = self::rebuildPreviewChildren( $root, 0 );
        if ( trim( strip_tags( $out, '<img>' ) ) === '' )
            return '';

        return '<div class="block-template-preview">' . $out . '</div>';
    }

    /** The body element of the parsed markup, or null. */
    protected static function parsePreviewMarkup( $html, $legacyParser )
    {
        $previous = libxml_use_internal_errors( true );
        $body = null;
        try
        {
            if ( !$legacyParser && class_exists( '\Dom\HTMLDocument' ) )
            {
                $doc = \Dom\HTMLDocument::createFromString(
                    '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>',
                    LIBXML_NOERROR,
                    'UTF-8'
                );
                $body = $doc->body;
            }
            elseif ( class_exists( 'DOMDocument' ) )
            {
                $doc = new DOMDocument();
                $encoded = mb_encode_numericentity( $html, array( 0x80, 0x10FFFF, 0, 0x1FFFFF ), 'UTF-8' );
                if ( $doc->loadHTML( '<?xml encoding="UTF-8"?><!DOCTYPE html><html><body>' . $encoded . '</body></html>',
                                     LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING ) )
                    $body = $doc->getElementsByTagName( 'body' )->item( 0 );
            }
        }
        catch ( Throwable $e )
        {
            $body = null;
        }
        libxml_clear_errors();
        libxml_use_internal_errors( $previous );

        return $body ?: null;
    }

    protected static function previewText( $text )
    {
        return htmlspecialchars( (string)$text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );
    }

    /**
     * An address allowed in the preview, or ''. The parser has decoded the
     * entities already; controls and whitespace inside, a backslash (which
     * browsers read as a slash, so /\host is another host) and every scheme
     * but http(s) refuse it. $image: no fragment-only or protocol-relative
     * address either.
     */
    public static function previewUrl( $url, $image = false )
    {
        $url = trim( (string)$url, " \t\n\r\f" );
        if ( $url === '' || preg_match( '/[\x00-\x1F\x7F\\\\]/', $url ) || preg_match( '/\s/u', $url ) )
            return '';
        if ( preg_match( '#^https?://[^/?\#]#i', $url ) )
            return $url;
        if ( preg_match( '#^/(?!/)#', $url ) )
            return $url;
        if ( !$image && preg_match( '/^#/', $url ) )
            return $url;
        return '';
    }

    protected static function rebuildPreviewChildren( $node, $depth )
    {
        $out = '';
        if ( $depth > 64 )
            return $out;
        foreach ( $node->childNodes as $child )
        {
            if ( $child->nodeType === XML_TEXT_NODE )
                $out .= self::previewText( $child->nodeValue );
            elseif ( $child->nodeType === XML_ELEMENT_NODE )
                $out .= self::rebuildPreviewElement( $child, $depth + 1 );
            // comments, CDATA sections and processing instructions are left out
        }
        return $out;
    }

    protected static function rebuildPreviewElement( $element, $depth )
    {
        $name = strtolower( (string)( $element->localName !== null && $element->localName !== '' ? $element->localName : $element->nodeName ) );
        // only HTML elements: anything in the SVG or MathML namespace goes
        $namespace = (string)$element->namespaceURI;
        if ( $namespace !== '' && $namespace !== 'http://www.w3.org/1999/xhtml' )
            return '';

        if ( in_array( $name, self::PREVIEW_DROPPED, true ) )
            return '';

        if ( in_array( $name, self::PREVIEW_EMBEDS, true ) )
        {
            $source = $element->getAttribute( 'src' );
            if ( (string)$source === '' )
                $source = $element->getAttribute( 'data' );
            $host = (string)parse_url( self::previewUrl( (string)$source ), PHP_URL_HOST );
            return '<p class="block-embed">' . self::previewText(
                ezpI18n::tr( 'design/standard/explayouts_ui_api/app', 'Embedded content' ) . ( $host !== '' ? ': ' . $host : '' )
            ) . '</p>';
        }

        if ( !in_array( $name, self::PREVIEW_ELEMENTS, true ) )
            return self::rebuildPreviewChildren( $element, $depth );

        $attributes = array();

        $classes = array_filter( preg_split( '/\s+/', (string)$element->getAttribute( 'class' ) ), function ( $class )
        {
            return $class !== '' && preg_match( '/^[A-Za-z0-9_-]+$/', $class ) && strpos( $class, 'js-' ) !== 0
                && !in_array( $class, self::PREVIEW_RESERVED_CLASSES, true );
        } );
        if ( $classes )
            $attributes['class'] = implode( ' ', $classes );
        if ( (string)$element->getAttribute( 'title' ) !== '' )
            $attributes['title'] = (string)$element->getAttribute( 'title' );

        if ( $name === 'a' )
        {
            $href = self::previewUrl( $element->getAttribute( 'href' ) );
            if ( $href !== '' )
            {
                $attributes['href'] = $href;
                $attributes['target'] = '_blank';
                $attributes['rel'] = 'noopener noreferrer';
            }
        }
        elseif ( $name === 'img' )
        {
            $src = self::previewUrl( $element->getAttribute( 'src' ), true );
            if ( $src === '' )
                return '';
            $attributes['src'] = $src;
            $attributes['alt'] = (string)$element->getAttribute( 'alt' );
            foreach ( array( 'width', 'height' ) as $dimension )
            {
                if ( preg_match( '/^[0-9]{1,5}$/', (string)$element->getAttribute( $dimension ) ) )
                    $attributes[$dimension] = (string)$element->getAttribute( $dimension );
            }
        }
        elseif ( $name === 'td' || $name === 'th' )
        {
            foreach ( array( 'colspan', 'rowspan' ) as $span )
            {
                if ( preg_match( '/^[0-9]{1,3}$/', (string)$element->getAttribute( $span ) ) )
                    $attributes[$span] = (string)$element->getAttribute( $span );
            }
        }

        $open = '<' . $name;
        foreach ( $attributes as $attribute => $value )
            $open .= ' ' . $attribute . '="' . self::previewText( $value ) . '"';
        $open .= '>';

        if ( in_array( $name, array( 'br', 'hr', 'img' ), true ) )
            return $open;

        return $open . self::rebuildPreviewChildren( $element, $depth ) . '</' . $name . '>';
    }

    /**
     * A readable short preview of a block without a template preview: its
     * title, its text shortened, its image as a thumbnail. Empty values give
     * nothing (the caller then says "No content"), and no other value is
     * shown: the values were dumped as "title: ... content: ..." before.
     */
    public static function renderBlockShortPreview( $values )
    {
        if ( !is_array( $values ) )
            return '';

        $pick = function ( array $keys ) use ( $values )
        {
            foreach ( $keys as $key )
            {
                if ( isset( $values[$key] ) && is_scalar( $values[$key] ) && trim( (string)$values[$key] ) !== '' )
                    return (string)$values[$key];
            }
            return '';
        };

        $title = $pick( array( 'title', 'heading', 'headline', 'label', 'name', 'link_label', 'link_text' ) );
        $text = $pick( array( 'content', 'text', 'intro', 'lead', 'message', 'quote', 'description', 'body' ) );
        $image = $pick( array( 'image_url', 'image', 'thumbnail_url' ) );

        $html = '';
        if ( $image !== '' && preg_match( '#^(/[^/]|https?://)#i', $image ) )
            $html .= '<div class="image"><img src="' . htmlspecialchars( $image, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 ) . '" alt="" loading="lazy" /></div>';
        if ( $title !== '' )
            $html .= '<p class="block-preview-title"><strong>' . htmlspecialchars( self::shorten( strip_tags( $title ), 120 ), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 ) . '</strong></p>';
        if ( $text !== '' )
        {
            $plain = trim( preg_replace( '/\s+/u', ' ', html_entity_decode( strip_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
            if ( $plain !== '' )
                $html .= '<p class="block-preview-text">' . htmlspecialchars( self::shorten( $plain, 240 ), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 ) . '</p>';
        }

        return $html === '' ? '' : '<div class="block-short-preview">' . $html . '</div>';
    }

    protected static function shorten( $text, $length )
    {
        $text = trim( (string)$text );
        if ( mb_strlen( $text, 'UTF-8' ) <= $length )
            return $text;
        return rtrim( mb_substr( $text, 0, $length - 1, 'UTF-8' ) ) . "\u{2026}";
    }

    /**
     * Main node of the component a content-backed component block references.
     *
     * The stored `content` parameter is a Nexus content id; the imported
     * objects carry remote_id 'media-o-<nexus_id + 776>'. This mirrors the
     * resolution order of the theme's component_content operator so the editor
     * preview and the rendered page agree on which object a block points at.
     */
    protected static function componentPreviewNode( $contentId )
    {
        $contentId = (int)$contentId;
        if ( $contentId <= 0 )
            return null;

        $object = eZContentObject::fetchByRemoteID( 'media-o-' . ( $contentId + 776 ) );
        if ( !$object )
            $object = eZContentObject::fetchByRemoteID( 'media-o-' . $contentId );
        if ( !$object )
            $object = eZContentObject::fetch( $contentId + 776 );
        if ( !$object )
            $object = eZContentObject::fetch( $contentId );

        if ( !$object instanceof eZContentObject )
            return null;

        $node = $object->attribute( 'main_node' );
        return $node instanceof eZContentObjectTreeNode ? $node : null;
    }

    /**
     * Thumbnail URL for a collection item in the editor preview.
     *
     * Mirrors the reference app/item/nglayouts_app_preview.html.twig, which
     * renders the item's image field through a small dedicated alias. Prefers
     * teaser_image over image, matching content/parts/item_image.tpl, and
     * walks the aliases from smallest usable upwards.
     */
    protected static function itemPreviewImageUrl( $node )
    {
        if ( !$node instanceof eZContentObjectTreeNode )
            return '';

        $dataMap = $node->attribute( 'data_map' );
        if ( !is_array( $dataMap ) )
            return '';

        foreach ( array( 'teaser_image', 'image', 'thumbnail' ) as $identifier )
        {
            if ( !isset( $dataMap[$identifier] ) )
                continue;

            $attribute = $dataMap[$identifier];
            if ( !$attribute instanceof eZContentObjectAttribute )
                continue;
            if ( (string)$attribute->attribute( 'data_type_string' ) !== 'ezimage' )
                continue;
            if ( !$attribute->attribute( 'has_content' ) )
                continue;

            $handler = $attribute->content();
            if ( !$handler instanceof eZImageAliasHandler )
                continue;

            $url = self::imageAliasUrl( $handler, array( 'small', 'medium', 'i320', 'large', 'original' ) );
            if ( $url !== '' )
                return $url;
        }

        return '';
    }

    /**
     * First of the given aliases that actually exists on disk, as the browser
     * has to ask for it (rootUrl()).
     *
     * imageAlias() generates a missing variation, and the stored alias list can
     * name files that were never written, so each candidate is checked through
     * the cluster file handler - the same treatment the theme's image operator
     * applies. Alias URLs are stored relative to the web root and without a
     * leading slash, which would otherwise resolve against
     * /explayouts_ui_api/app in the editor; a slash alone missed the web root
     * of an installation served from a sub path.
     */
    protected static function imageAliasUrl( $handler, $aliases )
    {
        $clusterFileHandler = eZClusterFileHandler::instance();
        $aliasList = $handler->aliasList();
        if ( !is_array( $aliasList ) )
            $aliasList = array();

        $url = '';
        foreach ( $aliases as $alias )
        {
            if ( isset( $aliasList[$alias]['url'] ) && $aliasList[$alias]['url'] !== ''
                 && $clusterFileHandler->fileExists( $aliasList[$alias]['url'] ) )
            {
                $url = (string)$aliasList[$alias]['url'];
                break;
            }

            $generated = $handler->imageAlias( $alias );
            if ( is_array( $generated ) && !empty( $generated['url'] )
                 && $clusterFileHandler->fileExists( $generated['url'] ) )
            {
                $url = (string)$generated['url'];
                break;
            }
        }

        if ( $url !== '' && strpos( $url, 'http' ) !== 0 )
            $url = self::rootUrl( $url );

        return $url;
    }

    /**
     * One collection item as the reference editor renders it: thumbnail, linked
     * name, then the value type and content type
     * (app/item/nglayouts_app_preview.html.twig).
     */
    protected static function renderItemPreview( $node, $title )
    {
        $html = '';

        $imageUrl = self::itemPreviewImageUrl( $node );
        if ( $imageUrl !== '' )
        {
            $html .= '<div class="image"><img src="' . htmlspecialchars( $imageUrl, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 ) .
                '" alt="' . htmlspecialchars( $title, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 ) . '" loading="lazy" /></div>';
        }

        $url = '';
        $typeName = '';
        if ( $node instanceof eZContentObjectTreeNode )
        {
            $url = '/' . ltrim( (string)$node->attribute( 'url_alias' ), '/' );
            eZURI::transformURI( $url );

            $object = $node->attribute( 'object' );
            if ( $object instanceof eZContentObject )
            {
                $contentClass = $object->attribute( 'content_class' );
                if ( $contentClass )
                    $typeName = (string)$contentClass->attribute( 'name' );
            }
        }

        $html .= '<div class="name"><p>';
        if ( $url !== '' )
        {
            $html .= '<a href="' . htmlspecialchars( $url, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 ) .
                '" target="_blank" rel="noopener noreferrer">' . htmlspecialchars( $title, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 ) . '</a>';
        }
        else
        {
            $html .= htmlspecialchars( $title, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 );
        }
        $html .= '</p></div>';

        if ( $typeName !== '' )
        {
            $html .= '<div class="value-type"><p>Location (' . htmlspecialchars( $typeName, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 ) . ')</p></div>';
        }

        return $html;
    }

    /**
     * The zone of a layout by its identifier. With $status, the zone of that
     * version (draft or published) is preferred, so that a draft block is
     * never placed into the zone of the published row of the same layout.
     */
    protected static function findZoneByIdentifier( $layoutId, $zoneIdentifier, $status = null )
    {
        $any = false;
        foreach ( expLayoutsZone::fetchByLayout( (int)$layoutId, null ) as $zone )
        {
            if ( (string)$zone->attribute( 'identifier' ) !== $zoneIdentifier )
                continue;
            if ( $status === null || (int)$zone->attribute( 'status' ) === (int)$status )
                return $zone;
            if ( $any === false )
                $any = $zone;
        }
        return $status === null ? false : ( $any && (int)$any->attribute( 'status' ) === 2 ? false : $any );
    }

    /**
     * The refusal for a write aimed at a block that is not a draft, or null
     * when the block may be changed (or does not exist: the route answers 404).
     */
    protected static function refuseWriteToPublishedBlock( $block )
    {
        if ( !$block instanceof expLayoutsBlock )
            return null;
        if ( self::blockIsInherited( $block ) )
        {
            return self::response( array(
                'error' => 'This block belongs to a shared layout and cannot be edited from a layout that links to it.',
            ), 403 );
        }
        if ( (int)$block->attribute( 'status' ) !== 1 )
            return self::publishedBlockRefusal();
        return null;
    }

    protected static function publishedBlockRefusal()
    {
        return self::response( array(
            'error' => 'This block belongs to a published layout. Blocks are changed on the layout\'s draft and go live when the draft is published.',
        ), 403 );
    }

    protected static function resolveLinkedZone( $zone )
    {
        return expLayoutsZone::resolveSource( $zone );
    }

    /**
     * The id of the published row of a layout, given any of its rows.
     *
     * The editor looks a linked layout up in the shared-layout collection,
     * which only ever holds published rows, so a link reported against a
     * draft id would come back as an unknown layout.
     */
    protected static function publishedLayoutId( $layoutId )
    {
        $layout = expLayoutsLayout::fetch( (int)$layoutId );
        if ( !$layout )
            return (int)$layoutId;

        if ( (int)$layout->attribute( 'status' ) === 2 )
            return (int)$layout->attribute( 'id' );

        $published = expLayoutsLayout::fetchByIdentifier( (string)$layout->attribute( 'identifier' ), 2 );
        return $published ? (int)$published->attribute( 'id' ) : (int)$layoutId;
    }

    /**
     * The blocks the zone owns.
     *
     * A linked zone owns none: its blocks belong to the shared layout and the
     * editor loads them separately, through the zone-blocks endpoint, so that
     * it can draw them locked rather than as this layout's own.
     */
    /**
     * True for a block that is only ever on screen because some layout links
     * to the shared layout owning it.
     *
     * Such a block reaches the editor through the zone-blocks endpoint and is
     * drawn locked, but the block routes address blocks by id alone, so a
     * stale page or a hand-made request could still aim an edit at it. A
     * published row of a shared layout is never the right target: editing a
     * shared layout goes through that layout's own draft, whose blocks are
     * separate rows at status 1.
     */
    protected static function blockIsInherited( $block )
    {
        if ( (int)$block->attribute( 'status' ) !== 2 )
            return false;

        $layout = expLayoutsLayout::fetch( (int)$block->attribute( 'layout_id' ) );
        return $layout instanceof expLayoutsLayout && $layout->isShared();
    }

    protected static function fetchOwnTopLevelBlocksForZone( $zone )
    {
        if ( $zone->isLinked() )
            return array();

        return self::fetchTopLevelBlocksForZone( $zone );
    }

    protected static function fetchTopLevelBlocksForZone( $zone )
    {
        $sourceZone = self::resolveLinkedZone( $zone );
        $blocks = expLayoutsBlock::fetchByZone( (int)$sourceZone->attribute( 'id' ), null );

        $topLevel = array();
        foreach ( $blocks as $block )
        {
            if ( (int)$block->attribute( 'parent_id' ) !== 0 )
                continue;

            $definition = (string)$block->attribute( 'definition_identifier' );
            if ( $definition === '' )
                continue;

            $topLevel[] = $block;
        }

        usort( $topLevel, function( $a, $b ) {
            $posA = (int)$a->attribute( 'position' );
            $posB = (int)$b->attribute( 'position' );
            if ( $posA !== $posB )
                return $posA - $posB;
            return (int)$a->attribute( 'id' ) - (int)$b->attribute( 'id' );
        } );

        return $topLevel;
    }

    /**
     * An empty placeholder and "main" render as one list (see blockToArray),
     * so they share a single position sequence.
     */
    protected static function normalizedPlaceholder( $placeholder )
    {
        $placeholder = (string)$placeholder;
        return $placeholder === '' ? 'main' : $placeholder;
    }

    /**
     * The blocks that share a position sequence with the given coordinates:
     * the top level of a zone when there is no parent, otherwise one
     * placeholder of the parent container. Sorted by position, then id.
     *
     * Blocks with an empty definition_identifier are the imported zone root
     * artifacts; they render nothing and are left out of the sequence.
     */
    protected static function siblingBlocks( $zoneId, $parentId, $placeholder, $status )
    {
        $parentId = (int)$parentId;
        $bucket = self::normalizedPlaceholder( $placeholder );

        $candidates = $parentId > 0
            ? expLayoutsBlock::fetchChildren( $parentId, $status )
            : expLayoutsBlock::fetchByZone( (int)$zoneId, $status );

        $siblings = array();
        foreach ( $candidates as $candidate )
        {
            if ( (int)$candidate->attribute( 'parent_id' ) !== $parentId )
                continue;
            if ( (string)$candidate->attribute( 'definition_identifier' ) === '' )
                continue;
            // Top-level blocks are rendered as one list per zone regardless of
            // their placeholder (see explayouts/zone.tpl), so only nested
            // blocks are split by placeholder.
            if ( $parentId > 0 && self::normalizedPlaceholder( $candidate->attribute( 'placeholder' ) ) !== $bucket )
                continue;

            $siblings[] = $candidate;
        }

        usort( $siblings, function( $a, $b ) {
            $posA = (int)$a->attribute( 'position' );
            $posB = (int)$b->attribute( 'position' );
            if ( $posA !== $posB )
                return $posA - $posB;
            return (int)$a->attribute( 'id' ) - (int)$b->attribute( 'id' );
        } );

        return $siblings;
    }

    /**
     * Renumber a sibling sequence to 0..n, writing only the rows that move.
     * Returns the ordered sibling list.
     */
    protected static function renumberSiblings( $siblings )
    {
        $position = 0;
        foreach ( $siblings as $sibling )
        {
            if ( (int)$sibling->attribute( 'position' ) !== $position )
            {
                $sibling->setAttribute( 'position', $position );
                $sibling->store();
            }
            $position++;
        }

        return $siblings;
    }

    /**
     * Move an already-stored block to $targetPosition inside its sibling
     * sequence and renumber the whole sequence to 0..n. Without this the API
     * left every block it created at position 0, so ordering silently fell
     * back to insertion order (block id).
     */
    protected static function placeBlockAt( $block, $targetPosition )
    {
        $blockId = (int)$block->attribute( 'id' );
        $siblings = self::siblingBlocks(
            (int)$block->attribute( 'zone_id' ),
            (int)$block->attribute( 'parent_id' ),
            $block->attribute( 'placeholder' ),
            (int)$block->attribute( 'status' )
        );

        // Work from the rows as they are stored. The caller's instance may
        // carry a stale position (it is not updated when an earlier renumber
        // rewrote its row), which would make the renumber below skip it.
        $ordered = array();
        $target = null;
        foreach ( $siblings as $sibling )
        {
            if ( (int)$sibling->attribute( 'id' ) === $blockId )
            {
                $target = $sibling;
                continue;
            }
            $ordered[] = $sibling;
        }
        if ( $target === null )
            $target = $block;

        $targetPosition = (int)$targetPosition;
        if ( $targetPosition < 0 )
            $targetPosition = 0;
        if ( $targetPosition > count( $ordered ) )
            $targetPosition = count( $ordered );

        array_splice( $ordered, $targetPosition, 0, array( $target ) );
        self::renumberSiblings( $ordered );

        // Keep the caller's instance in step so the API response reports the
        // position that was actually written.
        $block->setAttribute( 'position', (int)$target->attribute( 'position' ) );
    }

    /**
     * Close the gap left by a removed or relocated block.
     */
    protected static function compactSiblings( $zoneId, $parentId, $placeholder, $status )
    {
        self::renumberSiblings( self::siblingBlocks( $zoneId, $parentId, $placeholder, $status ) );
    }

    protected static function deleteBlock( $block )
    {
        $blockId = (int)$block->attribute( 'id' );
        foreach ( expLayoutsBlockParameter::fetchByBlock( $blockId ) as $param )
            $param->remove();

        // Every collection with its items and its query.
        $blockService = new expLayoutsCoreBlockService();
        $blockService->deleteCollections( $blockId );

        foreach ( expLayoutsBlock::fetchChildren( $blockId, null ) as $child )
            self::deleteBlock( $child );

        $block->remove();
    }

    protected static function saveBlockParameters( $block, $parameters )
    {
        if ( empty( $parameters ) )
            return;

        $blockId = (int)$block->attribute( 'id' );
        foreach ( $parameters as $name => $value )
        {
            // the copy of the display settings is not a parameter (expLayoutsExtraFields)
            if ( trim( $name ) === '_exp_fields' )
                continue;
            if ( is_array( $value ) )
            {
                if ( isset( $value['_self'] ) )
                    expLayoutsBlockParameter::set( $blockId, trim( $name ), (string)$value['_self'] );

                foreach ( $value as $childName => $childValue )
                {
                    if ( $childName === '_self' || trim( $childName ) === '_exp_fields' )
                        continue;
                    if ( is_array( $childValue ) )
                        $childValue = json_encode( $childValue );
                    expLayoutsBlockParameter::set( $blockId, trim( $childName ), (string)$childValue );
                }
            }
            else
            {
                expLayoutsBlockParameter::set( $blockId, trim( $name ), (string)$value );
            }
        }
    }

    protected static function requestData()
    {
        if ( !empty( $_POST ) )
            return $_POST;

        $input = file_get_contents( 'php://input' );
        $data = @json_decode( $input, true );
        return is_array( $data ) ? $data : array();
    }

    /**
     * The collections of a block, as blockToArray() answers them. The default
     * collection of a block type that has one is created on first read, which
     * writes to the database: only for a user who may change layouts. For the
     * others the block is answered without a collection.
     */
    protected static function blockCollections( $block, $blockInfo )
    {
        $blockId = (int)$block->attribute( 'id' );
        $collections = array();
        $collection = expLayoutsCollection::fetchByBlock( $blockId );
        if ( $collection instanceof expLayoutsCollection )
        {
            $collections[] = self::collectionToArray( $collection, $block );
        }
        elseif ( is_array( $blockInfo ) && !empty( $blockInfo['has_collection'] ) && self::hasEditAccess() )
        {
            $collection = expLayoutsCollection::create( $blockId, 'manual' );
            $collection->store();
            $collections[] = self::collectionToArray( $collection, $block );
        }
        return $collections;
    }

    public static function blockToArray( $block )
    {
        if ( !$block )
            return null;

        $blockId = (int)$block->attribute( 'id' );
        $definitionIdentifier = (string)$block->attribute( 'definition_identifier' );
        $blockInfo = expLayoutsBlockHandlerFactory::getBlockInfo( $definitionIdentifier );
        $isContainer = is_array( $blockInfo ) && !empty( $blockInfo['is_container'] );

        $zone = expLayoutsZone::fetch( (int)$block->attribute( 'zone_id' ) );
        $zoneIdentifier = $zone ? (string)$zone->attribute( 'identifier' ) : '';

        $parameters = array(
            'css_id' => '',
            'css_class' => '',
        );
        foreach ( expLayoutsBlockParameter::fetchByBlock( $blockId ) as $param )
        {
            $parameters[(string)$param->attribute( 'name' )] = json_decode( (string)$param->attribute( 'value' ), true ) !== null ? json_decode( (string)$param->attribute( 'value' ), true ) : (string)$param->attribute( 'value' );
        }
        unset( $parameters['_exp_fields'] ); // the copy of the display settings is not a parameter

        $collections = self::blockCollections( $block, $blockInfo );

        $placeholders = array();
        if ( $isContainer )
        {
            $children = expLayoutsBlock::fetchChildren( $blockId, null );
            $placeholderNames = is_array( $blockInfo ) && !empty( $blockInfo['placeholders'] ) ? $blockInfo['placeholders'] : array( 'main' );
            $childrenByPlaceholder = array();
            foreach ( $placeholderNames as $placeholderName )
                $childrenByPlaceholder[$placeholderName] = array();

            foreach ( $children as $child )
            {
                $placeholderName = (string)$child->attribute( 'placeholder' );
                if ( $placeholderName === '' )
                    $placeholderName = 'main';
                if ( !isset( $childrenByPlaceholder[$placeholderName] ) )
                    $childrenByPlaceholder[$placeholderName] = array();
                $childrenByPlaceholder[$placeholderName][] = self::blockToArray( $child );
            }

            foreach ( $childrenByPlaceholder as $placeholderName => $placeholderBlocks )
            {
                $placeholders[] = array(
                    'identifier' => $placeholderName,
                    'name' => $placeholderName,
                    'blocks' => $placeholderBlocks,
                );
            }
        }

        return array(
            'id' => $blockId,
            'identifier' => $definitionIdentifier,
            'definition_identifier' => $definitionIdentifier,
            'name' => (string)$block->attribute( 'name' ),
            'view_type' => (string)$block->attribute( 'view_type' ),
            'item_view_type' => (string)$block->attribute( 'item_view_type' ),
            'position' => (int)$block->attribute( 'position' ),
            'locale' => 'eng',
            'zone_identifier' => $zoneIdentifier,
            'layout_id' => (int)$block->attribute( 'layout_id' ),
            'parent_block_id' => (int)$block->attribute( 'parent_id' ),
            'parent_placeholder' => (string)$block->attribute( 'placeholder' ),
            'is_container' => $isContainer,
            'has_published_state' => false,
            'parameters' => $parameters,
            'html' => self::renderBlockHtml( $block, $placeholders ),
            'collections' => $collections,
            'placeholders' => $placeholders,
        );
    }

    protected static function getCollectionByIdentifier( $blockId, $identifier )
    {
        if ( $identifier === '' || $identifier === 'default' )
        {
            $collection = expLayoutsCollection::fetchByBlock( (int)$blockId );
            if ( $collection instanceof expLayoutsCollection )
                return $collection;
        }

        $list = eZPersistentObject::fetchObjectList(
            expLayoutsCollection::definition(),
            null,
            array( 'block_id' => (int)$blockId ),
            null,
            null,
            true
        );
        foreach ( $list as $collection )
        {
            if ( (string)$collection->attribute( 'collection_type' ) === $identifier
                 || (string)$collection->attribute( 'id' ) === $identifier )
                return $collection;
        }
        return false;
    }

    public static function collectionToArray( $collection, $block )
    {
        if ( !$collection instanceof expLayoutsCollection )
            return null;

        $collectionId = (int)$collection->attribute( 'id' );
        $queryType = '';
        $queryParameters = array();
        if ( (string)$collection->attribute( 'collection_type' ) === 'dynamic' )
        {
            $query = expLayoutsCollectionQuery::fetchByCollection( $collectionId, true );
            if ( $query )
            {
                $queryType = (string)$query->attribute( 'query_type' );
                $queryParameters = @json_decode( (string)$query->attribute( 'parameters' ), true );
                if ( !is_array( $queryParameters ) )
                    $queryParameters = array();
            }
        }

        return array(
            'id' => $collectionId,
            'collection_id' => $collectionId,
            'identifier' => 'default',
            'block_id' => (int)$collection->attribute( 'block_id' ),
            'type' => (string)$collection->attribute( 'collection_type' ),
            'collection_type' => (string)$collection->attribute( 'collection_type' ),
            'query_type' => $queryType,
            'query_parameters' => $queryParameters,
            'offset' => (int)$collection->attribute( 'offset_value' ),
            'limit' => (int)$collection->attribute( 'limit_value' ),
            'offset_value' => (int)$collection->attribute( 'offset_value' ),
            'limit_value' => (int)$collection->attribute( 'limit_value' ),
            'status' => (int)$collection->attribute( 'status' ),
            'items' => array(),
            'overflow_items' => array(),
        );
    }

    protected static function resolveCollectionItem( $item, $collection = null )
    {
        if ( !$item instanceof expLayoutsCollectionItem )
            return null;

        $valueId = (int)$item->attribute( 'value_id' );
        $valueType = (string)$item->attribute( 'value_type' );
        $name = 'Unknown ' . $valueType . ' ' . $valueId;
        $cmsVisible = false;
        $cmsUrl = '';
        $urlAlias = '';

        if ( $valueId > 0 && in_array( $valueType, array( 'ez_content', 'ez_location' ) ) )
        {
            $node = null;
            $object = null;

            if ( $valueType === 'ez_location' )
            {
                $node = eZContentObjectTreeNode::fetch( $valueId );
            }
            else
            {
                $object = eZContentObject::fetch( $valueId );
                if ( $object instanceof eZContentObject )
                {
                    $mainNode = $object->attribute( 'main_node' );
                    if ( $mainNode instanceof eZContentObjectTreeNode )
                        $node = $mainNode;
                }
            }

            if ( $node instanceof eZContentObjectTreeNode )
            {
                if ( !$object instanceof eZContentObject )
                    $object = $node->object();
                if ( $object instanceof eZContentObject )
                {
                    $name = (string)$object->attribute( 'name' );
                    $cmsVisible = true;
                    $cmsUrl = '/content/view/full/' . (int)$node->attribute( 'node_id' );
                    // With the siteaccess prefix (/admin/...) when there is one.
                    eZURI::transformURI( $cmsUrl, false, 'relative', false );
                }
                $urlAlias = (string)$node->urlAlias();
            }
        }

        return array(
            'id' => (int)$item->attribute( 'id' ),
            'collection_id' => (int)$item->attribute( 'collection_id' ),
            'value' => $valueId,
            'value_id' => $valueId,
            'value_type' => $valueType,
            'item_type' => (string)$item->attribute( 'item_type' ),
            'position' => (int)$item->attribute( 'position' ),
            'name' => $name,
            'is_dynamic' => false,
            'cms_visible' => $cmsVisible,
            'can_remove_item' => true,
            'cms_url' => $cmsUrl,
            'url' => $urlAlias,
            'slot_id' => null,
        ) + self::itemDisplay( $item );
    }

    /** The display settings of an item as the editor marks them: whether it is shown now, and its own view type. */
    protected static function itemDisplay( $item )
    {
        $settings = expLayoutsUIDisplaySettings::ofItem( $item );
        $state = expLayoutsUIDisplaySettings::isAvailable() ? expLayoutsUIDisplaySettings::state( $settings['config'] )
            : array( 'shown' => true, 'visibility' => 'visible' );
        return array( 'visible' => $state['shown'], 'visibility' => $state['visibility'], 'item_view_type' => $settings['view_type'] );
    }

    /** The items of a collection are about to change: what an older server wrote about them is taken over first. */
    protected static function beforeItemsChange( $collectionId )
    {
        if ( expLayoutsUIDisplaySettings::isAvailable() )
            expLayoutsExtraFields::adoptCollection( (int)$collectionId );
    }

    /** The items of a collection changed: older servers on the same database are told. */
    protected static function afterItemsChange( $collectionId )
    {
        if ( expLayoutsUIDisplaySettings::isAvailable() )
            expLayoutsExtraFields::itemsChanged( (int)$collectionId );
    }

    public static function collectionResult( $collection, $block )
    {
        $collectionId = (int)$collection->attribute( 'id' );
        $offset = (int)$collection->attribute( 'offset_value' );
        $limit = (int)$collection->attribute( 'limit_value' );
        $collectionType = (string)$collection->attribute( 'collection_type' );

        $allItems = array();
        $total = 0;

        if ( $collectionType === 'dynamic' )
        {
            $dynamicResult = expLayoutsDynamicCollection::fetch( $collection );
            if ( is_array( $dynamicResult ) && isset( $dynamicResult['items'] ) )
            {
                $total = isset( $dynamicResult['total'] ) ? (int)$dynamicResult['total'] : count( $dynamicResult['items'] );
                $pos = (int)$offset;
                foreach ( $dynamicResult['items'] as $node )
                {
                    $pos++;
                    $resolved = self::resolveCollectionNode( $node, $collection, true, $pos );
                    if ( $resolved )
                        $allItems[] = $resolved;
                }
            }
        }
        else
        {
            $params = array(
                'collection_id' => $collectionId,
                'offset' => $offset,
                'limit' => $limit,
            );

            if ( $block instanceof expLayoutsBlock )
            {
                foreach ( expLayoutsBlockParameter::fetchByBlock( (int)$block->attribute( 'id' ) ) as $param )
                {
                    $name = (string)$param->attribute( 'name' );
                    $value = (string)$param->attribute( 'value' );
                    $decoded = @json_decode( $value, true );
                    $params[$name] = $decoded !== null ? $decoded : $value;
                }
                unset( $params['_exp_fields'] ); // the copy of the display settings is not a parameter
                if ( expLayoutsUIDisplaySettings::isAvailable() )
                    expLayoutsExtraFields::exportBlock( $block ); // reads the settings an older server wrote for the items
            }

            $queryType = isset( $params['query_type'] ) && trim( $params['query_type'] ) !== '' ? trim( $params['query_type'] ) : 'manual';

            if ( $queryType === 'manual' )
            {
                // hidden items too: the editor marks them
                $rawItems = expLayoutsCollectionItem::fetchByCollection( $collectionId, true );
                if ( expLayoutsUIDisplaySettings::isAvailable() )
                    $rawItems = expLayoutsExtraFields::withCopies( $collectionId, $rawItems );
                $wrappers = array();
                foreach ( $rawItems as $item )
                {
                    $valueId = (int)$item->attribute( 'value_id' );
                    if ( $valueId <= 0 )
                        continue;

                    $node = eZContentObjectTreeNode::fetch( $valueId );
                    if ( $node )
                        $wrappers[] = array( 'node' => $node, 'item_id' => (int)$item->attribute( 'id' ) ) + self::itemDisplay( $item );
                }

                $total = count( $wrappers );
                if ( $offset > 0 || $limit > 0 )
                    $wrappers = array_slice( $wrappers, $offset, $limit > 0 ? $limit : null );

                $pos = (int)$offset;
                foreach ( $wrappers as $wrapper )
                {
                    $resolved = self::resolveCollectionNode( $wrapper, $collection, false, $pos );
                    if ( $resolved )
                        $allItems[] = $resolved;
                    $pos++;
                }
            }
            else
            {
                $handler = expLayoutsQueryHandlerFactory::get( $queryType );
                if ( !$handler )
                    $handler = new expLayoutsManualQueryHandler();

                $queryResult = $handler->fetch( $params );
                if ( is_array( $queryResult ) && isset( $queryResult['items'] ) )
                {
                    $total = isset( $queryResult['total'] ) ? (int)$queryResult['total'] : count( $queryResult['items'] );
                    $pos = (int)$offset;
                    foreach ( $queryResult['items'] as $node )
                    {
                        $resolved = self::resolveCollectionNode( $node, $collection, true, $pos );
                        if ( $resolved )
                            $allItems[] = $resolved;
                        $pos++;
                    }
                }
            }
        }

        $result = self::collectionToArray( $collection, $block );
        $result['items'] = $allItems;
        $result['overflow_items'] = array();
        $result['total_count'] = $total;
        $result['item_count'] = count( $allItems );

        return $result;
    }

    protected static function resolveCollectionNode( $node, $collection = null, $isDynamic = false, $position = 0 )
    {
        $collectionItemId = 0;
        $display = array( 'visible' => true, 'visibility' => 'visible', 'item_view_type' => '' );

        if ( is_array( $node ) && isset( $node['node'] ) )
        {
            $display = array_intersect_key( $node, $display ) + $display;
            $collectionItemId = isset( $node['item_id'] ) ? (int)$node['item_id'] : 0;
            $node = $node['node'];
        }

        if ( !$node instanceof eZContentObjectTreeNode )
        {
            if ( is_object( $node ) && $node->hasAttribute( 'node_id' ) )
                $node = eZContentObjectTreeNode::fetch( (int)$node->attribute( 'node_id' ) );
            elseif ( is_array( $node ) && isset( $node['node_id'] ) )
                $node = eZContentObjectTreeNode::fetch( (int)$node['node_id'] );
        }

        if ( !$node instanceof eZContentObjectTreeNode )
            return null;

        $object = $node->object();
        $name = ( $object instanceof eZContentObject ) ? (string)$object->attribute( 'name' ) : (string)$node->attribute( 'name' );
        $cmsVisible = $object instanceof eZContentObject;
        $cmsUrl = '/content/view/full/' . (int)$node->attribute( 'node_id' );
        // With the siteaccess prefix (/admin/...) when there is one.
        eZURI::transformURI( $cmsUrl, false, 'relative', false );
        $urlAlias = (string)$node->urlAlias();
        $nodeId = (int)$node->attribute( 'node_id' );

        return array(
            'id' => $collectionItemId > 0 ? $collectionItemId : $nodeId,
            'collection_id' => ( $collection instanceof expLayoutsCollection ) ? (int)$collection->attribute( 'id' ) : 0,
            'value' => $nodeId,
            'value_id' => $nodeId,
            'value_type' => 'ez_location',
            'item_type' => $isDynamic ? 'dynamic' : 'manual',
            'position' => (int)$position,
            'name' => $name,
            'is_dynamic' => $isDynamic,
            'visible' => $display['visible'],
            'visibility' => $display['visibility'],
            'item_view_type' => $display['item_view_type'],
            'cms_visible' => $cmsVisible,
            'can_remove_item' => !$isDynamic,
            'cms_url' => $cmsUrl,
            'url' => $urlAlias,
            'slot_id' => null,
        );
    }

    protected static function defaultQueryParameters( $handler )
    {
        $parameters = array();
        if ( $handler && method_exists( $handler, 'getParameters' ) )
        {
            foreach ( $handler->getParameters() as $name => $definition )
            {
                $parameters[$name] = isset( $definition['default'] ) ? $definition['default'] : '';
            }
        }
        return $parameters;
    }

    protected static function normalizeQueryParameters( $handler, $parameters )
    {
        $normalized = array();
        if ( $handler && method_exists( $handler, 'getParameters' ) )
        {
            foreach ( $handler->getParameters() as $name => $definition )
            {
                $type = isset( $definition['type'] ) ? $definition['type'] : 'text';
                if ( $type === 'checkbox' )
                {
                    $normalized[$name] = isset( $parameters[$name] ) && ( $parameters[$name] === '1' || $parameters[$name] === 1 || $parameters[$name] === true || $parameters[$name] === 'on' ) ? '1' : '0';
                }
                elseif ( $type === 'multiselect' )
                {
                    $value = isset( $parameters[$name] ) ? $parameters[$name] : array();
                    $normalized[$name] = is_array( $value ) ? array_values( $value ) : ( $value !== '' ? array( $value ) : array() );
                }
                else
                {
                    $normalized[$name] = isset( $parameters[$name] ) ? trim( (string)$parameters[$name] ) : ( isset( $definition['default'] ) ? $definition['default'] : '' );
                }
            }
        }
        else
        {
            $normalized = $parameters;
        }
        return $normalized;
    }

    /**
     * The options of the item view type select of the Design tab and the one selected. netgen-layouts.js shows an
     * option only for the view types its data-master names, and hides the select (choosing the one left) when one
     * option is left for the selected view type.
     *
     * Every view type offers every item view type (and "Default of the view type", ''), except a view type the
     * settings limit (ViewTypeItemViewTypes[], $limits): it offers only the ones listed, and no ''. Selected is the
     * stored item view type, unless the block's view type is limited and does not list it: then its first one, which
     * saving the block stores.
     *
     * @param string[] $viewTypes the view types of the definition
     * @param array $itemViewTypes item view type => label (explayouts' itemViewTypes())
     * @param array $limits view type => item view types (explayouts' viewTypeItemViewTypes())
     * @param string $viewType the block's view type
     * @param string $stored the block's item view type
     * @return array array( 'options' => list of array( 'value', 'label', 'masters' ), 'selected' => value ); 'label' is
     *               false for the '' option and for a stored item view type the definition does not know
     */
    public static function itemViewTypeChoices( array $viewTypes, array $itemViewTypes, array $limits, $viewType, $stored )
    {
        $viewTypes = array_values( array_map( 'strval', $viewTypes ) );
        $limits = array_intersect_key( $limits, array_flip( $viewTypes ) );
        $unlimited = array_values( array_diff( $viewTypes, array_keys( $limits ) ) );
        $stored = (string)$stored;

        // a listed item view type the definition does not name is offered by its identifier
        foreach ( $limits as $listed )
            foreach ( $listed as $itemViewType )
                if ( !isset( $itemViewTypes[$itemViewType] ) )
                    $itemViewTypes[$itemViewType] = $itemViewType;

        $options = array();
        if ( !empty( $unlimited ) )
            $options[] = array( 'value' => '', 'label' => false, 'masters' => $unlimited );
        foreach ( $itemViewTypes as $itemViewType => $label )
        {
            $itemViewType = (string)$itemViewType;
            $masters = $unlimited;
            foreach ( $limits as $limitedViewType => $listed )
                if ( in_array( $itemViewType, $listed, true ) )
                    $masters[] = (string)$limitedViewType;
            if ( !empty( $masters ) )
                $options[] = array( 'value' => $itemViewType, 'label' => (string)$label, 'masters' => array_values( array_intersect( $viewTypes, $masters ) ) );
        }

        if ( isset( $limits[(string)$viewType] ) )
            $selected = in_array( $stored, $limits[(string)$viewType], true ) ? $stored : (string)$limits[(string)$viewType][0];
        else
            $selected = $stored;

        // A stored item view type the list does not offer stays selectable as it is where it is selected: without
        // this option the browser selected the first one and saving the block changed its item view unasked.
        if ( $selected !== '' && !isset( $itemViewTypes[$selected] ) && !empty( $unlimited ) )
            $options[] = array( 'value' => $selected, 'label' => false, 'masters' => $unlimited );

        return array( 'options' => $options, 'selected' => $selected );
    }

    /**
     * The parameters of a block for one tab of the editor's sidebar, with their stored values: 'content' (the
     * reference's group "content", [BlockDefinition_<id>] ContentParameters[] of explayouts) or 'design' (every
     * other parameter, and the standard design parameters every block has). Left out are the legacy query
     * parameters (the Content tab's query form edits them) and a parameter limited to view types none of which the
     * definition has.
     *
     * @return array( 'parameters' => array, 'values' => array, 'view_types' => array, 'view_type_names' => array,
     *                'handler' => object|false )
     */
    public static function blockFormParameters( $block, $group )
    {
        $definitionIdentifier = (string)$block->attribute( 'definition_identifier' );
        $blockInfo = expLayoutsBlockHandlerFactory::getBlockInfo( $definitionIdentifier );
        $viewTypes = is_array( $blockInfo ) && isset( $blockInfo['view_types'] ) ? $blockInfo['view_types'] : array( 'default' );
        // a block of a mail layout offers the view types offered for mail
        $viewTypes = self::viewTypesInLayout( $definitionIdentifier, $viewTypes, (int)$block->attribute( 'layout_id' ) );

        $handler = expLayoutsBlockHandlerFactory::get( $definitionIdentifier );
        $parameters = is_object( $handler ) ? $handler->getParameters() : array();
        // Every block has the standard design parameters (vertical whitespace, CSS class and ID, container); a
        // handler's own definition of one wins.
        $parameters = $parameters + expLayoutsStandardDesignParameters::get();

        $contentParameters = is_array( $blockInfo ) && isset( $blockInfo['content_parameters'] ) && is_array( $blockInfo['content_parameters'] )
            ? $blockInfo['content_parameters']
            : array();
        $legacyQueryParams = array( 'query_type', 'parent_node_id', 'node_id', 'limit', 'offset', 'class_filter', 'sort' );
        // HiddenParameters[] of the definition (explayouts' factory): parameters the design's templates do not read,
        // left out of both tabs; they keep their stored value, as only the parameters a form posts are saved
        $hiddenParameters = is_array( $blockInfo ) && isset( $blockInfo['hidden_parameters'] ) && is_array( $blockInfo['hidden_parameters'] )
            ? $blockInfo['hidden_parameters']
            : array();
        $viewTypeHiddenParameters = is_array( $blockInfo ) && isset( $blockInfo['view_type_hidden_parameters'] ) && is_array( $blockInfo['view_type_hidden_parameters'] )
            ? $blockInfo['view_type_hidden_parameters']
            : array();
        foreach ( $parameters as $name => $definition )
        {
            if ( in_array( (string)$name, $hiddenParameters, true ) )
            {
                unset( $parameters[$name] );
                continue;
            }
            $inContent = in_array( (string)$name, $contentParameters, true );
            // node_id is a query parameter of the list blocks, but the content of a "Single content" block
            if ( ( in_array( $name, $legacyQueryParams, true ) && !$inContent )
                 || ( $group === 'content' ) !== $inContent )
            {
                unset( $parameters[$name] );
                continue;
            }
            if ( is_array( $definition ) && isset( $definition['view_type'] ) && (string)$definition['view_type'] !== ''
                 && !array_intersect( array_map( 'trim', explode( ',', (string)$definition['view_type'] ) ), $viewTypes ) )
            {
                unset( $parameters[$name] );
                continue;
            }
            // ViewTypeHiddenParameters[] of the definition (explayouts' factory): the view types that do not offer this
            // parameter, as Netgen Layouts' valid_parameters. Its view_type then names the others, and the editor shows
            // it only while one of them is selected (data-view-type); offered by none, it is left out.
            $hiddenFor = array();
            foreach ( $viewTypeHiddenParameters as $hidingViewType => $hiddenNames )
                if ( in_array( (string)$name, (array)$hiddenNames, true ) )
                    $hiddenFor[] = (string)$hidingViewType;
            if ( !empty( $hiddenFor ) && is_array( $definition ) )
            {
                $offeredBy = isset( $definition['view_type'] ) && (string)$definition['view_type'] !== ''
                    ? array_values( array_intersect( array_map( 'trim', explode( ',', (string)$definition['view_type'] ) ), $viewTypes ) )
                    : $viewTypes;
                $offeredBy = array_values( array_diff( $offeredBy, $hiddenFor ) );
                if ( empty( $offeredBy ) )
                    unset( $parameters[$name] );
                else
                    $parameters[$name]['view_type'] = implode( ',', $offeredBy );
            }
        }

        $values = array();
        foreach ( $parameters as $name => $definition )
            $values[$name] = isset( $definition['default'] ) ? $definition['default'] : '';
        foreach ( expLayoutsBlockParameter::fetchByBlock( (int)$block->attribute( 'id' ) ) as $param )
        {
            $name = (string)$param->attribute( 'name' );
            if ( isset( $parameters[$name] ) || self::isChildParameter( $parameters, $name ) )
                $values[$name] = (string)$param->attribute( 'value' );
        }

        return array(
            'parameters' => $parameters,
            'values' => $values,
            'view_types' => $viewTypes,
            'view_type_names' => is_array( $blockInfo ) && isset( $blockInfo['view_type_names'] ) && is_array( $blockInfo['view_type_names'] ) ? $blockInfo['view_type_names'] : array(),
            'handler' => $handler,
        );
    }

    /** Is $name a child of one of the compound $parameters (at any depth)? */
    protected static function isChildParameter( array $parameters, $name )
    {
        foreach ( $parameters as $definition )
        {
            if ( is_array( $definition ) && isset( $definition['children'] ) && is_array( $definition['children'] )
                 && ( isset( $definition['children'][$name] ) || self::isChildParameter( $definition['children'], $name ) ) )
                return true;
        }
        return false;
    }

    public static function buildQueryParameterTree( $handler )
    {
        $definitions = ( $handler && method_exists( $handler, 'getParameters' ) ) ? $handler->getParameters() : array();

        $compoundMap = array(
            'use_topic_from_current_content' => array( 'reverse' => true, 'children' => array( 'topic_content_id' ) ),
            'use_current_location' => array( 'reverse' => true, 'children' => array( 'parent_location_id' ) ),
            'filter_by_content_type' => array( 'reverse' => false, 'children' => array( 'content_types', 'content_types_filter' ) ),
            'filter_by_section' => array( 'reverse' => false, 'children' => array( 'sections' ) ),
            'filter_by_object_state' => array( 'reverse' => false, 'children' => array( 'object_states' ) ),
        );

        $basic = array( 'use_topic_from_current_content', 'use_current_location', 'sort_type', 'sort_direction' );
        $advanced = array();

        $tree = array();
        $used = array();

        // Mark compound children as used so they are rendered only inside their parent.
        foreach ( $compoundMap as $parentName => $compoundInfo )
        {
            if ( isset( $definitions[$parentName] ) )
            {
                foreach ( $compoundInfo['children'] as $childName )
                {
                    if ( isset( $definitions[$childName] ) )
                        $used[$childName] = true;
                }
            }
        }

        foreach ( $definitions as $name => $definition )
        {
            if ( isset( $used[$name] ) )
                continue;

            $def = $definition;
            if ( isset( $compoundMap[$name] ) )
            {
                $def['type'] = 'compound_checkbox';
                $def['no_self'] = true;
                $def['reverse'] = $compoundMap[$name]['reverse'];
                $def['children'] = array();
                foreach ( $compoundMap[$name]['children'] as $childName )
                {
                    if ( isset( $definitions[$childName] ) )
                        $def['children'][$childName] = $definitions[$childName];
                }
            }

            $tree[$name] = $def;
            $used[$name] = true;

            if ( in_array( $name, $basic ) || ( isset( $compoundMap[$name] ) && in_array( $name, $basic ) ) )
            {
                // non-advanced
            }
            else
            {
                $advanced[] = $name;
            }
        }

        // Order basic params explicitly; any that are not in the tree are skipped.
        $orderedBasic = array();
        foreach ( $basic as $name )
        {
            if ( isset( $tree[$name] ) )
                $orderedBasic[] = $name;
        }

        return array( 'tree' => $tree, 'basic' => $orderedBasic, 'advanced' => $advanced );
    }

    protected static function handleRules( $parts )
    {
        $id = isset( $parts[0] ) ? (int)$parts[0] : 0;
        $sub = isset( $parts[1] ) ? $parts[1] : '';
        $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : 'GET';
        $service = new expLayoutsCoreRuleService();

        if ( $method === 'GET' )
        {
            if ( $id > 0 )
            {
                $rule = $service->load( $id );
                return self::response( $rule ? self::ruleToArray( $rule ) : array( 'error' => 'Rule not found.' ), $rule ? 200 : 404 );
            }

            $group = self::requestedGroup();
            $rules = array();
            foreach ( $service->listAll() as $candidate )
            {
                if ( self::ruleInGroup( $candidate, $group ) )
                    $rules[] = $candidate;
            }
            return self::response( array( 'values' => array_map( array( __CLASS__, 'ruleToArray' ), $rules ), 'total' => count( $rules ) ) );
        }

        if ( $method === 'POST' && $id === 0 )
        {
            $data = self::requestData();
            $layoutId = isset( $data['layout_id'] ) ? (int)$data['layout_id'] : 0;
            $priority = isset( $data['priority'] ) ? (int)$data['priority'] : 0;
            $enabled = isset( $data['enabled'] ) ? $data['enabled'] : ( isset( $data['is_enabled'] ) ? $data['is_enabled'] : true );

            $rule = $service->create( $layoutId, $priority, $enabled ? 1 : 0 );
            $ruleId = (int)$rule->attribute( 'id' );
            $service->setTargets( $ruleId, self::normalizeRuleTargets( $data ) );
            $service->setConditions( $ruleId, self::normalizeRuleConditions( $data ) );

            return self::response( self::ruleToArray( $service->load( $ruleId ) ), 201 );
        }

        if ( ( $method === 'PUT' || $method === 'PATCH' ) && $id > 0 )
        {
            $data = self::requestData();
            $updates = array();
            if ( isset( $data['layout_id'] ) )
                $updates['layout_id'] = (int)$data['layout_id'];
            if ( isset( $data['priority'] ) )
                $updates['priority'] = (int)$data['priority'];
            if ( isset( $data['enabled'] ) )
                $updates['enabled'] = $data['enabled'] ? 1 : 0;
            elseif ( isset( $data['is_enabled'] ) )
                $updates['enabled'] = $data['is_enabled'] ? 1 : 0;

            $rule = $service->update( $id, $updates );
            if ( !$rule )
                return self::response( array( 'error' => 'Rule not found.' ), 404 );

            $service->setTargets( $id, self::normalizeRuleTargets( $data ) );
            $service->setConditions( $id, self::normalizeRuleConditions( $data ) );

            return self::response( self::ruleToArray( $service->load( $id ) ), 200 );
        }

        if ( $method === 'POST' && $id > 0 && $sub === 'copy' )
        {
            $copy = $service->copy( $id );
            if ( !$copy )
                return self::response( array( 'error' => 'Rule not found.' ), 404 );
            return self::response( self::ruleToArray( $copy ), 201 );
        }

        if ( $method === 'DELETE' && $id > 0 )
        {
            if ( !$service->delete( $id ) )
                return self::response( array( 'error' => 'Rule not found.' ), 404 );
            return self::response( array( 'deleted' => true ), 204 );
        }

        return self::response( array( 'error' => 'Unsupported method.' ), 405 );
    }

    protected static function normalizeRuleTargets( $data )
    {
        $out = array();
        $items = isset( $data['targets'] ) && is_array( $data['targets'] ) ? $data['targets'] : array();
        foreach ( $items as $item )
        {
            if ( !is_array( $item ) )
                continue;
            $type = isset( $item['type'] ) ? $item['type'] : ( isset( $item['target_type'] ) ? $item['target_type'] : '' );
            $value = isset( $item['value'] ) ? $item['value'] : ( isset( $item['target_value'] ) ? $item['target_value'] : '' );
            // only types the resolver knows: an unknown target type was stored and never (a target) or, before the
            // resolver refused unknown conditions, always (a condition) matched
            if ( !is_string( $type ) || !is_scalar( $value ) || !in_array( trim( $type ), self::knownTypes( 'target' ), true ) )
                continue;
            $out[] = array( 'type' => trim( $type ), 'value' => (string)$value );
        }
        return $out;
    }

    protected static function normalizeRuleConditions( $data )
    {
        $out = array();
        $items = isset( $data['conditions'] ) && is_array( $data['conditions'] ) ? $data['conditions'] : array();
        foreach ( $items as $item )
        {
            if ( !is_array( $item ) )
                continue;
            $type = isset( $item['type'] ) ? $item['type'] : ( isset( $item['condition_type'] ) ? $item['condition_type'] : '' );
            $value = isset( $item['value'] ) ? $item['value'] : ( isset( $item['condition_value'] ) ? $item['condition_value'] : '' );
            // only types the resolver knows: an unknown condition type was stored and never (a target) or, before the
            // resolver refused unknown conditions, always (a condition) matched
            if ( !is_string( $type ) || !is_scalar( $value ) || !in_array( trim( $type ), self::knownTypes( 'condition' ), true ) )
                continue;
            $out[] = array( 'type' => trim( $type ), 'value' => (string)$value );
        }
        return $out;
    }

    protected static function handleMappings( $parts )
    {
        $service = new expLayoutsCoreRuleService();
        $rules = $service->listAll();
        $counts = array();
        $group = self::requestedGroup();
        foreach ( $rules as $rule )
        {
            if ( !self::ruleInGroup( $rule, $group ) )
                continue;
            $layoutId = (int)$rule->attribute( 'layout_id' );
            $counts[$layoutId] = isset( $counts[$layoutId] ) ? $counts[$layoutId] + 1 : 1;
        }

        $values = array();
        foreach ( $counts as $layoutId => $count )
        {
            $values[] = array( 'layout_id' => $layoutId, 'count' => $count );
        }

        return self::response( array( 'values' => $values, 'total' => count( $values ) ) );
    }

    public static function ruleToArray( $rule )
    {
        if ( !$rule )
            return null;

        $targets = array();
        foreach ( $rule->targets() as $target )
        {
            $targets[] = array(
                'id' => (int)$target->attribute( 'id' ),
                'target_type' => (string)$target->attribute( 'target_type' ),
                'target_value' => (string)$target->attribute( 'target_value' ),
            );
        }

        $conditions = array();
        foreach ( $rule->conditions() as $condition )
        {
            $conditions[] = array(
                'id' => (int)$condition->attribute( 'id' ),
                'condition_type' => (string)$condition->attribute( 'condition_type' ),
                'condition_value' => (string)$condition->attribute( 'condition_value' ),
            );
        }

        return array(
            'id' => (int)$rule->attribute( 'id' ),
            'layout_id' => (int)$rule->attribute( 'layout_id' ),
            'priority' => (int)$rule->attribute( 'priority' ),
            'enabled' => (bool)$rule->attribute( 'enabled' ),
            // false for a rule naming a mail layout: the resolver never draws a mail layout for a page
            'applicable' => self::layoutGroupOfId( (int)$rule->attribute( 'layout_id' ) ) !== 'mail',
            'targets' => $targets,
            'conditions' => $conditions,
        );
    }

    public static function layoutToArray( $layout )
    {
        if ( !$layout )
            return null;

        $layoutId = (int)$layout->attribute( 'id' );
        $status = (int)$layout->attribute( 'status' );
        $layoutType = (string)$layout->attribute( 'layout_type' );
        $hasPublishedState = expLayoutsLayout::fetchByIdentifier( (string)$layout->attribute( 'identifier' ), 2 ) !== false;

        $zoneObjects = expLayoutsZone::fetchByLayout( $layoutId, null );
        $existingZones = array();
        foreach ( $zoneObjects as $zone )
        {
            $existingZones[(string)$zone->attribute( 'identifier' )] = $zone;
        }

        // A zone the layout type defines but the layout lacks is added here, which
        // writes to the database: only for a user who may change layouts. For the
        // others the zone is left out of the answer below.
        $position = 1;
        $mayRepair = self::hasEditAccess();
        foreach ( expLayoutsLayoutType::getZones( $layoutType ) as $zoneIdentifier )
        {
            if ( $mayRepair && !isset( $existingZones[$zoneIdentifier] ) )
            {
                $newZone = expLayoutsZone::create( $layoutId, $zoneIdentifier, $status );
                $newZone->setAttribute( 'position', $position );
                $newZone->store();
                $existingZones[$zoneIdentifier] = $newZone;
            }
            $position++;
        }

        $zones = array();
        $zoneHtmlParts = array();
        foreach ( expLayoutsLayoutType::getZones( $layoutType ) as $zoneIdentifier )
        {
            if ( !isset( $existingZones[$zoneIdentifier] ) )
                continue;

            $zone = $existingZones[$zoneIdentifier];
            $blockIds = array();
            foreach ( self::fetchOwnTopLevelBlocksForZone( $zone ) as $block )
            {
                $blockIds[] = (int)$block->attribute( 'id' );
            }

            // A linked zone reports the link and no blocks of its own. The
            // editor keys "inherited" off linked_zone_identifier and pulls the
            // shared layout's blocks itself, through the zone-blocks endpoint.
            $zones[] = array(
                'identifier' => $zoneIdentifier,
                'name' => $zoneIdentifier,
                'block_ids' => $blockIds,
                'linked_layout_id' => $zone->isLinked() ? self::publishedLayoutId( (int)$zone->attribute( 'linked_layout_id' ) ) : null,
                'linked_zone_identifier' => $zone->isLinked() ? (string)$zone->attribute( 'linked_zone_identifier' ) : null,
            );

            $zoneHtmlParts[] = '<div class="zone" data-zone="' . htmlspecialchars( $zoneIdentifier, ENT_QUOTES, 'UTF-8' ) . '"></div>';
        }

        $zonesWithAllowed = array();
        foreach ( $zones as $zone )
        {
            $zone['allowed_block_definitions'] = true;
            $zonesWithAllowed[] = $zone;
        }

        return array(
            'id' => $layoutId,
            'identifier' => (string)$layout->attribute( 'identifier' ),
            'name' => (string)$layout->attribute( 'name' ),
            'type' => $layoutType,
            'layout_type' => $layoutType,
            'group' => expLayoutsLayoutType::getGroup( $layoutType ),
            'description' => expLayoutsUIDisplaySettings::isAvailable() ? expLayoutsExtraFields::description( $layout ) : '',
            'status' => $status,
            'published' => $status === 2,
            'shared' => (int)$layout->attribute( 'shared' ) === 1,
            'has_published_state' => $hasPublishedState,
            'has_archived_state' => class_exists( 'expLayoutsHistory' ) && expLayoutsHistory::versions( $layout ) !== array(),
            'created' => (int)$layout->attribute( 'created' ),
            'modified' => (int)$layout->attribute( 'modified' ),
            'zones' => $zonesWithAllowed,
            'html' => implode( "\n", $zoneHtmlParts ),
            'available_locales' => array( 'eng' => 'English' ),
            'main_locale' => 'eng',
            'locale' => 'eng',
        );
    }

    protected static function handleTransfer( $parts )
    {
        $action = isset( $parts[0] ) ? $parts[0] : '';

        if ( $action === 'export' )
        {
            $id = isset( $parts[1] ) ? (int)$parts[1] : 0;
            if ( $id <= 0 )
                return self::response( array( 'error' => 'Missing layout id.' ), 400 );

            $layout = expLayoutsLayout::fetch( $id );
            if ( !$layout instanceof expLayoutsLayout )
                return self::response( array( 'error' => 'Layout not found.' ), 404 );

            return self::response( self::exportLayout( $layout ) );
        }

        if ( $action === 'import' )
        {
            // The one writer not behind a method check of its own: requestData() reads
            // php://input for any method, so a GET with a body imported a layout past
            // the dispatcher's edit check. It needs POST and edit here, at the action.
            $refusal = self::checkChangeRequest( array( 'POST' ) );
            if ( $refusal !== null )
                return $refusal;

            $data = self::requestData();
            if ( empty( $data ) )
                return self::response( array( 'error' => 'Missing import payload.' ), 400 );

            $error = '';
            $report = array();
            $layout = self::importLayout( $data, $error, $report );
            if ( !$layout instanceof expLayoutsLayout )
                return self::response( array( 'error' => $error !== '' ? $error : 'Import failed.' ), $error === 'Import failed.' ? 500 : 400 );

            $result = self::exportLayout( $layout );
            // the languages of the file the site has no content language for: imported and kept
            $result['import_report'] = array( 'unknown_languages' => isset( $report['unknown_languages'] ) ? $report['unknown_languages'] : array() );
            return self::response( $result );
        }

        return self::response( array( 'error' => 'Unknown transfer action.' ), 404 );
    }

    protected static function exportLayout( expLayoutsLayout $layout )
    {
        $layoutId = (int)$layout->attribute( 'id' );
        $result = self::objectToArray( $layout );
        // version 2: the main language of the layout and the translations of each block (a file without a version
        // is an older one and imports without them)
        $withTranslations = class_exists( 'expLayoutsTranslationTransfer' ) && method_exists( $layout, 'mainLanguageCode' );
        if ( $withTranslations )
        {
            $result['version'] = 2;
            $result['main_language'] = $layout->mainLanguageCode();
        }

        $zones = array();
        foreach ( expLayoutsZone::fetchByLayout( $layoutId ) as $zone )
        {
            $zoneData = self::objectToArray( $zone );
            // the shared layout by its identifier too, which an import on another installation can resolve
            $zoneData['linked_layout_identifier'] = null;
            if ( (int)$zone->attribute( 'linked_layout_id' ) > 0 )
            {
                $linked = expLayoutsLayout::fetch( (int)$zone->attribute( 'linked_layout_id' ) );
                $zoneData['linked_layout_identifier'] = $linked instanceof expLayoutsLayout ? (string)$linked->attribute( 'identifier' ) : null;
            }
            $zoneData['blocks'] = array();
            foreach ( expLayoutsBlock::fetchByZone( $zone->attribute( 'id' ) ) as $block )
            {
                $blockData = self::objectToArray( $block );
                $blockId = (int)$block->attribute( 'id' );
                $blockData['parameters'] = self::listToArrays( expLayoutsBlockParameter::fetchByBlock( $blockId ) );
                // the settings that are not the default, not the raw columns and not their copy among the parameters
                $extra = expLayoutsUIDisplaySettings::isAvailable();
                $blockData = array_diff_key( $blockData, array( 'config' => 1, 'always_available' => 1, 'translatable' => 1 ) )
                    + ( $extra ? expLayoutsExtraFields::exportBlock( $block ) : array() );
                $blockData['parameters'] = array_values( array_filter( $blockData['parameters'], function ( $parameter ) {
                    return !isset( $parameter['name'] ) || $parameter['name'] !== '_exp_fields';
                } ) );
                if ( $withTranslations )
                {
                    $translations = expLayoutsTranslationTransfer::exportBlock( $blockId );
                    $blockData['translations'] = $translations ? $translations : new stdClass();
                }
                $blockData['collection'] = array();
                $collection = expLayoutsCollection::fetchByBlock( $blockId );
                if ( $collection instanceof expLayoutsCollection )
                {
                    $collectionData = self::objectToArray( $collection );
                    $collectionData['items'] = array();
                    $items = expLayoutsCollectionItem::fetchByCollection( $collection->attribute( 'id' ) );
                    foreach ( $extra ? expLayoutsExtraFields::withCopies( $collection->attribute( 'id' ), $items ) : $items as $item )
                        $collectionData['items'][] = array_diff_key( self::objectToArray( $item ), array( 'view_type' => 1, 'config' => 1 ) )
                            + ( $extra ? expLayoutsExtraFields::exportItem( $item ) : array() );
                    $blockData['collection'] = $collectionData;
                }
                $zoneData['blocks'][] = $blockData;
            }
            $zones[] = $zoneData;
        }
        $result['zones'] = $zones;

        $result['rules'] = self::rulesForLayout( $layoutId );

        return $result;
    }

    /** Target types the resolver knows (expLayoutsResolver::TARGET_TYPES); the list for an explayouts without it */
    const KNOWN_TARGET_TYPES = array( 'path', 'path_prefix', 'path_info_prefix', 'path_regex', 'node', 'subtree', 'route',
                                      'module', 'module_view' );

    /** Condition types the resolver knows (expLayoutsResolver::CONDITION_TYPES), likewise */
    const KNOWN_CONDITION_TYPES = array( 'siteaccess', 'class', 'content_type', 'ibexa_content_type', 'query_parameter',
                                         'route_parameter', 'time' );

    protected static function knownTypes( $kind )
    {
        if ( class_exists( 'expLayoutsResolver' ) && defined( 'expLayoutsResolver::' . strtoupper( $kind ) . '_TYPES' ) )
            return constant( 'expLayoutsResolver::' . strtoupper( $kind ) . '_TYPES' );
        return $kind === 'target' ? self::KNOWN_TARGET_TYPES : self::KNOWN_CONDITION_TYPES;
    }

    /**
     * The parameters of an exported block as name => value, from either form: a list of array( 'name' => ...,
     * 'value' => ... ) (this API's export) or a map (the export of explayouts' layout list, expLayoutsExporter).
     *
     * @param mixed $parameters
     * @return array
     */
    public static function importParameterMap( $parameters )
    {
        if ( !is_array( $parameters ) )
            return array();
        $map = array();
        foreach ( $parameters as $key => $parameter )
        {
            if ( is_array( $parameter ) && isset( $parameter['name'] ) && is_scalar( $parameter['name'] ) )
                $map[(string)$parameter['name']] = isset( $parameter['value'] ) && is_scalar( $parameter['value'] ) ? (string)$parameter['value'] : '';
            elseif ( is_string( $key ) && ( is_scalar( $parameter ) || $parameter === null ) )
                $map[$key] = (string)$parameter;
        }
        return $map;
    }

    /**
     * What keeps an export from being imported, before anything is written: an empty list when nothing does.
     * Accepts this API's export (no version, or 2) and the one of explayouts' layout list ("version": 1 or 2).
     *
     * @param mixed $data
     * @return string[]
     */
    public static function importProblems( $data )
    {
        if ( !is_array( $data ) )
            return array( 'Invalid import payload.' );
        // the rules of explayouts' importer, so both imports refuse the same exports; the checks below are for an
        // explayouts without it
        if ( class_exists( 'expLayoutsImporter' ) && method_exists( 'expLayoutsImporter', 'validate' ) )
            return expLayoutsImporter::validate( $data );
        if ( isset( $data['version'] ) && !in_array( (int)$data['version'], array( 1, 2 ), true ) )
            return array( 'Unsupported export version.' );
        foreach ( array( 'identifier', 'name', 'layout_type' ) as $key )
        {
            if ( !isset( $data[$key] ) || !is_scalar( $data[$key] ) || trim( (string)$data[$key] ) === '' )
                return array( 'Missing required field: ' . $key );
        }
        if ( !is_string( $data['layout_type'] ) || expLayoutsLayoutType::getTypeInfo( $data['layout_type'] ) === false )
            return array( 'Unknown layout type: ' . $data['layout_type'] );
        if ( isset( $data['zones'] ) && !is_array( $data['zones'] ) )
            return array( 'Invalid zones.' );

        $problems = array();
        foreach ( isset( $data['zones'] ) ? $data['zones'] : array() as $zoneData )
        {
            if ( !is_array( $zoneData ) || !isset( $zoneData['identifier'] ) || !is_scalar( $zoneData['identifier'] ) )
            {
                $problems[] = 'Invalid zone.';
                continue;
            }
            foreach ( isset( $zoneData['blocks'] ) && is_array( $zoneData['blocks'] ) ? $zoneData['blocks'] : array() as $blockData )
            {
                $definition = is_array( $blockData ) && isset( $blockData['definition_identifier'] ) ? $blockData['definition_identifier'] : null;
                if ( !is_string( $definition ) || expLayoutsBlockHandlerFactory::getBlockInfo( $definition ) === false )
                {
                    $problems[] = 'Unknown block type: ' . ( is_scalar( $definition ) ? $definition : '?' );
                    continue;
                }
                foreach ( array( 'name', 'view_type', 'position' ) as $key )
                {
                    if ( isset( $blockData[$key] ) && !is_scalar( $blockData[$key] ) )
                        $problems[] = 'Invalid block field: ' . $key;
                }
                if ( isset( $blockData['parameters'] ) && !is_array( $blockData['parameters'] ) )
                    $problems[] = 'Invalid block field: parameters';
            }
        }
        return array_values( array_unique( $problems ) );
    }

    /**
     * The return_to of the editor when it is a path on this site (/..., not //host or /\host, no scheme, no control
     * characters); '' otherwise. The editor returns there, also with location.replace() as it loads.
     *
     * @param mixed $uri
     * @return string
     */
    public static function safeReturnTo( $uri )
    {
        $uri = is_string( $uri ) ? trim( $uri ) : '';
        if ( $uri === '' || $uri[0] !== '/' || preg_match( '/[\x00-\x20\x7F]/', $uri ) )
            return '';
        if ( isset( $uri[1] ) && ( $uri[1] === '/' || $uri[1] === '\\' ) )
            return '';
        return $uri;
    }

    /**
     * Imports an export as a new layout: always a draft with draft zones and blocks, whatever the export says; the
     * layout type and every block definition must be ones of the settings, a view type one of its block's; rules
     * come along disabled with the known target and condition types only, so nothing is live before an editor
     * decides. One transaction: a failure halfway leaves nothing behind.
     *
     * @param mixed $data
     * @param string &$error why nothing was imported
     * @param array &$report "unknown_languages": the languages of the file the site has no content language for
     * @return expLayoutsLayout|false
     */
    protected static function importLayout( $data, &$error = null, &$report = null )
    {
        $problems = self::importProblems( $data );
        if ( $problems )
        {
            $error = implode( ' ', $problems );
            return false;
        }

        $report = array( 'unknown_languages' => array() );
        $db = eZDB::instance();
        $db->begin();
        try
        {
            $layout = self::writeImportedLayout( $data, $report['unknown_languages'] );
        }
        catch ( Throwable $e )
        {
            if ( class_exists( 'eZDebug' ) )
                eZDebug::writeError( 'Layout import failed: ' . $e->getMessage(), __METHOD__ );
            // a failed query may have ended the transaction already
            if ( !method_exists( $db, 'transactionCounter' ) || $db->transactionCounter() > 0 )
                $db->rollback();
            $error = 'Import failed.';
            return false;
        }
        if ( $db->commit() === false )
        {
            if ( class_exists( 'eZDebug' ) )
                eZDebug::writeError( 'Layout import failed: the transaction was not committed', __METHOD__ );
            $error = 'Import failed.';
            return false;
        }
        return $layout;
    }

    protected static function writeImportedLayout( array $data, array &$unknownLanguages = array() )
    {
        $identifier = (string)$data['identifier'];
        $existing = expLayoutsLayout::fetchByIdentifier( $identifier, 2 );
        if ( $existing instanceof expLayoutsLayout )
            $identifier .= '_import_' . time();

        $layout = expLayoutsLayout::create( $identifier, (string)$data['name'], $data['layout_type'] );
        $layout->setAttribute( 'status', 1 );
        // the main language the file names; a file without one leaves the site's
        if ( class_exists( 'expLayoutsTranslationTransfer' ) )
            expLayoutsTranslationTransfer::applyMainLanguage( $layout, $data, $unknownLanguages );
        $extra = expLayoutsUIDisplaySettings::isAvailable();
        if ( $extra )
            expLayoutsExtraFields::setDescription( $layout, isset( $data['description'] ) && is_scalar( $data['description'] ) ? $data['description'] : '' );
        $layout->store();
        $layoutId = (int)$layout->attribute( 'id' );

        foreach ( isset( $data['zones'] ) ? $data['zones'] : array() as $zoneData )
        {
            $zoneIdentifier = (string)$zoneData['identifier'];
            $zone = expLayoutsZone::create( $layoutId, $zoneIdentifier, 1 );
            if ( isset( $zoneData['position'] ) )
                $zone->setAttribute( 'position', (int)$zoneData['position'] );
            // a shared layout by its identifier only: a row id of another installation names an unrelated layout
            $linkedLayoutId = 0;
            if ( isset( $zoneData['linked_layout_identifier'] ) && is_scalar( $zoneData['linked_layout_identifier'] ) && (string)$zoneData['linked_layout_identifier'] !== '' )
            {
                $linkedLayout = expLayoutsLayout::fetchByIdentifier( (string)$zoneData['linked_layout_identifier'], 2 );
                $linkedLayoutId = $linkedLayout instanceof expLayoutsLayout ? (int)$linkedLayout->attribute( 'id' ) : 0;
            }
            if ( $linkedLayoutId > 0 )
            {
                $zone->setAttribute( 'linked_layout_id', $linkedLayoutId );
                $zone->setAttribute( 'linked_zone_identifier',
                    isset( $zoneData['linked_zone_identifier'] ) && is_scalar( $zoneData['linked_zone_identifier'] ) ? (string)$zoneData['linked_zone_identifier'] : $zoneIdentifier );
            }
            $zone->store();
            $zoneId = (int)$zone->attribute( 'id' );

            foreach ( isset( $zoneData['blocks'] ) && is_array( $zoneData['blocks'] ) ? $zoneData['blocks'] : array() as $blockData )
            {
                if ( class_exists( 'expLayoutsExtraFields' ) )
                    $blockData = expLayoutsExtraFields::importData( $blockData );
                $definitionIdentifier = $blockData['definition_identifier'];
                $name = isset( $blockData['name'] ) && is_scalar( $blockData['name'] ) ? (string)$blockData['name'] : '';
                $block = expLayoutsBlock::create( $zoneId, $layoutId, $definitionIdentifier, $name );
                $block->setAttribute( 'status', 1 );
                if ( isset( $blockData['position'] ) )
                    $block->setAttribute( 'position', (int)$blockData['position'] );
                if ( isset( $blockData['view_type'] ) && is_string( $blockData['view_type'] ) )
                {
                    $info = expLayoutsBlockHandlerFactory::getBlockInfo( $definitionIdentifier );
                    $viewTypes = is_array( $info ) && isset( $info['view_types'] ) && is_array( $info['view_types'] ) ? $info['view_types'] : array( 'default' );
                    if ( in_array( $blockData['view_type'], $viewTypes, true ) )
                        $block->setAttribute( 'view_type', $blockData['view_type'] );
                }
                if ( $extra )
                    expLayoutsExtraFields::importBlock( $block, $blockData );
                $block->store();
                $blockId = (int)$block->attribute( 'id' );

                foreach ( self::importParameterMap( isset( $blockData['parameters'] ) ? $blockData['parameters'] : array() ) as $paramName => $paramValue )
                    expLayoutsBlockParameter::set( $blockId, $paramName, $paramValue );

                if ( isset( $blockData['translations'] ) && class_exists( 'expLayoutsTranslationTransfer' ) )
                    expLayoutsTranslationTransfer::importBlock( $blockId, $blockData['translations'], $unknownLanguages );

                // an empty list (this API's export) or false (explayouts') is no collection
                if ( isset( $blockData['collection'] ) && is_array( $blockData['collection'] ) && $blockData['collection'] )
                {
                    $collectionData = $blockData['collection'];
                    $collectionType = isset( $collectionData['collection_type'] ) && is_string( $collectionData['collection_type'] ) ? $collectionData['collection_type'] : 'manual';
                    $collection = expLayoutsCollection::create( $blockId, $collectionType );
                    if ( isset( $collectionData['offset_value'] ) )
                        $collection->setAttribute( 'offset_value', (int)$collectionData['offset_value'] );
                    if ( isset( $collectionData['limit_value'] ) )
                        $collection->setAttribute( 'limit_value', (int)$collectionData['limit_value'] );
                    $collection->store();
                    $collectionId = (int)$collection->attribute( 'id' );

                    foreach ( isset( $collectionData['items'] ) && is_array( $collectionData['items'] ) ? $collectionData['items'] : array() as $itemData )
                    {
                        $valueId = is_array( $itemData ) && isset( $itemData['value_id'] ) ? (int)$itemData['value_id'] : 0;
                        if ( $valueId <= 0 )
                            continue;
                        $valueType = isset( $itemData['value_type'] ) && is_string( $itemData['value_type'] ) ? $itemData['value_type'] : 'ez_content';
                        $itemType = isset( $itemData['item_type'] ) && is_string( $itemData['item_type'] ) ? $itemData['item_type'] : 'manual';
                        $item = expLayoutsCollectionItem::create( $collectionId, $valueId, $valueType, $itemType );
                        if ( isset( $itemData['position'] ) )
                            $item->setAttribute( 'position', (int)$itemData['position'] );
                        if ( $extra )
                            expLayoutsExtraFields::importItem( $item, $itemData );
                        $item->store();
                    }
                }
                if ( $extra )
                    expLayoutsExtraFields::writeCopy( $block, true );
            }
        }

        foreach ( isset( $data['rules'] ) && is_array( $data['rules'] ) ? $data['rules'] : array() as $ruleData )
        {
            if ( !is_array( $ruleData ) )
                continue;
            $priority = isset( $ruleData['priority'] ) ? (int)$ruleData['priority'] : null;
            $rule = expLayoutsRule::create( $layoutId, $priority );
            // disabled: an imported rule would otherwise take pages over as soon as the draft is published
            $rule->setAttribute( 'enabled', 0 );
            $rule->store();
            $ruleId = (int)$rule->attribute( 'id' );

            foreach ( isset( $ruleData['targets'] ) && is_array( $ruleData['targets'] ) ? $ruleData['targets'] : array() as $target )
            {
                $type = is_array( $target ) && isset( $target['target_type'] ) && is_string( $target['target_type'] ) ? $target['target_type'] : '';
                $value = is_array( $target ) && isset( $target['target_value'] ) && is_scalar( $target['target_value'] ) ? (string)$target['target_value'] : '';
                if ( in_array( $type, self::knownTypes( 'target' ), true ) )
                    expLayoutsRuleTarget::create( $ruleId, $type, $value )->store();
            }
            foreach ( isset( $ruleData['conditions'] ) && is_array( $ruleData['conditions'] ) ? $ruleData['conditions'] : array() as $condition )
            {
                $type = is_array( $condition ) && isset( $condition['condition_type'] ) && is_string( $condition['condition_type'] ) ? $condition['condition_type'] : '';
                $value = is_array( $condition ) && isset( $condition['condition_value'] ) && is_scalar( $condition['condition_value'] ) ? (string)$condition['condition_value'] : '';
                if ( in_array( $type, self::knownTypes( 'condition' ), true ) )
                    expLayoutsRuleCondition::create( $ruleId, $type, $value )->store();
            }
        }

        return $layout;
    }

    protected static function handleContentBrowser( $parts )
    {
        $parentNodeId = isset( $_GET['parent_node_id'] ) ? (int)$_GET['parent_node_id'] : 2;
        $search = isset( $_GET['search'] ) ? trim( $_GET['search'] ) : '';
        $offset = isset( $_GET['offset'] ) ? (int)$_GET['offset'] : 0;
        $limit = isset( $_GET['limit'] ) ? (int)$_GET['limit'] : 25;

        if ( !class_exists( 'expLayoutsContentBrowserCoreBackend' ) )
            require_once 'extension/explayouts_content_browser_core/classes/explayoutscontentbrowsercorebackend.php';
        if ( !class_exists( 'expLayoutsContentBrowserItem' ) )
            require_once 'extension/explayouts_content_browser/classes/explayoutscontentbrowseritem.php';

        $backend = new expLayoutsContentBrowserCoreBackend( array(), array() );

        if ( $search !== '' )
        {
            $items = $backend->searchItems( $search, $parentNodeId, $offset, $limit );
            $total = $backend->searchItemsCount( $search, $parentNodeId );
        }
        else
        {
            $items = $backend->getSubItems( $parentNodeId, $offset, $limit );
            $total = $backend->getSubItemsCount( $parentNodeId );
        }

        return self::response( array(
            'values' => array_map( function( $item ) { return $item->toArray(); }, $items ),
            'total' => $total,
            'offset' => $offset,
            'limit' => $limit,
            'has_next' => $total > $offset + count( $items ),
            'parent_node_id' => $parentNodeId,
        ) );
    }

    protected static function handleCollections( $parts )
    {
        $id = isset( $parts[0] ) ? $parts[0] : '';
        $sub = isset( $parts[1] ) ? $parts[1] : '';
        $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : 'GET';

        if ( $id === 'items' )
        {
            $itemId = isset( $parts[1] ) ? (int)$parts[1] : 0;
            $action = isset( $parts[2] ) ? $parts[2] : '';
            return self::handleCollectionItemById( $itemId, $action );
        }

        $id = (int)$id;
        if ( $sub === 'items' && $id > 0 )
            return self::handleCollectionItems( $id, array_slice( $parts, 2 ) );

        if ( $id > 0 )
        {
            $def = expLayoutsCollection::definition();
            $collection = eZPersistentObject::fetchObject( $def, null, array( 'id' => $id ) );
            if ( !$collection instanceof expLayoutsCollection )
                return self::response( array( 'error' => 'Collection not found.' ), 404 );

            if ( $method === 'GET' )
                return self::response( self::objectToArray( $collection ) );
            if ( $method === 'PUT' )
            {
                $data = self::requestData();
                if ( isset( $data['collection_type'] ) )
                    $collection->setAttribute( 'collection_type', $data['collection_type'] );
                if ( isset( $data['offset_value'] ) )
                    $collection->setAttribute( 'offset_value', (int)$data['offset_value'] );
                if ( isset( $data['limit_value'] ) )
                    $collection->setAttribute( 'limit_value', (int)$data['limit_value'] );
                if ( isset( $data['status'] ) )
                    $collection->setAttribute( 'status', (int)$data['status'] );
                $collection->store();
                return self::response( self::objectToArray( $collection ) );
            }
            if ( $method === 'DELETE' )
            {
                $db = eZDB::instance();
                $db->query( 'DELETE FROM explayouts_collection_item WHERE collection_id = ' . $id );
                $db->query( 'DELETE FROM explayouts_collection WHERE id = ' . $id );
                return self::response( array( 'deleted' => $id ) );
            }
            return self::response( array( 'error' => 'Unsupported method.' ), 405 );
        }

        if ( $method === 'GET' )
        {
            $list = eZPersistentObject::fetchObjectList( expLayoutsCollection::definition(), null, array(), array( 'id' => 'desc' ), null, true );
            return self::response( self::listToArrays( $list ) );
        }

        if ( $method === 'POST' )
        {
            $data = self::requestData();
            $blockId = isset( $data['block_id'] ) ? (int)$data['block_id'] : 0;
            if ( $blockId <= 0 )
                return self::response( array( 'error' => 'Missing block_id.' ), 400 );

            $type = isset( $data['collection_type'] ) ? $data['collection_type'] : 'manual';
            $collection = expLayoutsCollection::create( $blockId, $type );
            if ( isset( $data['offset_value'] ) )
                $collection->setAttribute( 'offset_value', (int)$data['offset_value'] );
            if ( isset( $data['limit_value'] ) )
                $collection->setAttribute( 'limit_value', (int)$data['limit_value'] );
            $collection->store();
            return self::response( self::objectToArray( $collection ), 201 );
        }

        return self::response( array( 'error' => 'Unsupported method.' ), 405 );
    }

    protected static function handleCollectionItemById( $itemId, $action )
    {
        if ( $itemId <= 0 )
            return self::response( array( 'error' => 'Missing collection item id.' ), 400 );

        $def = expLayoutsCollectionItem::definition();
        $item = eZPersistentObject::fetchObject( $def, null, array( 'id' => $itemId ) );
        if ( !$item instanceof expLayoutsCollectionItem )
            return self::response( array( 'error' => 'Collection item not found.' ), 404 );

        $collectionId = (int)$item->attribute( 'collection_id' );
        $collection = eZPersistentObject::fetchObject( expLayoutsCollection::definition(), null, array( 'id' => $collectionId ) );
        if ( !$collection instanceof expLayoutsCollection )
            return self::response( array( 'error' => 'Collection not found.' ), 404 );

        $block = expLayoutsBlock::fetch( (int)$collection->attribute( 'block_id' ) );
        if ( !$block )
            $block = new stdClass();

        $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : 'GET';

        if ( $method === 'GET' )
            return self::response( self::resolveCollectionItem( $item, $collection ) );

        // the dialog of an item: its view type and its visibility
        if ( $method === 'POST' && $action === 'display' )
        {
            $data = self::requestData();
            if ( !$block instanceof expLayoutsBlock || !expLayoutsUIDisplaySettings::isAvailable() )
                return self::response( array( 'error' => 'These settings are not available.' ), 409 );
            $error = expLayoutsUIDisplaySettings::saveItem( $item, isset( $data['settings'] ) && is_array( $data['settings'] ) ? $data['settings'] : array(),
                self::blockItemViewTypes( (string)$block->attribute( 'definition_identifier' ) ) );
            if ( $error !== '' )
                return self::response( array( 'error' => $error ), 422 );
            return self::response( self::resolveCollectionItem( $item, $collection ) );
        }

        self::beforeItemsChange( $collectionId );
        if ( $method === 'PUT' )
        {
            $data = self::requestData();
            if ( isset( $data['value'] ) )
                $item->setAttribute( 'value_id', (int)$data['value'] );
            if ( isset( $data['value_type'] ) )
                $item->setAttribute( 'value_type', $data['value_type'] );
            if ( isset( $data['item_type'] ) )
                $item->setAttribute( 'item_type', $data['item_type'] );
            $item->store();
            if ( isset( $data['position'] ) )
                self::placeCollectionItem( $collection, $item, (int)$data['position'] );
            self::afterItemsChange( $collectionId );
            return self::response( self::resolveCollectionItem( $item, $collection ) );
        }

        if ( $method === 'POST' || $method === 'PATCH' )
        {
            if ( $action === 'move' )
            {
                // The items between the old and the new place move up or down one, so no two share a position.
                $data = self::requestData();
                if ( isset( $data['position'] ) )
                    self::placeCollectionItem( $collection, $item, (int)$data['position'] );
                self::afterItemsChange( $collectionId );
                return self::response( self::resolveCollectionItem( $item, $collection ) );
            }
        }

        if ( $method === 'DELETE' )
        {
            $item->remove();
            self::afterItemsChange( $collectionId );
            return self::response( self::collectionResult( $collection, $block ) );
        }

        return self::response( array( 'error' => 'Unsupported collection item request.' ), 405 );
    }

    protected static function handleCollectionItems( $collectionId, $parts )
    {
        $itemId = isset( $parts[0] ) ? (int)$parts[0] : 0;
        $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : 'GET';
        $def = expLayoutsCollectionItem::definition();

        if ( $itemId > 0 )
        {
            $item = eZPersistentObject::fetchObject( $def, null, array( 'id' => $itemId ) );
            if ( !$item instanceof expLayoutsCollectionItem )
                return self::response( array( 'error' => 'Collection item not found.' ), 404 );

            // The access checks look at the layout of the collection in the address, so the item must be one of its own.
            if ( (int)$item->attribute( 'collection_id' ) !== (int)$collectionId )
                return self::response( array( 'error' => 'Item does not belong to this collection.' ), 404 );

            if ( $method === 'GET' )
                return self::response( self::objectToArray( $item ) );
            self::beforeItemsChange( $collectionId );
            if ( $method === 'PUT' )
            {
                $data = self::requestData();
                if ( isset( $data['value_type'] ) )
                    $item->setAttribute( 'value_type', $data['value_type'] );
                if ( isset( $data['value_id'] ) )
                    $item->setAttribute( 'value_id', (int)$data['value_id'] );
                if ( isset( $data['item_type'] ) )
                    $item->setAttribute( 'item_type', $data['item_type'] );
                $item->store();
                $collection = isset( $data['position'] )
                    ? eZPersistentObject::fetchObject( expLayoutsCollection::definition(), null, array( 'id' => (int)$item->attribute( 'collection_id' ) ) )
                    : null;
                if ( $collection instanceof expLayoutsCollection )
                    self::placeCollectionItem( $collection, $item, (int)$data['position'] );
                self::afterItemsChange( $collectionId );
                return self::response( self::objectToArray( $item ) );
            }
            if ( $method === 'DELETE' )
            {
                $db = eZDB::instance();
                $db->query( 'DELETE FROM explayouts_collection_item WHERE id = ' . $itemId );
                self::afterItemsChange( $collectionId );
                return self::response( array( 'deleted' => $itemId ) );
            }
            return self::response( array( 'error' => 'Unsupported method.' ), 405 );
        }

        if ( $method === 'GET' )
        {
            $list = expLayoutsCollectionItem::fetchByCollection( $collectionId );
            return self::response( self::listToArrays( $list ) );
        }

        if ( $method === 'DELETE' )
        {
            $collection = eZPersistentObject::fetchObject( expLayoutsCollection::definition(), null, array( 'id' => (int)$collectionId ) );
            if ( !$collection instanceof expLayoutsCollection )
                return self::response( array( 'error' => 'Collection not found.' ), 404 );

            $db = eZDB::instance();
            $db->query( 'DELETE FROM explayouts_collection_item WHERE collection_id = ' . (int)$collectionId );
            self::afterItemsChange( $collectionId );

            $block = expLayoutsBlock::fetch( (int)$collection->attribute( 'block_id' ) );
            if ( !$block )
                $block = new stdClass();
            return self::response( self::collectionResult( $collection, $block ) );
        }

        if ( $method === 'POST' )
        {
            $data = self::requestData();
            $valueId = isset( $data['value_id'] ) ? (int)$data['value_id'] : 0;
            $valueType = isset( $data['value_type'] ) ? $data['value_type'] : 'ez_content';
            $itemType = isset( $data['item_type'] ) ? $data['item_type'] : 'manual';
            if ( $valueId <= 0 )
                return self::response( array( 'error' => 'Missing value_id.' ), 400 );
            self::beforeItemsChange( $collectionId );
            $item = expLayoutsCollectionItem::create( $collectionId, $valueId, $valueType, $itemType );
            $item->store();
            $collection = isset( $data['position'] )
                ? eZPersistentObject::fetchObject( expLayoutsCollection::definition(), null, array( 'id' => (int)$collectionId ) )
                : null;
            if ( $collection instanceof expLayoutsCollection )
                self::placeCollectionItem( $collection, $item, (int)$data['position'] );
            self::afterItemsChange( $collectionId );
            return self::response( self::objectToArray( $item ), 201 );
        }

        return self::response( array( 'error' => 'Unsupported method.' ), 405 );
    }

    protected static function handleForms( $parts )
    {
        $identifier = isset( $parts[0] ) ? $parts[0] : '';
        if ( $identifier !== '' )
        {
            $info = expLayoutsBlockHandlerFactory::getBlockInfo( $identifier );
            if ( !is_array( $info ) )
                return self::response( array( 'error' => 'Unknown block identifier.' ), 404 );

            $handler = expLayoutsBlockHandlerFactory::get( $identifier );
            if ( $handler instanceof expLayoutsBlockHandlerInterface )
                $info['parameters'] = $handler->getParameters();
            else
                $info['parameters'] = array();

            return self::response( $info );
        }

        $blocks = array();
        foreach ( expLayoutsBlockHandlerFactory::getAvailableBlocks() as $id )
        {
            $info = expLayoutsBlockHandlerFactory::getBlockInfo( $id );
            if ( is_array( $info ) )
                $blocks[] = $info;
        }
        return self::response( $blocks );
    }

    protected static function handleParameters( $parts )
    {
        $key = isset( $parts[0] ) ? $parts[0] : '';
        $method = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET';
        $ini = eZINI::instance( 'explayouts.ini' );
        $group = 'Parameters';

        if ( $method === 'GET' )
        {
            if ( $key !== '' )
            {
                if ( !$ini->hasVariable( $group, $key ) )
                    return self::response( array( 'error' => 'Parameter not found.' ), 404 );
                return self::response( array( 'name' => $key, 'value' => $ini->variable( $group, $key ) ) );
            }
            $values = $ini->hasGroup( $group ) ? $ini->group( $group ) : array();
            return self::response( $values );
        }

        return self::response( array( 'error' => 'Parameter writes are not supported in this port stage.' ), 501 );
    }

    protected static function handleVersions( $parts )
    {
        $layoutId = isset( $parts[0] ) ? (int)$parts[0] : 0;
        if ( $layoutId <= 0 )
            return self::response( array( 'error' => 'Missing layout id.' ), 400 );

        $layout = expLayoutsLayout::fetch( $layoutId );
        if ( !$layout instanceof expLayoutsLayout )
            return self::response( array( 'error' => 'Layout not found.' ), 404 );

        $identifier = $layout->attribute( 'identifier' );
        $published = expLayoutsLayout::fetchByIdentifier( $identifier, 2 );
        $draft = expLayoutsLayout::fetchByIdentifier( $identifier, 1 );

        $versions = array();
        if ( $published instanceof expLayoutsLayout )
            $versions[] = array( 'status' => 'published', 'id' => (int)$published->attribute( 'id' ), 'created' => (int)$published->attribute( 'created' ), 'modified' => (int)$published->attribute( 'modified' ) );
        if ( $draft instanceof expLayoutsLayout )
            $versions[] = array( 'status' => 'draft', 'id' => (int)$draft->attribute( 'id' ), 'created' => (int)$draft->attribute( 'created' ), 'modified' => (int)$draft->attribute( 'modified' ) );

        return self::response( $versions );
    }

    /**
     * The replaced versions of a layout (expLayoutsHistory of explayouts 1.6).
     *
     * GET layouts/<id>/versions answers enabled, keep, has_draft, can_restore, preview (the address of a version's
     * preview without its number) and versions, newest first (version, name, published, archived).
     * POST layouts/<id>/versions/<version>/restore makes the version the draft, in place of the draft there is, and
     * answers draft_id and unlinked_zones (zones whose shared layout is gone).
     */
    protected static function handleHistory( $layoutId, array $parts )
    {
        $layout = $layoutId > 0 ? expLayoutsLayout::fetch( $layoutId ) : null;
        if ( !$layout instanceof expLayoutsLayout )
            return self::response( array( 'error' => 'Layout not found.' ), 404 );
        $supported = class_exists( 'expLayoutsHistory' );

        if ( isset( $parts[0] ) && $parts[0] !== '' )
        {
            if ( !isset( $parts[1] ) || $parts[1] !== 'restore' )
                return self::response( array( 'error' => 'Unknown resource.' ), 404 );
            $refusal = self::checkChangeRequest( array( 'POST' ) );
            if ( $refusal !== null )
                return $refusal;
            $version = $supported ? expLayoutsHistory::version( $layout, (int)$parts[0] ) : null;
            if ( !$version )
                return self::refusal( 404, 'version_not_found', ezpI18n::tr( 'design/standard/explayouts_ui_api/app', 'This version does not exist any more.' ), 'POST' );
            try
            {
                $draft = expLayoutsHistory::restore( $version, $unlinked );
            }
            catch ( RuntimeException $e )
            {
                return self::refusal( 409, 'version_not_restored', $e->getMessage(), 'POST' );
            }
            return self::response( array( 'draft_id' => (int)$draft->attribute( 'id' ), 'unlinked_zones' => $unlinked ) );
        }

        $identifier = $layout->attribute( 'identifier' );
        $versions = array();
        foreach ( $supported ? expLayoutsHistory::versions( $layout ) : array() as $version )
            $versions[] = array(
                'version' => (int)$version->attribute( 'version' ),
                'name' => (string)$version->attribute( 'name' ),
                'published' => (int)$version->attribute( 'published' ),
                'archived' => (int)$version->attribute( 'archived' ),
            );
        $preview = '';
        if ( $supported )
        {
            $preview = expLayoutsHistory::previewUrl( $layout );
            eZURI::transformURI( $preview, false, 'relative' );
            $preview = rtrim( $preview, '/' ) . '/';
        }
        return self::response( array(
            'enabled' => $supported && expLayoutsHistory::isEnabled(),
            'keep' => $supported ? expLayoutsHistory::keepVersions() : 0,
            'has_draft' => expLayoutsLayout::fetchByIdentifier( $identifier, 1 ) instanceof expLayoutsLayout,
            'can_restore' => expLayoutsLayout::fetchByIdentifier( $identifier, 2 ) instanceof expLayoutsLayout && self::hasEditAccess()
                && expLayoutsLanguageAccess::canEditLayout( 'explayouts_ui_api', $layout ),
            'preview' => $preview,
            'versions' => $versions,
        ) );
    }

    protected static function handleShare( $parts )
    {
        $layoutId = isset( $parts[0] ) ? (int)$parts[0] : 0;
        if ( $layoutId <= 0 )
            return self::response( array( 'error' => 'Missing layout id.' ), 400 );

        $layout = expLayoutsLayout::fetch( $layoutId );
        if ( !$layout instanceof expLayoutsLayout )
            return self::response( array( 'error' => 'Layout not found.' ), 404 );

        $db = eZDB::instance();
        $method = self::requestMethod();

        // A share token opens the layout to whoever holds it, so listing them needs
        // edit like making or removing one (which the dispatcher already checks).
        if ( !self::hasEditAccess() )
            return self::refusal( 403, 'access_denied', 'You are not allowed to change layouts.', $method );

        if ( $method === 'POST' )
        {
            // The table is created on first use, and only by the request that stores
            // the first token: a read never changes the schema.
            if ( !self::ensureShareTable( $db ) )
                return self::response( array( 'error' => 'Share storage is unavailable.' ), 500 );

            $token = bin2hex( random_bytes( 32 ) );
            $created = time();
            $stored = $db->query( 'INSERT INTO explayouts_share (layout_id, token, created) VALUES ( '
                . $layoutId . ', \''
                . $db->escapeString( $token ) . '\', '
                . $created . ' )' );
            // Answering 201 regardless handed the caller a token that was in
            // nobody's table and would never validate.
            if ( $stored === false )
                return self::response( array( 'error' => 'Share token could not be stored.' ), 500 );

            return self::response( array(
                'layout_id' => $layoutId,
                'share_token' => $token,
                'created' => $created,
            ), 201 );
        }

        // Without the table there is no token yet.
        $tableExists = self::shareTableExists( $db );

        if ( $method === 'GET' )
        {
            if ( !$tableExists )
                return self::response( array() );

            $tokens = $db->arrayQuery( 'SELECT id, token, created FROM explayouts_share WHERE layout_id = ' . $layoutId . ' ORDER BY created DESC' );
            // A failed read returns false, which would be sent as the JSON
            // body in place of the list the client is documented to receive.
            if ( !is_array( $tokens ) )
                return self::response( array( 'error' => 'Share tokens could not be read.' ), 500 );

            return self::response( $tokens );
        }

        if ( $method === 'DELETE' )
        {
            $token = isset( $parts[1] ) ? $parts[1] : '';
            if ( $token === '' )
                return self::response( array( 'error' => 'Missing token.' ), 400 );
            if ( !$tableExists )
                return self::response( array( 'error' => 'Share token not found.' ), 404 );

            $removed = $db->query( 'DELETE FROM explayouts_share WHERE layout_id = ' . $layoutId . ' AND token = \'' . $db->escapeString( $token ) . '\'' );
            if ( $removed === false )
                return self::response( array( 'error' => 'Share token could not be removed.' ), 500 );

            return self::response( array( 'deleted' => true ) );
        }

        return self::response( array( 'error' => 'Unsupported method.' ), 405 );
    }

    /**
     * Whether explayouts_share exists, without creating it.
     */
    protected static function shareTableExists( $db )
    {
        $tables = $db->relationList();
        if ( !is_array( $tables ) )
            return false;
        return in_array( 'explayouts_share', array_map( 'strtolower', $tables ), true );
    }

    /**
     * Create explayouts_share on first use.
     *
     * The table belongs to no schema file, so the endpoint builds it on
     * demand. The DDL was MySQL's alone - int(11), KEY, ENGINE=InnoDB - which
     * every other engine rejects, and nothing checked the result. On SQLite
     * that meant the table was never created, the insert that followed failed
     * too, and the endpoint still answered 201 with a share token it had not
     * stored.
     *
     * SQLite gets its own spelling. MySQL keeps the original, and the MongoDB
     * driver reads the key clauses out of that same statement to build the
     * matching indexes, so both share one definition.
     *
     * The table and its index names must stay identical to the declaration in
     * extension/explayouts/share/db_schema.dba and the per-engine files beside
     * it. The system upgrade page compares the live database against those,
     * and anything created here under a different name is reported as an
     * inconsistency for the operator to correct by hand - which is how the
     * index names below came to be idx_share_layout and idx_share_token
     * rather than something local to this method.
     *
     * @return bool false when the table is not usable, which the caller must
     *              turn into an error response rather than ignore.
     */
    protected static function ensureShareTable( $db )
    {
        static $ready = array();

        $engine = $db->databaseName();
        if ( isset( $ready[$engine] ) )
            return $ready[$engine];

        if ( $engine === 'sqlite' )
        {
            $statements = array(
                'CREATE TABLE IF NOT EXISTS explayouts_share (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    layout_id INTEGER NOT NULL DEFAULT 0,
                    token TEXT NOT NULL,
                    created INTEGER NOT NULL DEFAULT 0 )',
                'CREATE INDEX IF NOT EXISTS idx_share_layout ON explayouts_share ( layout_id )',
                'CREATE UNIQUE INDEX IF NOT EXISTS idx_share_token ON explayouts_share ( token )',
            );
        }
        else if ( $engine === 'oracle' )
        {
            // Oracle knows none of int(11), AUTO_INCREMENT, KEY or ENGINE, and
            // the installer already builds the table from share/db_schema.dba.
            // It is created here only when missing, with the sequence and the
            // trigger the Oracle schema handler gives every serial column.
            $tables = $db->relationList();
            if ( is_array( $tables ) && in_array( 'explayouts_share', $tables, true ) )
            {
                $ready[$engine] = true;
                return true;
            }
            $statements = array(
                'CREATE TABLE explayouts_share (
                    id INTEGER NOT NULL,
                    layout_id INTEGER DEFAULT 0 NOT NULL,
                    token VARCHAR2(64) NOT NULL,
                    created INTEGER DEFAULT 0 NOT NULL,
                    PRIMARY KEY ( id ) )',
                "BEGIN
  EXECUTE IMMEDIATE 'CREATE SEQUENCE se_explayouts_share';
EXCEPTION WHEN OTHERS THEN
  IF SQLCODE != -955 THEN RAISE; END IF;
END;",
                "CREATE OR REPLACE TRIGGER explayouts_share_id_tr
BEFORE INSERT ON explayouts_share FOR EACH ROW WHEN (new.id IS NULL)
BEGIN
  SELECT se_explayouts_share.nextval INTO :new.id FROM dual;
END;",
                'CREATE INDEX idx_share_layout ON explayouts_share ( layout_id )',
                'CREATE UNIQUE INDEX idx_share_token ON explayouts_share ( token )',
            );
        }
        else
        {
            $statements = array( 'CREATE TABLE IF NOT EXISTS explayouts_share (
                id int(11) NOT NULL AUTO_INCREMENT,
                layout_id int(11) NOT NULL DEFAULT 0,
                token varchar(64) NOT NULL,
                created int(11) NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                KEY idx_share_layout (layout_id),
                UNIQUE KEY idx_share_token (token)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' );
        }

        foreach ( $statements as $statement )
        {
            if ( $db->query( $statement ) === false )
            {
                eZDebug::writeError( 'Could not create explayouts_share on ' . $engine, __METHOD__ );
                $ready[$engine] = false;
                return false;
            }
        }

        $ready[$engine] = true;
        return true;
    }

    protected static function objectToArray( eZPersistentObject $object )
    {
        $class = get_class( $object );
        $definition = $class::definition();
        $row = array();
        if ( isset( $definition['fields'] ) && is_array( $definition['fields'] ) )
        {
            foreach ( $definition['fields'] as $field => $info )
                $row[$field] = $object->attribute( $field );
        }
        return $row;
    }

    protected static function listToArrays( $list )
    {
        $result = array();
        if ( !is_array( $list ) )
            return $result;
        foreach ( $list as $item )
        {
            if ( $item instanceof eZPersistentObject )
                $result[] = self::objectToArray( $item );
        }
        return $result;
    }

    protected static function rulesForLayout( $layoutId )
    {
        $rules = array();
        $definition = expLayoutsRule::definition();
        $list = eZPersistentObject::fetchObjectList( $definition, null, array( 'layout_id' => (int)$layoutId ) );
        foreach ( $list as $rule )
        {
            $ruleData = self::objectToArray( $rule );
            $ruleData['targets'] = self::listToArrays( expLayoutsRuleTarget::fetchByRule( $rule->attribute( 'id' ) ) );
            $ruleData['conditions'] = self::listToArrays( expLayoutsRuleCondition::fetchByRule( $rule->attribute( 'id' ) ) );
            $rules[] = $ruleData;
        }
        return $rules;
    }

    /**
     * Every request that can change something (anything but GET, HEAD and
     * OPTIONS) must carry this session's form token, in an X-CSRF-Token
     * header or an ezxform_token form field, as the ezformtoken extension
     * asks of a POST. The kernel's own check only looks at POST requests, so
     * PUT, PATCH and DELETE would otherwise go through without one.
     *
     * A refusal is answered the way the kernel answers its own: HTTP 403,
     * never cached, one warning line, and the JSON body
     * {"error":{"code":403,"reason":"form_token_missing|form_token_wrong",...}}.
     * Nothing has been read or changed at that point.
     *
     * @return array|null the module result of the refusal, or null to go on
     */
    protected static function checkFormToken()
    {
        $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string)$_SERVER['REQUEST_METHOD'] ) : 'GET';
        if ( $method === 'GET' || $method === 'HEAD' || $method === 'OPTIONS' )
            return null;

        // Without the ezformtoken extension, or with it switched off, the
        // site issues no token at all, so there is nothing to compare with.
        if ( !class_exists( 'ezxFormToken' ) || !ezxFormToken::isEnabled() )
            return null;

        $token = null;
        if ( isset( $_SERVER['HTTP_X_CSRF_TOKEN'] ) && is_string( $_SERVER['HTTP_X_CSRF_TOKEN'] ) && $_SERVER['HTTP_X_CSRF_TOKEN'] !== '' )
            $token = $_SERVER['HTTP_X_CSRF_TOKEN'];
        else if ( isset( $_POST[ezxFormToken::FORM_FIELD] ) && is_string( $_POST[ezxFormToken::FORM_FIELD] ) && $_POST[ezxFormToken::FORM_FIELD] !== '' )
            $token = $_POST[ezxFormToken::FORM_FIELD];

        if ( $token === null )
            $reason = 'missing';
        else if ( !hash_equals( (string)ezxFormToken::getToken(), $token ) )
            $reason = 'wrong';
        else
            return null;

        if ( class_exists( 'ezpFormTokenException' ) && class_exists( 'ezpFormTokenRefusal' ) )
        {
            $e = new ezpFormTokenException( $reason );
            ezpFormTokenRefusal::log( $e );
            ezpFormTokenRefusal::sendHeaders( 'application/json; charset=utf-8' );
            $body = ezpFormTokenRefusal::jsonBody( $e );
        }
        else
        {
            // A kernel without the refusal classes: the same status and body
            eZDebug::writeWarning( 'Form token ' . $reason . ': ' . $method . ' refused', __METHOD__ );
            http_response_code( 403 );
            header( 'Cache-Control: no-store, max-age=0' );
            header( 'Content-Type: application/json; charset=utf-8' );
            $body = json_encode( array(
                'error' => array(
                    'code' => 403,
                    'reason' => 'form_token_' . $reason,
                    'message' => 'The page with this form was open for a long time, or the form was sent from another page. To keep your information safe, nothing was saved.',
                ),
            ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        }

        $Result = array();
        $Result['pagelayout'] = false;
        $Result['content'] = $body;
        return $Result;
    }

    /**
     * Every request that changes something (any method but GET, HEAD and OPTIONS)
     * needs the policy function explayouts_ui_api/edit; the views themselves only
     * ask for read, which is enough to open the editor and to load its data.
     * Without edit the request is refused with 403 and a JSON body before any
     * layout, block, rule, zone, share token or import is touched.
     *
     * @return array|null null when the request may go on, else the refusal.
     */
    protected static function checkEditAccess()
    {
        $method = self::requestMethod();
        if ( $method === 'GET' || $method === 'HEAD' || $method === 'OPTIONS' )
            return null;

        return self::hasEditAccess() ? null : self::refusal( 403, 'access_denied', 'You are not allowed to change layouts.', $method );
    }

    /**
     * The check of an action that changes something, inside its own branch: the
     * request must use one of $methods (405 with an Allow header otherwise) and
     * the user needs explayouts_ui_api/edit (403 otherwise). Does not depend on
     * the dispatcher's check having run.
     *
     * @return array|null null when the action may go on, else the refusal.
     */
    protected static function checkChangeRequest( array $methods )
    {
        $method = self::requestMethod();
        if ( !in_array( $method, $methods, true ) )
        {
            header( 'Allow: ' . implode( ', ', $methods ) );
            return self::refusal( 405, 'method_not_allowed', 'This action needs ' . implode( ' or ', $methods ) . '.', $method );
        }
        return self::hasEditAccess() ? null : self::refusal( 403, 'access_denied', 'You are not allowed to change layouts.', $method );
    }

    protected static function requestMethod()
    {
        return isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string)$_SERVER['REQUEST_METHOD'] ) : 'GET';
    }

    protected static function hasEditAccess()
    {
        $user = eZUser::currentUser();
        $access = $user ? $user->hasAccessTo( 'explayouts_ui_api', 'edit' ) : array( 'accessWord' => 'no' );
        return isset( $access['accessWord'] ) && $access['accessWord'] !== 'no';
    }

    protected static function refusal( $status, $reason, $message, $method )
    {
        eZDebug::writeWarning( $method . ' refused (' . $reason . '): ' . $message, __METHOD__ );
        http_response_code( $status );
        header( 'Cache-Control: no-store, max-age=0' );
        header( 'Content-Type: application/json; charset=utf-8' );

        $Result = array();
        $Result['pagelayout'] = false;
        // 'message' on the top level as well: the editor's error dialog shows the
        // top-level message of a JSON error answer.
        $Result['content'] = json_encode( array(
            'error' => array(
                'code' => $status,
                'reason' => $reason,
                'message' => $message,
            ),
            'message' => $message,
        ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        return $Result;
    }

    protected static function response( $data, $status = 200 )
    {
        if ( $status !== 200 )
            http_response_code( $status );

        // An answer of the API is never reused: the kernel's defaults (Last-Modified of now, "no-cache,
        // must-revalidate") let the browser revalidate a repeated GET with If-Modified-Since, and the web server
        // answers that with 304 within the same second, so the browser showed its earlier copy, e.g. the published
        // layout right after its draft was created.
        if ( !headers_sent() )
        {
            header( 'Cache-Control: no-store, max-age=0' );
            header_remove( 'Last-Modified' );
        }

        $Result = array();
        $Result['pagelayout'] = false;
        $Result['content'] = json_encode( $data );
        return $Result;
    }

    protected static function slugify( $text )
    {
        $text = strtolower( trim( $text ) );
        $text = preg_replace( '/[^a-z0-9]+/', '_', $text );
        $text = trim( $text, '_' );
        return $text !== '' ? $text : 'layout_' . time();
    }
}

<?php
/**
 * The display settings of a block and of a collection item in the layout editor: what the forms show and what they
 * send back. The settings themselves are expLayoutsExtraFields' (explayouts 1.6); with an older explayouts or a
 * database without its update, isAvailable() is false and the editor offers none of them.
 *
 * A form sends (all optional, what is missing stays as it is):
 *
 *   settings[visibility]        visible | hidden | scheduled
 *   settings[visible_from], settings[visible_to]   a time of an <input type="datetime-local">, '' for open
 *   settings[cache]             default | lifetime | off          (blocks)
 *   settings[lifetime]          seconds, with cache=lifetime      (blocks)
 *   settings[always_available], settings[translatable]   1 | 0    (blocks)
 *   settings[view_type]         an item view type of the block, '' for the block's (items)
 *
 * Times are those of the server's time zone, which the forms name. A time the editor did not change keeps the time zone
 * it was stored with.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 */
class expLayoutsUIDisplaySettings
{
    const VISIBILITIES = array( 'visible', 'hidden', 'scheduled' );

    static function isAvailable(): bool
    {
        return class_exists( 'expLayoutsExtraFields' ) && expLayoutsExtraFields::isAvailable();
    }

    /** What the form of a block shows. */
    static function blockForm( expLayoutsBlock $block ): array
    {
        $settings = expLayoutsExtraFields::ofBlock( $block );
        $cache = isset( $settings['config']['http_cache'] ) && is_array( $settings['config']['http_cache'] ) ? $settings['config']['http_cache'] : array();
        $lifetime = isset( $cache['shared_max_age'] ) && is_numeric( $cache['shared_max_age'] ) ? (int)$cache['shared_max_age'] : null;
        return self::visibilityForm( $settings['config'] ) + array(
            'cache' => isset( $cache['use_http_cache'] ) && $cache['use_http_cache'] === false ? 'off' : ( $lifetime !== null ? 'lifetime' : 'default' ),
            'lifetime' => $lifetime === null ? '' : $lifetime,
            'minimum_lifetime' => expLayoutsExtraFields::minimumLifetime(),
            'always_available' => $settings['always_available'] ? 1 : 0,
            'translatable' => $settings['translatable'] ? 1 : 0,
        );
    }

    /** What the form of an item shows. */
    static function itemForm( expLayoutsCollectionItem $item ): array
    {
        $settings = self::ofItem( $item );
        return self::visibilityForm( $settings['config'] ) + array( 'view_type' => $settings['view_type'] );
    }

    /**
     * Saves what a form sent about a block.
     *
     * @return string '' or what is wrong with it; nothing is saved then
     */
    static function saveBlock( expLayoutsBlock $block, array $sent ): string
    {
        $settings = expLayoutsExtraFields::ofBlock( $block );
        $error = self::setVisibility( $settings['config'], $sent );
        if ( $error === '' && isset( $sent['cache'] ) )
            $error = self::setCache( $settings['config'], $sent );
        if ( $error !== '' )
            return $error;
        foreach ( array( 'always_available', 'translatable' ) as $flag )
            if ( isset( $sent[$flag] ) )
                $settings[$flag] = (string)$sent[$flag] !== '0';
        expLayoutsExtraFields::setBlock( $block, $settings );
        return '';
    }

    /**
     * Saves what a form sent about an item.
     *
     * @param array $viewTypes the item view types of the block (identifier => name)
     * @return string '' or what is wrong with it; nothing is saved then
     */
    static function saveItem( expLayoutsCollectionItem $item, array $sent, array $viewTypes ): string
    {
        $collectionId = (int)$item->attribute( 'collection_id' );
        $settings = self::ofItem( $item );
        $error = self::setVisibility( $settings['config'], $sent );
        if ( $error !== '' )
            return $error;
        if ( isset( $sent['view_type'] ) )
        {
            $viewType = is_string( $sent['view_type'] ) ? trim( $sent['view_type'] ) : null;
            // one of the block's, none, or the one the item has already
            if ( $viewType === null || ( $viewType !== '' && $viewType !== $settings['view_type'] && !isset( $viewTypes[$viewType] ) ) )
                return 'Unknown item view type for this block.';
            $settings['view_type'] = $viewType;
        }
        expLayoutsExtraFields::adoptCollection( $collectionId );
        expLayoutsExtraFields::applyItem( $item, $settings );
        $item->store();
        expLayoutsExtraFields::itemsChanged( $collectionId );
        return '';
    }

    /** The settings of an item, with those only an older server's copy has. */
    static function ofItem( expLayoutsCollectionItem $item ): array
    {
        if ( !self::isAvailable() )
            return array( 'view_type' => '', 'config' => array() );
        if ( $item->attribute( 'config' ) === null )
        {
            // the copy is matched by the order of all items of the collection
            $collectionId = (int)$item->attribute( 'collection_id' );
            $collection = expLayoutsCollection::fetch( $collectionId );
            $block = $collection instanceof expLayoutsCollection ? expLayoutsBlock::fetch( (int)$collection->attribute( 'block_id' ) ) : null;
            if ( $block instanceof expLayoutsBlock )
            {
                expLayoutsExtraFields::exportBlock( $block ); // reads the copy
                foreach ( expLayoutsExtraFields::withCopies( $collectionId, expLayoutsCollectionItem::fetchByCollection( $collectionId ) ) as $other )
                    if ( (int)$other->attribute( 'id' ) === (int)$item->attribute( 'id' ) )
                        return expLayoutsExtraFields::ofItem( $other );
            }
        }
        return expLayoutsExtraFields::ofItem( $item );
    }

    /** Whether something is shown now, and whether it always is: array( 'shown' => bool, 'visibility' => string ). */
    static function state( array $config ): array
    {
        list( $shown ) = expLayoutsExtraFields::visibility( $config );
        return array( 'shown' => $shown, 'visibility' => self::visibilityOf( $config ) );
    }

    private static function visibilityOf( array $config ): string
    {
        $status = isset( $config['visibility']['visibility_status'] ) ? (string)$config['visibility']['visibility_status'] : 'visible';
        return in_array( $status, self::VISIBILITIES, true ) ? $status : 'visible';
    }

    private static function visibilityForm( array $config ): array
    {
        $form = array( 'visibility' => self::visibilityOf( $config ), 'time_zone' => date_default_timezone_get() );
        foreach ( array( 'visible_from', 'visible_to' ) as $key )
        {
            $time = expLayoutsExtraFields::timestamp( isset( $config['visibility'][$key] ) ? $config['visibility'][$key] : null );
            $form[$key] = $time === null ? '' : date( 'Y-m-d\TH:i', $time );
        }
        return $form;
    }

    private static function setVisibility( array &$config, array $sent ): string
    {
        if ( !isset( $sent['visibility'] ) )
            return '';
        if ( !in_array( $sent['visibility'], self::VISIBILITIES, true ) )
            return 'Unknown visibility.';
        $before = isset( $config['visibility'] ) && is_array( $config['visibility'] ) ? $config['visibility'] : array();
        $visibility = array( 'visibility_status' => $sent['visibility'] );
        $times = array();
        foreach ( array( 'visible_from', 'visible_to' ) as $key )
        {
            $stored = isset( $before[$key] ) ? $before[$key] : null;
            $visibility[$key] = $sent['visibility'] === 'scheduled' ? $stored : null;
            if ( $sent['visibility'] === 'scheduled' && isset( $sent[$key] ) )
            {
                $text = is_string( $sent[$key] ) ? trim( $sent[$key] ) : '-';
                $time = $text === '' ? null : self::timeOf( $text );
                if ( $time === false )
                    return 'This is not a valid date and time.';
                $storedTime = expLayoutsExtraFields::timestamp( $stored );
                // the field has no seconds: the same minute is no change
                if ( $time === null )
                    $visibility[$key] = null;
                elseif ( $storedTime === null || date( 'YmdHi', $storedTime ) !== date( 'YmdHi', $time ) )
                    $visibility[$key] = array( 'datetime' => date( 'Y-m-d H:i:s', $time ) . '.000000', 'timezone' => date_default_timezone_get() );
            }
            $times[$key] = expLayoutsExtraFields::timestamp( $visibility[$key] );
        }
        if ( $times['visible_from'] !== null && $times['visible_to'] !== null && $times['visible_to'] < $times['visible_from'] )
            return 'The end is before the start.';
        if ( $sent['visibility'] === 'visible' )
            unset( $config['visibility'] );
        else
            $config['visibility'] = $visibility + $before;
        return '';
    }

    /** @return int|false */
    private static function timeOf( string $text )
    {
        $time = DateTime::createFromFormat( '!Y-m-d\TH:i', substr( $text, 0, 16 ) );
        return $time && $time->format( 'Y-m-d\TH:i' ) === substr( $text, 0, 16 ) ? $time->getTimestamp() : false;
    }

    private static function setCache( array &$config, array $sent ): string
    {
        $cache = isset( $config['http_cache'] ) && is_array( $config['http_cache'] ) ? $config['http_cache'] : array();
        switch ( $sent['cache'] )
        {
            case 'default':
                unset( $cache['use_http_cache'], $cache['shared_max_age'] );
                break;
            case 'off':
                $cache['use_http_cache'] = false;
                $cache['shared_max_age'] = null;
                break;
            case 'lifetime':
                $lifetime = isset( $sent['lifetime'] ) && is_scalar( $sent['lifetime'] ) ? trim( (string)$sent['lifetime'] ) : '';
                // chosen, but no number typed yet: the minimum, never "not at all"
                if ( $lifetime === '' )
                    $lifetime = (string)expLayoutsExtraFields::minimumLifetime();
                if ( !ctype_digit( $lifetime ) || strlen( $lifetime ) > 9 )
                    return 'The lifetime is a number of seconds.';
                $cache['use_http_cache'] = true;
                $cache['shared_max_age'] = max( expLayoutsExtraFields::minimumLifetime(), (int)$lifetime );
                break;
            default:
                return 'Unknown cache setting.';
        }
        if ( $cache )
            $config['http_cache'] = $cache;
        else
            unset( $config['http_cache'] );
        return '';
    }
}

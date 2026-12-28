/**
 * The history of a layout in the layout editor: a button in the editor's header opens a dialog with the versions a
 * publish replaced, each with a link to look at it and a button that makes it the draft (layouts/<id>/versions of the
 * API). The button is there when the installation keeps versions. Like the translation mode it leaves the app bundle
 * alone and puts its button back when the app redraws the header. Icon: Bootstrap Icons (MIT).
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GPL-2.0-or-later
 */
( function () {
    'use strict';

    if ( window.explayoutsHistoryReady ) return;
    window.explayoutsHistoryReady = true;

    var ICON = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" class="bi bi-clock-history" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M8.515 1.019A7 7 0 0 0 8 1V0a8 8 0 0 1 .589.022zm2.004.45a7 7 0 0 0-.985-.299l.219-.976q.576.129 1.126.342zm1.37.71a7 7 0 0 0-.439-.27l.493-.87a8 8 0 0 1 .979.654l-.615.789a7 7 0 0 0-.418-.302zm1.834 1.79a7 7 0 0 0-.653-.796l.724-.69q.406.429.747.91zm.744 1.352a7 7 0 0 0-.214-.468l.893-.45a8 8 0 0 1 .45 1.088l-.95.313a7 7 0 0 0-.179-.483m.53 2.507a7 7 0 0 0-.1-1.025l.985-.17q.1.58.116 1.17zm-.131 1.538q.05-.254.081-.51l.993.123a8 8 0 0 1-.23 1.155l-.964-.267q.069-.247.12-.501m-.952 2.379q.276-.436.486-.908l.914.405q-.24.54-.555 1.038zm-.964 1.205q.183-.183.35-.378l.758.653a8 8 0 0 1-.401.432z"/><path d="M8 1a7 7 0 1 0 4.95 11.95l.707.707A8.001 8.001 0 1 1 8 0z"/><path d="M7.5 3a.5.5 0 0 1 .5.5v5.21l3.248 1.856a.5.5 0 0 1-.496.868l-3.5-2A.5.5 0 0 1 7 9V3.5a.5.5 0 0 1 .5-.5"/></svg>';

    var state = { layoutId: 0, info: null, serial: 0 };

    function T( text, params ) {
        return typeof window.nglT === 'function' ? window.nglT( text, params ) : String( text ).replace( /%(\w+)/g, function ( m, k ) {
            return params && ( '%' + k ) in params ? params[ '%' + k ] : m;
        } );
    }

    function el( tag, className, text ) {
        var e = document.createElement( tag );
        if ( className ) e.className = className;
        if ( text !== undefined ) e.textContent = text;
        return e;
    }

    function button( className, text, action ) {
        var b = el( 'button', className, text );
        b.type = 'button';
        b.addEventListener( 'click', action );
        return b;
    }

    /** One request; never rejects: a network failure is not ok. */
    function request( method, path ) {
        var meta = document.querySelector( 'meta[name="explayouts-route-prefix"]' );
        var headers = { Accept: 'application/json' };
        var options = { method: method, credentials: 'same-origin', headers: headers };
        if ( method !== 'GET' ) {
            var token = document.querySelector( 'meta[name="ezxform-token"]' );
            if ( token && token.content ) headers[ 'X-CSRF-Token' ] = token.content;
            headers[ 'Content-Type' ] = 'application/json';
            options.body = '{}';
        }
        return window.fetch( ( ( meta ? meta.content : '' ) + '/app/api/' + path ).replace( /\/+/g, '/' ), options ).then( function ( response ) {
            return response.json().then( function ( body ) { return { ok: response.ok, body: body }; }, function () { return { ok: false, body: null }; } );
        }, function () { return { ok: false, body: null }; } );
    }

    function layoutIdFromHash() {
        var m = /layout\/(\d+)/.exec( window.location.hash || '' );
        return m ? parseInt( m[ 1 ], 10 ) : 0;
    }

    function date( seconds ) {
        if ( !seconds ) return '';
        return new Date( seconds * 1000 ).toLocaleString( document.documentElement.lang || undefined, { dateStyle: 'medium', timeStyle: 'short' } );
    }

    function load() {
        var id = state.layoutId, serial = ++state.serial;
        if ( !id ) return Promise.resolve();
        return request( 'GET', 'layouts/' + id + '/versions' ).then( function ( res ) {
            if ( serial !== state.serial ) return;
            var info = res.ok && res.body && Array.isArray( res.body.versions ) ? res.body : null;
            state.info = info && ( info.enabled || info.versions.length ) ? info : null;
            renderButton();
        } );
    }

    function renderButton() {
        var old = document.querySelector( '.exp-hist-open' );
        var actions = document.querySelector( '.ngc .actions' );
        if ( !state.info || !actions ) {
            if ( old ) old.remove();
            return;
        }
        if ( old ) return;
        var open = button( 'exp-hist-open', undefined, show );
        open.innerHTML = ICON;
        open.appendChild( el( 'span', 'exp-hist-label', T( 'History' ) ) );
        open.setAttribute( 'aria-haspopup', 'dialog' );
        actions.insertBefore( open, actions.firstChild );
    }

    function show() {
        load().then( function () {
            if ( !state.info ) return;
            var dialog = document.querySelector( '.exp-hist-dialog' );
            if ( !dialog ) {
                dialog = el( 'dialog', 'exp-hist-dialog' );
                dialog.setAttribute( 'aria-labelledby', 'exp-hist-title' );
                document.body.appendChild( dialog );
            }
            fill( dialog );
            if ( !dialog.open ) dialog.showModal();
        } );
    }

    function fill( dialog ) {
        var info = state.info;
        dialog.textContent = '';
        var head = el( 'div', 'exp-hist-head' );
        var title = el( 'h2', 'exp-hist-title', T( 'History' ) );
        title.id = 'exp-hist-title';
        head.appendChild( title );
        head.appendChild( button( 'exp-hist-button', T( 'Close' ), function () { dialog.close(); } ) );
        dialog.appendChild( head );
        dialog.appendChild( el( 'p', 'exp-hist-note', T( 'Publishing keeps the version it replaces. The newest %count are kept.', { '%count': info.keep } ) ) );
        var message = el( 'p', 'exp-hist-message' );
        message.setAttribute( 'role', 'status' );
        dialog.appendChild( message );
        if ( !info.versions.length ) {
            message.textContent = T( 'There are no old versions yet.' );
            return;
        }
        var list = el( 'ul', 'exp-hist-list' );
        info.versions.forEach( function ( version ) {
            var item = el( 'li', 'exp-hist-item' );
            var text = el( 'div', 'exp-hist-text' );
            text.appendChild( el( 'strong', '', T( 'Version %version', { '%version': version.version } ) + ' ' + version.name ) );
            text.appendChild( el( 'span', 'exp-hist-date', T( 'Published %published, replaced %replaced', { '%published': date( version.published ), '%replaced': date( version.archived ) } ) ) );
            item.appendChild( text );
            var view = el( 'a', 'exp-hist-button', T( 'View' ) );
            view.href = info.preview + version.version;
            view.target = '_blank';
            view.rel = 'noopener';
            item.appendChild( view );
            if ( info.can_restore )
                item.appendChild( button( 'exp-hist-button exp-hist-restore', T( 'Restore as draft' ), function () { ask( item, version, message ); } ) );
            list.appendChild( item );
        } );
        dialog.appendChild( list );
    }

    /** Asks in the row itself before the draft is replaced. */
    function ask( item, version, message ) {
        if ( item.querySelector( '.exp-hist-ask' ) ) return;
        var box = el( 'div', 'exp-hist-ask' );
        box.setAttribute( 'role', 'alert' );
        box.appendChild( el( 'span', '', state.info.has_draft
            ? T( 'Replace the current draft with version %version? The changes of the draft are lost.', { '%version': version.version } )
            : T( 'Make version %version the draft of this layout?', { '%version': version.version } ) ) );
        var yes = button( 'exp-hist-button exp-hist-primary', T( 'Restore' ), function () { restore( version, message, box ); } );
        box.appendChild( yes );
        box.appendChild( button( 'exp-hist-button', T( 'Cancel' ), function () {
            box.remove();
            item.querySelector( '.exp-hist-restore' ).focus();
        } ) );
        item.appendChild( box );
        yes.focus();
    }

    function restore( version, message, box ) {
        Array.prototype.forEach.call( box.querySelectorAll( 'button' ), function ( b ) { b.disabled = true; } );
        request( 'POST', 'layouts/' + state.layoutId + '/versions/' + version.version + '/restore' ).then( function ( res ) {
            if ( !res.ok || !res.body || !res.body.draft_id ) {
                box.remove();
                message.textContent = res.body && typeof res.body.message === 'string' ? res.body.message : T( 'The request failed.' );
                return;
            }
            if ( res.body.unlinked_zones && res.body.unlinked_zones.length )
                window.alert( T( 'The shared layout these zones were linked to is gone, so they are empty: %zones', { '%zones': res.body.unlinked_zones.join( ', ' ) } ) );
            // the draft is a new one: the app starts again with it
            window.location.hash = 'layout/' + res.body.draft_id + '/edit';
            window.location.reload();
        } );
    }

    function follow() {
        var id = layoutIdFromHash();
        if ( id === state.layoutId ) return;
        state.layoutId = id;
        state.info = null;
        renderButton();
        load();
    }

    function start() {
        follow();
        window.addEventListener( 'hashchange', follow );
        new MutationObserver( function () {
            if ( state.info && !document.querySelector( '.exp-hist-open' ) ) renderButton();
        } ).observe( document.getElementById( 'app' ) || document.body, { childList: true, subtree: true } );
    }

    if ( document.readyState === 'loading' ) document.addEventListener( 'DOMContentLoaded', start ); else start();
} )();

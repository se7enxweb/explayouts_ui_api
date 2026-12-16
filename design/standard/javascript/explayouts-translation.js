/**
 * Translation mode of the layout editor.
 *
 * A language switch in the editor header lists the other content languages of the site, each with a badge for the
 * state of its translations (translated, outdated, missing). Choosing one puts the editor in translation mode: a panel
 * over the canvas lists the blocks that have translatable text, and shows for every field the main-language text
 * read-only beside the editable translation (stacked on a phone), a "Confirm" button on an outdated field and one
 * for all outdated fields of the block. The structure controls of the editor are hidden in this mode; the API refuses
 * structure changes in a translation as well.
 *
 * It talks to the editor's API only (layouts/:id/translation-status, layouts/:id/blocks,
 * blocks/:id/translations/:language[/confirm]), and leaves the app bundle alone: it waits for the app to draw its
 * header, adds the switch there and puts its panel beside the app. Texts go through nglT() when the app bundle has
 * defined it. Icons are inline Bootstrap Icons (MIT).
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GPL-2.0-or-later
 */
( function () {
    'use strict';

    if ( window.explayoutsTranslationReady ) return;
    window.explayoutsTranslationReady = true;

    // Controls that change structure: adding, moving, copying and deleting blocks, zones and their links, and the
    // layout's own settings. Hidden while a translation is edited.
    var STRUCTURE = [
        '.left-toolbar', '.add-block-btn', '.js-show-form', '.js-layout-mapper', '.js-link', '.js-unlink', '.js-unmap',
        '.js-remove-all', '.js-edit-parent', '.js-modal-mode', '.js-copy', '.js-revert', '.js-destroy',
        '.block-header .handle', '.block-header .dropdown'
    ].join( ',' );

    var ICONS = {
        translate: '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" class="bi bi-translate" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M4.545 6.714 4.11 8H3l1.862-5h1.284L8 8H6.833l-.435-1.286zm1.634-.736L5.5 3.956h-.049l-.679 2.022z"/><path d="M0 2a2 2 0 0 1 2-2h7a2 2 0 0 1 2 2v3h3a2 2 0 0 1 2 2v7a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2v-3H2a2 2 0 0 1-2-2zm2-1a1 1 0 0 0-1 1v7a1 1 0 0 0 1 1h7a1 1 0 0 0 1-1V2a1 1 0 0 0-1-1zm7.138 9.995q.289.451.63.846c-.748.575-1.673 1.001-2.768 1.292.178.217.451.635.555.867 1.125-.359 2.08-.844 2.886-1.494.777.665 1.739 1.165 2.93 1.472.133-.254.414-.673.629-.89-1.125-.253-2.057-.694-2.82-1.284.681-.747 1.222-1.651 1.621-2.757H14V8h-3v1.047h.765c-.318.844-.74 1.546-1.272 2.13a6 6 0 0 1-.415-.492 2 2 0 0 1-.94.31"/></svg>',
        complete: '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" class="bi bi-check-circle-fill" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M16 8A8 8 0 1 1 0 8a8 8 0 0 1 16 0m-3.97-3.03a.75.75 0 0 0-1.08.022L7.477 9.417 5.384 7.323a.75.75 0 0 0-1.06 1.06L6.97 11.03a.75.75 0 0 0 1.079-.02l3.992-4.99a.75.75 0 0 0-.01-1.05z"/></svg>',
        outdated: '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" class="bi bi-exclamation-triangle-fill" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M8.982 1.566a1.13 1.13 0 0 0-1.96 0L.165 13.233c-.457.778.091 1.767.98 1.767h13.713c.889 0 1.438-.99.98-1.767zM8 5c.535 0 .954.462.9.995l-.35 3.507a.552.552 0 0 1-1.1 0L7.1 5.995A.905.905 0 0 1 8 5m.002 6a1 1 0 1 1 0 2 1 1 0 0 1 0-2"/></svg>',
        missing: '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" class="bi bi-x-circle-fill" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M16 8A8 8 0 1 1 0 8a8 8 0 0 1 16 0M5.354 4.646a.5.5 0 1 0-.708.708L7.293 8l-2.647 2.646a.5.5 0 0 0 .708.708L8 8.707l2.646 2.647a.5.5 0 0 0 .708-.708L8.707 8l2.647-2.646a.5.5 0 0 0-.708-.708L8 7.293z"/></svg>'
    };

    var state = { layoutId: 0, info: null, language: '', serial: 0 };

    function T( text, params ) {
        return typeof window.nglT === 'function' ? window.nglT( text, params ) : String( text ).replace( /%(\w+)/g, function ( m, k ) {
            return params && ( '%' + k ) in params ? params[ '%' + k ] : m;
        } );
    }

    function statusLabel( status ) {
        return status === 'outdated' ? T( 'Outdated' ) : status === 'missing' ? T( 'Missing' ) : T( 'Translated' );
    }

    function el( tag, className, text ) {
        var e = document.createElement( tag );
        if ( className ) e.className = className;
        if ( text !== undefined ) e.textContent = text;
        return e;
    }

    function badge( status ) {
        var b = el( 'span', 'exp-tr-badge exp-tr-badge-' + status );
        b.innerHTML = ICONS[ status ] || ICONS.complete;
        b.appendChild( el( 'span', 'exp-tr-sr', statusLabel( status ) ) );
        return b;
    }

    // --- API -----------------------------------------------------------------------------------------------------

    function apiUrl( path ) {
        var meta = document.querySelector( 'meta[name="explayouts-route-prefix"]' );
        return ( ( meta ? meta.content : '' ) + '/app/api/' + path ).replace( /\/+/g, '/' );
    }

    /** One request; never rejects: a network failure is status 0. */
    function request( method, path, body ) {
        var headers = { Accept: 'application/json' };
        var options = { method: method, credentials: 'same-origin', headers: headers };
        if ( method !== 'GET' ) {
            var token = document.querySelector( 'meta[name="ezxform-token"]' );
            if ( token && token.content ) headers[ 'X-CSRF-Token' ] = token.content;
            headers[ 'Content-Type' ] = 'application/json';
            options.body = JSON.stringify( body || {} );
        }
        return window.fetch( apiUrl( path ), options ).then( function ( response ) {
            return response.text().then( function ( text ) {
                var data = null;
                try { data = text ? JSON.parse( text ) : null; } catch ( e ) { data = null; }
                return { ok: response.ok, status: response.status, body: data };
            } );
        }, function () { return { ok: false, status: 0, body: null }; } );
    }

    function failure( res ) {
        if ( res.status === 403 ) return T( 'You are not allowed to change this language.' );
        var error = res.body && ( res.body.error || res.body );
        var message = error && typeof error === 'object' ? error.message : error;
        return typeof message === 'string' && message ? message : T( 'The request failed.' );
    }

    function layoutIdFromHash() {
        var m = /layout\/(\d+)/.exec( window.location.hash || '' );
        return m ? parseInt( m[ 1 ], 10 ) : 0;
    }

    // --- switch ----------------------------------------------------------------------------------------------------

    function loadStatus() {
        var id = state.layoutId, serial = ++state.serial;
        if ( !id ) return Promise.resolve();
        return request( 'GET', 'layouts/' + id + '/translation-status' ).then( function ( res ) {
            if ( serial !== state.serial || id !== state.layoutId ) return;
            var info = res.ok && res.body && res.body.languages && res.body.languages.length ? res.body : null;
            state.info = info;
            if ( !info && state.language ) leave();
            renderSwitch();
        } );
    }

    function renderSwitch() {
        var old = document.querySelector( '.exp-tr-switch' );
        if ( !state.info ) {
            if ( old ) old.remove();
            return;
        }
        var actions = document.querySelector( '.ngc .actions' );
        if ( !actions ) return;

        var group = el( 'div', 'exp-tr-switch' );
        group.setAttribute( 'role', 'group' );
        group.setAttribute( 'aria-label', T( 'Language' ) );
        group.insertAdjacentHTML( 'afterbegin', ICONS.translate );

        var main = el( 'button', 'exp-tr-lang exp-tr-lang-main', state.info.main_language );
        main.type = 'button';
        main.dataset.language = '';
        main.title = T( 'Main language' );
        main.setAttribute( 'aria-pressed', state.language === '' ? 'true' : 'false' );
        group.appendChild( main );

        state.info.languages.forEach( function ( language ) {
            var button = el( 'button', 'exp-tr-lang', language.language );
            button.type = 'button';
            button.dataset.language = language.language;
            button.dataset.status = language.status;
            button.setAttribute( 'aria-pressed', state.language === language.language ? 'true' : 'false' );
            if ( language.editable === false ) {
                button.disabled = true;
                button.title = T( 'You are not allowed to change this language.' );
            }
            button.appendChild( badge( language.status ) );
            group.appendChild( button );
        } );

        if ( old ) old.replaceWith( group ); else actions.insertBefore( group, actions.firstChild );
    }

    document.addEventListener( 'click', function ( event ) {
        var button = event.target && event.target.closest ? event.target.closest( '.exp-tr-switch .exp-tr-lang' ) : null;
        if ( !button || button.disabled ) return;
        event.preventDefault();
        select( button.dataset.language || '' );
    } );

    // --- mode ------------------------------------------------------------------------------------------------------

    function hideStructure() {
        Array.prototype.forEach.call( document.querySelectorAll( STRUCTURE ), function ( node ) {
            if ( node.closest( '.exp-tr-panel' ) || node.hasAttribute( 'data-exp-tr-hidden' ) || node.hidden ) return;
            node.setAttribute( 'data-exp-tr-hidden', '' );
            node.hidden = true;
        } );
    }

    function showStructure() {
        Array.prototype.forEach.call( document.querySelectorAll( '[data-exp-tr-hidden]' ), function ( node ) {
            node.removeAttribute( 'data-exp-tr-hidden' );
            node.hidden = false;
        } );
    }

    function select( language ) {
        if ( language === state.language ) return;
        if ( language === '' ) { leave(); renderSwitch(); return; }
        state.language = language;
        document.body.classList.add( 'exp-translation-mode' );
        hideStructure();
        renderSwitch();
        openPanel();
    }

    function leave() {
        state.language = '';
        document.body.classList.remove( 'exp-translation-mode' );
        showStructure();
        var panel = document.getElementById( 'exp-tr-panel' );
        if ( panel ) panel.remove();
    }

    // --- panel -----------------------------------------------------------------------------------------------------

    function openPanel() {
        var old = document.getElementById( 'exp-tr-panel' );
        if ( old ) old.remove();
        var language = state.language, layoutId = state.layoutId;

        var panel = el( 'section', 'exp-tr-panel' );
        panel.id = 'exp-tr-panel';
        panel.setAttribute( 'aria-label', T( 'Translate into %language', { '%language': language } ) );
        var head = el( 'header', 'exp-tr-panel-head' );
        head.appendChild( el( 'h2', 'exp-tr-title', T( 'Translate into %language', { '%language': language } ) ) );
        var back = el( 'button', 'exp-tr-back', T( 'Back to the main language' ) );
        back.type = 'button';
        back.addEventListener( 'click', function () { select( '' ); } );
        head.appendChild( back );
        panel.appendChild( head );
        var list = el( 'div', 'exp-tr-blocks' );
        var note = el( 'p', 'exp-tr-note', T( 'Loading...' ) );
        note.setAttribute( 'role', 'status' );
        panel.appendChild( note );
        panel.appendChild( list );
        document.body.appendChild( panel );

        request( 'GET', 'layouts/' + layoutId + '/blocks' ).then( function ( res ) {
            if ( language !== state.language || layoutId !== state.layoutId ) return;
            if ( !res.ok || !res.body ) { note.textContent = failure( res ); return; }
            var blocks = [];
            ( function walk( values ) {
                ( values || [] ).forEach( function ( block ) {
                    blocks.push( block );
                    ( block.placeholders || [] ).forEach( function ( p ) { walk( p.blocks ); } );
                } );
            } )( res.body.values );
            return Promise.all( blocks.map( function ( block ) {
                return request( 'GET', 'blocks/' + block.id + '/translations/' + encodeURIComponent( language ) );
            } ) ).then( function ( answers ) {
                if ( language !== state.language || layoutId !== state.layoutId ) return;
                var shown = 0;
                answers.forEach( function ( answer, i ) {
                    if ( !answer.ok || !answer.body || !answer.body.fields || !answer.body.fields.length ) return;
                    list.appendChild( blockCard( blocks[ i ], answer.body ) );
                    shown++;
                } );
                note.textContent = shown ? '' : T( 'This layout has no text to translate.' );
            } );
        } );
    }

    /** The non-empty lines of a list parameter, as the renderer reads them: "Title|Text". */
    function listLines( raw ) {
        return String( raw ).split( /\r\n|\r|\n/ ).filter( function ( line ) { return line.trim() !== ''; } );
    }

    function parseList( value ) {
        try {
            var list = JSON.parse( value );
            return Array.isArray( list ) ? list : [];
        } catch ( e ) { return []; }
    }

    function blockCard( block, answer ) {
        var card = el( 'article', 'exp-tr-block' );
        card.dataset.blockId = String( block.id );
        card.dataset.language = answer.language;
        var head = el( 'header', 'exp-tr-block-head' );
        head.appendChild( el( 'h3', 'exp-tr-block-name', block.name || block.definition_identifier ) );
        head.appendChild( el( 'span', 'exp-tr-block-type', block.definition_identifier ) );
        card.appendChild( head );

        var editable = answer.editable !== false;
        var outdated = [];
        answer.fields.forEach( function ( field ) {
            if ( field.status === 'outdated' ) outdated.push( field.name );
            card.appendChild( fieldBox( card, field, answer, editable ) );
        } );

        var message = el( 'p', 'exp-tr-message' );
        message.setAttribute( 'role', 'status' );
        var foot = el( 'footer', 'exp-tr-block-foot' );
        if ( editable ) {
            var save = el( 'button', 'exp-tr-save', T( 'Save translation' ) );
            save.type = 'button';
            save.addEventListener( 'click', function () { save_( block, card, answer.language, message ); } );
            foot.appendChild( save );
            if ( outdated.length ) {
                var all = el( 'button', 'exp-tr-confirm-all', T( 'Confirm all outdated' ) );
                all.type = 'button';
                all.addEventListener( 'click', function () { confirm_( block, card, answer.language, outdated, message ); } );
                foot.appendChild( all );
            }
        } else {
            message.textContent = T( 'You are not allowed to change this language.' );
        }
        foot.appendChild( message );
        card.appendChild( foot );
        return card;
    }

    function textarea( value, readOnly, label ) {
        var t = el( 'textarea', readOnly ? 'exp-tr-main' : 'exp-tr-input' );
        t.value = value;
        t.rows = 2;
        t.readOnly = readOnly;
        t.setAttribute( 'aria-label', label );
        return t;
    }

    function fieldBox( card, field, answer, editable ) {
        var box = el( 'div', 'exp-tr-field' );
        box.dataset.name = field.name;
        box.dataset.status = field.status || 'complete';
        var label = el( 'h4', 'exp-tr-label', field.name.replace( /[._]/g, ' ' ) );
        if ( field.status ) label.appendChild( badge( field.status ) );
        box.appendChild( label );

        var dot = field.name.indexOf( '.' );
        var rows = [];
        if ( dot === -1 ) {
            rows.push( { main: field.main, value: field.value } );
        } else {
            var part = field.name.slice( dot + 1 ) === 'title' ? 0 : 1;
            var values = parseList( field.value );
            listLines( field.main ).forEach( function ( line, i ) {
                var cells = line.split( '|' );
                var text = part === 0 ? cells[ 0 ] : cells.slice( 1 ).join( '|' );
                rows.push( { main: text, value: typeof values[ i ] === 'string' ? values[ i ] : '', item: i + 1 } );
            } );
            box.dataset.list = '1';
        }

        rows.forEach( function ( row ) {
            var line = el( 'div', 'exp-tr-row' );
            var mainCol = el( 'div', 'exp-tr-col' );
            mainCol.appendChild( el( 'span', 'exp-tr-caption', row.item ? T( 'Main text, line %n', { '%n': row.item } ) : T( 'Main text' ) ) );
            mainCol.appendChild( textarea( row.main, true, T( 'Main text' ) ) );
            var transCol = el( 'div', 'exp-tr-col' );
            transCol.appendChild( el( 'span', 'exp-tr-caption', row.item ? T( 'Translation, line %n', { '%n': row.item } ) : T( 'Translation' ) ) );
            var input = textarea( row.value, false, T( 'Translation' ) );
            input.disabled = !editable;
            input.addEventListener( 'input', function () { box.dataset.dirty = '1'; } );
            transCol.appendChild( input );
            line.appendChild( mainCol );
            line.appendChild( transCol );
            box.appendChild( line );
        } );

        if ( editable && field.status === 'outdated' ) {
            var confirm = el( 'button', 'exp-tr-confirm', T( 'Confirm' ) );
            confirm.type = 'button';
            confirm.title = T( 'The main text changed; keep this translation as it is.' );
            confirm.addEventListener( 'click', function () {
                var cardEl = box.closest( '.exp-tr-block' );
                confirm_( { id: cardEl.dataset.blockId, name: cardEl.querySelector( '.exp-tr-block-name' ).textContent,
                            definition_identifier: cardEl.querySelector( '.exp-tr-block-type' ).textContent },
                          cardEl, cardEl.dataset.language, [ field.name ], cardEl.querySelector( '.exp-tr-message' ) );
            } );
            box.appendChild( confirm );
        }
        return box;
    }

    function replaceCard( card, block, body ) {
        if ( !body || !body.fields ) return;
        card.replaceWith( blockCard( block, body ) );
    }

    /** Sends the changed fields of a block; a list field is sent whole, one entry per line. */
    function save_( block, card, language, message ) {
        var values = {};
        Array.prototype.forEach.call( card.querySelectorAll( '.exp-tr-field[data-dirty]' ), function ( box ) {
            var inputs = Array.prototype.map.call( box.querySelectorAll( '.exp-tr-input' ), function ( t ) { return t.value; } );
            values[ box.dataset.name ] = box.dataset.list ? inputs : ( inputs[ 0 ] || '' );
        } );
        if ( !Object.keys( values ).length ) { message.textContent = T( 'Nothing to save.' ); return; }
        message.textContent = T( 'Saving...' );
        request( 'PUT', 'blocks/' + block.id + '/translations/' + encodeURIComponent( language ), { values: values } ).then( function ( res ) {
            if ( !res.ok ) { message.textContent = failure( res ); return; }
            replaceCard( card, block, res.body );
            var fresh = document.querySelector( '.exp-tr-block[data-block-id="' + block.id + '"] .exp-tr-message' );
            if ( fresh ) fresh.textContent = T( 'Saved.' );
            loadStatus();
        } );
    }

    /** Confirms translations that stand although the main text changed; unsaved input is not confirmed. */
    function confirm_( block, card, language, names, message ) {
        if ( card.querySelector( '.exp-tr-field[data-dirty]' ) ) {
            message.textContent = T( 'Save your changes before confirming.' );
            return;
        }
        message.textContent = T( 'Saving...' );
        request( 'POST', 'blocks/' + block.id + '/translations/' + encodeURIComponent( language ) + '/confirm', { names: names } ).then( function ( res ) {
            if ( !res.ok ) { message.textContent = failure( res ); return; }
            replaceCard( card, block, res.body );
            var fresh = document.querySelector( '.exp-tr-block[data-block-id="' + block.id + '"] .exp-tr-message' );
            if ( fresh ) fresh.textContent = T( 'Confirmed.' );
            loadStatus();
        } );
    }

    // --- start -----------------------------------------------------------------------------------------------------

    function follow() {
        var id = layoutIdFromHash();
        if ( id !== state.layoutId ) {
            if ( state.language ) leave();
            state.layoutId = id;
            state.info = null;
            var old = document.querySelector( '.exp-tr-switch' );
            if ( old ) old.remove();
            loadStatus();
        }
    }

    function start() {
        follow();
        window.addEventListener( 'hashchange', follow );
        // The app redraws its header on every change of state: the switch is put back, and in translation mode what
        // the app draws anew of the structure controls is hidden again.
        var root = document.getElementById( 'app' ) || document.body;
        new MutationObserver( function () {
            if ( state.info && !document.querySelector( '.exp-tr-switch' ) ) renderSwitch();
            if ( state.language ) hideStructure();
        } ).observe( root, { childList: true, subtree: true } );
    }

    window.explayoutsTranslation = { select: select, refresh: loadStatus };

    if ( document.readyState === 'loading' ) document.addEventListener( 'DOMContentLoaded', start ); else start();
} )();

/**
 * Translation mode of the layout editor (design/standard/javascript/explayouts-translation.js): the language switch
 * in the header with a badge per language, the panel with the main text read-only beside the translation, Confirm on
 * outdated fields, the structure controls hidden, and the calls to the translation API. The page is a small stand-in
 * for the editor's header and structure controls; the API is a fake that records what it was asked.
 *
 * Run: npm ci && npm test (in extension/explayouts_ui_api)
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GPL-2.0-or-later
 */
import { test, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { GlobalRegistrator } from '@happy-dom/global-registrator';

const root = resolve( dirname( fileURLToPath( import.meta.url ) ), '../..' );
const script = readFileSync( resolve( root, 'design/standard/javascript/explayouts-translation.js' ), 'utf8' );
const BASE = '/admin/explayouts_ui_api';

const field = ( name, main, value, status ) => ( { name, main, value, status } );

function answer( blockId, language, fields, extra = {} ) {
    return { block_id: blockId, layout_id: 1, language, main_language: 'ger-DE', fields, editable: true, editable_languages: null, ...extra };
}

/** A fake of the translation routes of the editor's API, in memory. */
function createApi() {
    const api = {
        requests: [],
        languages: [ { language: 'eng-GB', status: 'outdated', fields: [], editable: true },
                     { language: 'fre-FR', status: 'missing', fields: [], editable: false } ],
        blocks: [ { id: 10, name: 'Welcome', definition_identifier: 'title', placeholders: [] },
                  { id: 20, name: 'Features', definition_identifier: 'features',
                    placeholders: [ { identifier: 'main', blocks: [ { id: 21, name: 'Inner', definition_identifier: 'quote', placeholders: [] } ] } ] },
                  { id: 30, name: 'Picture', definition_identifier: 'image', placeholders: [] } ],
        fields: {
            10: [ field( 'title', 'Hallo', 'Hello', 'outdated' ), field( 'subtitle', 'Welt', 'World', 'outdated' ) ],
            20: [ field( 'items.title', "Eins|Text eins\nZwei|Text zwei", JSON.stringify( [ 'One', '' ] ), 'outdated' ),
                  field( 'items.text', "Eins|Text eins\nZwei|Text zwei", '', 'missing' ) ],
            21: [ field( 'quote', 'Zitat', 'Quote', 'complete' ) ],
            30: []
        },
        failWith: null,
        handle( method, path, body ) {
            let m;
            if ( path.endsWith( '/layouts/1/translation-status' ) )
                return { status: 200, body: { layout_id: 1, main_language: 'ger-DE', languages: api.languages, structure_editable: true, editable_languages: null } };
            if ( path.endsWith( '/layouts/1/blocks' ) ) return { status: 200, body: { values: api.blocks, total: api.blocks.length } };
            if ( ( m = /\/blocks\/(\d+)\/translations\/([\w-]+)(\/confirm)?$/.exec( path ) ) ) {
                const id = Number( m[ 1 ] );
                if ( method === 'GET' ) return { status: 200, body: answer( id, m[ 2 ], api.fields[ id ] ) };
                if ( api.failWith ) return api.failWith;
                if ( m[ 3 ] ) {
                    for ( const f of api.fields[ id ] ) if ( body.names.includes( f.name ) ) f.status = 'complete';
                    return { status: 200, body: { ...answer( id, m[ 2 ], api.fields[ id ] ), confirmed: body.names, not_confirmed: [] } };
                }
                for ( const [ name, value ] of Object.entries( body.values ) ) {
                    const f = api.fields[ id ].find( ( x ) => x.name === name );
                    f.value = Array.isArray( value ) ? JSON.stringify( value ) : value;
                    f.status = 'complete';
                }
                return { status: 200, body: answer( id, m[ 2 ], api.fields[ id ] ) };
            }
            return { status: 404, body: { error: 'Unknown resource.' } };
        }
    };
    return api;
}

let open = 0;
async function settle() {
    for ( let i = 0; i < 40; i++ ) {
        await new Promise( ( done ) => setTimeout( done, 2 ) );
        if ( open === 0 && i > 2 ) return;
    }
}

async function openPage( api ) {
    // happy-dom's window is the global object: what an earlier page set stays
    delete globalThis.explayoutsTranslationReady;
    delete globalThis.explayoutsTranslation;
    GlobalRegistrator.register( { url: 'https://example.test' + BASE + '/app#layout/1/edit', settings: { disableJavaScriptFileLoading: true } } );
    document.head.innerHTML = '<meta name="explayouts-route-prefix" content="' + BASE + '"><meta name="ezxform-token" content="token-1">';
    document.body.innerHTML = '<div id="app" class="ngc"><div class="header"><div class="actions"><a class="js-publish" href="#">Publish</a>'
        + '<a class="js-show-form" href="#">Edit name</a></div></div>'
        + '<div class="left-toolbar"><button class="add-block-btn">Add</button></div>'
        + '<div class="block-header"><div class="handle"></div><div class="dropdown"><ul><li class="js-destroy">Delete</li></ul></div></div></div>';
    window.fetch = async ( url, init = {} ) => {
        const parsed = new URL( url, window.location.href );
        const headers = {};
        new Headers( init.headers || {} ).forEach( ( v, k ) => { headers[ k.toLowerCase() ] = v; } );
        const request = { method: ( init.method || 'GET' ).toUpperCase(), path: parsed.pathname, headers, body: init.body ? JSON.parse( init.body ) : null };
        api.requests.push( request );
        open++;
        try {
            await new Promise( ( done ) => setTimeout( done, 0 ) );
            const result = api.handle( request.method, request.path, request.body );
            return new Response( JSON.stringify( result.body ), { status: result.status, headers: { 'Content-Type': 'application/json' } } );
        } finally { open--; }
    };
    ( 0, eval )( script );
    await settle();
}

const click = ( node ) => node.dispatchEvent( new MouseEvent( 'click', { bubbles: true, cancelable: true } ) );
const q = ( selector ) => document.querySelector( selector );
const qa = ( selector ) => Array.from( document.querySelectorAll( selector ) );

async function translate( api, language = 'eng-GB' ) {
    await openPage( api );
    click( q( '.exp-tr-lang[data-language="' + language + '"]' ) );
    await settle();
}

afterEach( () => { if ( globalThis.window ) GlobalRegistrator.unregister(); } );

test( 'the header gets a switch with the main language and every other language, each with its status badge', async () => {
    const api = createApi();
    await openPage( api );
    const buttons = qa( '.exp-tr-switch .exp-tr-lang' );
    assert.deepEqual( buttons.map( ( b ) => b.dataset.language ), [ '', 'eng-GB', 'fre-FR' ] );
    assert.equal( buttons[ 0 ].getAttribute( 'aria-pressed' ), 'true', 'the main language is shown first' );
    assert.equal( buttons[ 0 ].querySelector( '.exp-tr-badge' ), null, 'the main language has no badge' );
    assert.ok( buttons[ 1 ].querySelector( '.exp-tr-badge-outdated svg.bi-exclamation-triangle-fill' ) );
    assert.match( buttons[ 1 ].querySelector( '.exp-tr-sr' ).textContent, /Outdated/ );
    assert.ok( buttons[ 2 ].querySelector( '.exp-tr-badge-missing svg.bi-x-circle-fill' ) );
    assert.equal( buttons[ 2 ].disabled, true, 'a language the user may not edit cannot be chosen' );
    assert.ok( q( '.ngc .actions' ).firstElementChild.classList.contains( 'exp-tr-switch' ), 'in front of the header buttons' );
    assert.equal( api.requests[ 0 ].path, BASE + '/app/api/layouts/1/translation-status' );
} );

test( 'there is no switch for a layout without a second language', async () => {
    const api = createApi();
    api.languages = [];
    await openPage( api );
    assert.equal( q( '.exp-tr-switch' ), null );
} );

test( 'a complete language shows the translated badge', async () => {
    const api = createApi();
    api.languages = [ { language: 'eng-GB', status: 'complete', fields: [], editable: true } ];
    await openPage( api );
    assert.ok( q( '.exp-tr-lang[data-language="eng-GB"] .exp-tr-badge-complete svg.bi-check-circle-fill' ) );
} );

test( 'choosing a language opens translation mode with the blocks that have translatable text, nested ones included', async () => {
    const api = createApi();
    await translate( api );
    assert.ok( document.body.classList.contains( 'exp-translation-mode' ) );
    assert.equal( q( '.exp-tr-lang[data-language="eng-GB"]' ).getAttribute( 'aria-pressed' ), 'true' );
    assert.deepEqual( qa( '.exp-tr-block' ).map( ( b ) => b.dataset.blockId ), [ '10', '20', '21' ], 'block 30 has nothing to translate' );
    assert.match( q( '.exp-tr-title' ).textContent, /eng-GB/ );
    assert.ok( api.requests.some( ( r ) => r.path === BASE + '/app/api/blocks/21/translations/eng-GB' ) );
} );

test( 'each field shows the main text read-only beside an editable translation', async () => {
    const api = createApi();
    await translate( api );
    const title = q( '.exp-tr-block[data-block-id="10"] .exp-tr-field[data-name="title"]' );
    const row = title.querySelector( '.exp-tr-row' );
    const [ main, input ] = Array.from( row.querySelectorAll( 'textarea' ) );
    assert.equal( main.value, 'Hallo' );
    assert.equal( main.readOnly, true );
    assert.equal( input.value, 'Hello' );
    assert.equal( input.readOnly, false );
    assert.equal( input.disabled, false );
    assert.equal( title.querySelectorAll( '.exp-tr-main' ).length, 1, 'only the main text is read-only' );
    assert.equal( q( '.exp-tr-block[data-block-id="10"] .exp-tr-field[data-name="subtitle"]' ) !== null, true );
    assert.equal( qa( '.exp-tr-block[data-block-id="10"] .exp-tr-field' ).length, 2, 'only the translatable fields' );
} );

test( 'the fields of a list parameter are shown by line, with the main text of the sub-field', async () => {
    const api = createApi();
    await translate( api );
    const titles = qa( '.exp-tr-field[data-name="items.title"] .exp-tr-row' );
    assert.deepEqual( titles.map( ( r ) => r.querySelector( '.exp-tr-main' ).value ), [ 'Eins', 'Zwei' ] );
    assert.deepEqual( titles.map( ( r ) => r.querySelector( '.exp-tr-input' ).value ), [ 'One', '' ] );
    assert.ok( titles.every( ( r ) => r.querySelector( '.exp-tr-main' ).readOnly ) );
    const texts = qa( '.exp-tr-field[data-name="items.text"] .exp-tr-row' );
    assert.deepEqual( texts.map( ( r ) => r.querySelector( '.exp-tr-main' ).value ), [ 'Text eins', 'Text zwei' ] );
} );

test( 'structure controls are hidden in translation mode, also those the app draws later, and back in the main language', async () => {
    const api = createApi();
    await openPage( api );
    const toolbar = q( '.left-toolbar' );
    assert.equal( toolbar.hidden, false );
    click( q( '.exp-tr-lang[data-language="eng-GB"]' ) );
    await settle();
    for ( const selector of [ '.left-toolbar', '.add-block-btn', '.js-show-form', '.block-header .handle', '.block-header .dropdown', '.js-destroy' ] )
        assert.equal( q( selector ).closest( '[hidden]' ) !== null, true, selector + ' is hidden' );
    assert.equal( q( '.js-publish' ).hidden, false, 'publishing stays' );
    const added = document.createElement( 'button' );
    added.className = 'add-block-btn';
    q( '#app' ).appendChild( added );
    await settle();
    assert.equal( added.hidden, true, 'a control drawn later is hidden as well' );
    click( q( '.exp-tr-back' ) );
    await settle();
    assert.equal( document.body.classList.contains( 'exp-translation-mode' ), false );
    assert.equal( q( '#exp-tr-panel' ), null );
    assert.equal( qa( '[hidden]' ).length, 0, 'every control is back' );
    assert.equal( q( '.exp-tr-lang-main' ).getAttribute( 'aria-pressed' ), 'true' );
} );

test( 'saving sends the changed fields only, with the form token; a list field goes whole', async () => {
    const api = createApi();
    await translate( api );
    const title = q( '.exp-tr-block[data-block-id="10"] .exp-tr-field[data-name="title"] .exp-tr-input' );
    title.value = 'Hello there';
    title.dispatchEvent( new Event( 'input', { bubbles: true } ) );
    click( q( '.exp-tr-block[data-block-id="10"] .exp-tr-save' ) );
    await settle();
    let put = api.requests.filter( ( r ) => r.method === 'PUT' ).pop();
    assert.equal( put.path, BASE + '/app/api/blocks/10/translations/eng-GB' );
    assert.equal( put.headers[ 'x-csrf-token' ], 'token-1' );
    assert.deepEqual( put.body, { values: { title: 'Hello there' } } );
    assert.equal( q( '.exp-tr-block[data-block-id="10"] .exp-tr-field[data-name="title"]' ).dataset.status, 'complete', 'the answer redraws the block' );
    assert.match( q( '.exp-tr-block[data-block-id="10"] .exp-tr-message' ).textContent, /Saved/ );

    const second = qa( '.exp-tr-field[data-name="items.title"] .exp-tr-input' )[ 1 ];
    second.value = 'Two';
    second.dispatchEvent( new Event( 'input', { bubbles: true } ) );
    click( q( '.exp-tr-block[data-block-id="20"] .exp-tr-save' ) );
    await settle();
    put = api.requests.filter( ( r ) => r.method === 'PUT' ).pop();
    assert.deepEqual( put.body, { values: { 'items.title': [ 'One', 'Two' ] } } );
} );

test( 'saving without a change sends nothing', async () => {
    const api = createApi();
    await translate( api );
    click( q( '.exp-tr-block[data-block-id="10"] .exp-tr-save' ) );
    await settle();
    assert.equal( api.requests.filter( ( r ) => r.method === 'PUT' ).length, 0 );
    assert.match( q( '.exp-tr-block[data-block-id="10"] .exp-tr-message' ).textContent, /Nothing to save/ );
} );

test( 'a field that is outdated has a Confirm button; confirming calls the API for that field and redraws it', async () => {
    const api = createApi();
    await translate( api );
    const box = q( '.exp-tr-block[data-block-id="10"] .exp-tr-field[data-name="title"]' );
    assert.equal( box.dataset.status, 'outdated' );
    assert.ok( box.querySelector( '.exp-tr-confirm' ) );
    assert.equal( q( '.exp-tr-block[data-block-id="21"] .exp-tr-confirm' ), null, 'a complete field needs none' );
    click( box.querySelector( '.exp-tr-confirm' ) );
    await settle();
    const post = api.requests.filter( ( r ) => r.method === 'POST' ).pop();
    assert.equal( post.path, BASE + '/app/api/blocks/10/translations/eng-GB/confirm' );
    assert.equal( post.headers[ 'x-csrf-token' ], 'token-1' );
    assert.deepEqual( post.body, { names: [ 'title' ] } );
    const after = q( '.exp-tr-block[data-block-id="10"] .exp-tr-field[data-name="title"]' );
    assert.equal( after.dataset.status, 'complete' );
    assert.equal( after.querySelector( '.exp-tr-confirm' ), null );
    assert.equal( q( '.exp-tr-block[data-block-id="10"] .exp-tr-field[data-name="subtitle"]' ).dataset.status, 'outdated', 'the other field is untouched' );
} );

test( 'confirm all of a block names every outdated field of it, list sub-fields included', async () => {
    const api = createApi();
    await translate( api );
    click( q( '.exp-tr-block[data-block-id="20"] .exp-tr-confirm-all' ) );
    await settle();
    const post = api.requests.filter( ( r ) => r.method === 'POST' ).pop();
    assert.equal( post.path, BASE + '/app/api/blocks/20/translations/eng-GB/confirm' );
    assert.deepEqual( post.body, { names: [ 'items.title' ] }, 'the missing field is not outdated' );
    assert.equal( q( '.exp-tr-block[data-block-id="20"] .exp-tr-confirm-all' ), null );
    assert.equal( q( '.exp-tr-block[data-block-id="21"] .exp-tr-confirm-all' ), null );
} );

test( 'unsaved input is not confirmed', async () => {
    const api = createApi();
    await translate( api );
    const input = q( '.exp-tr-block[data-block-id="10"] .exp-tr-field[data-name="title"] .exp-tr-input' );
    input.value = 'Changed';
    input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
    click( q( '.exp-tr-block[data-block-id="10"] .exp-tr-confirm-all' ) );
    await settle();
    assert.equal( api.requests.filter( ( r ) => r.method === 'POST' ).length, 0 );
    assert.match( q( '.exp-tr-block[data-block-id="10"] .exp-tr-message' ).textContent, /Save your changes/ );
    assert.equal( input.value, 'Changed', 'the input is kept' );
} );

test( 'a refused save (403) says so and keeps what was typed', async () => {
    const api = createApi();
    await translate( api );
    api.failWith = { status: 403, body: { error: { code: 403, reason: 'language_denied', message: 'No.' } } };
    const input = q( '.exp-tr-block[data-block-id="10"] .exp-tr-field[data-name="title"] .exp-tr-input' );
    input.value = 'Typed';
    input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
    click( q( '.exp-tr-block[data-block-id="10"] .exp-tr-save' ) );
    await settle();
    assert.match( q( '.exp-tr-block[data-block-id="10"] .exp-tr-message' ).textContent, /not allowed to change this language/ );
    assert.equal( q( '.exp-tr-block[data-block-id="10"] .exp-tr-field[data-name="title"] .exp-tr-input' ).value, 'Typed' );
} );

test( 'a language the user may not edit is shown without inputs or buttons to save', async () => {
    const api = createApi();
    api.handle = ( ( original ) => ( method, path, body ) => {
        const result = original( method, path, body );
        if ( method === 'GET' && /translations\/eng-GB$/.test( path ) ) result.body.editable = false;
        return result;
    } )( api.handle );
    await translate( api );
    assert.equal( qa( '.exp-tr-input' ).every( ( t ) => t.disabled ), true );
    assert.equal( qa( '.exp-tr-save, .exp-tr-confirm, .exp-tr-confirm-all' ).length, 0 );
    assert.match( q( '.exp-tr-message' ).textContent, /not allowed/ );
} );

test( 'the page script uses no jQuery and no inline style or handler', () => {
    const code = script.replace( /\/\*[\s\S]*?\*\/|\/\/.*$/gm, '' );
    assert.doesNotMatch( code, /jQuery|(?<![\w.])\$[(.]|\.modal\(|\.style\b|setAttribute\(\s*'style'|\bon[a-z]+=/ );
} );

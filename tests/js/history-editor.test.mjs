/**
 * The history of a layout in the layout editor (design/standard/javascript/explayouts-history.js): the button in the
 * header, the dialog with the versions, the question before a version replaces the draft, and the calls to the API.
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
const script = readFileSync( resolve( root, 'design/standard/javascript/explayouts-history.js' ), 'utf8' );
const BASE = '/admin/explayouts_ui_api';
const settle = () => new Promise( ( done ) => setTimeout( done, 40 ) );
const q = ( selector ) => document.querySelector( selector );
const qa = ( selector ) => Array.from( document.querySelectorAll( selector ) );

const HISTORY = { enabled: true, keep: 10, has_draft: true, can_restore: true, preview: '/admin/explayouts_ui/layout_preview/7/2/(version)/',
    versions: [ { version: 2, name: 'Home <b>', published: 1700000000, archived: 1700100000 }, { version: 1, name: 'Home', published: 1600000000, archived: 1700000000 } ] };

async function openPage( history, restored = { status: 200, body: { draft_id: 9, unlinked_zones: [] } } ) {
    delete globalThis.explayoutsHistoryReady;
    GlobalRegistrator.register( { url: 'https://example.test' + BASE + '/app#layout/7/edit', settings: { disableJavaScriptFileLoading: true } } );
    document.head.innerHTML = '<meta name="explayouts-route-prefix" content="' + BASE + '"><meta name="ezxform-token" content="token-1">';
    document.body.innerHTML = '<div id="app" class="ngc"><div class="header"><div class="actions"><a class="js-publish" href="#">Publish</a></div></div></div>';
    const requests = [];
    window.fetch = async ( url, init = {} ) => {
        requests.push( { method: init.method, path: new URL( url, window.location.href ).pathname, headers: init.headers } );
        const answer = init.method === 'POST' ? restored : { status: 200, body: history };
        return new Response( JSON.stringify( answer.body ), { status: answer.status } );
    };
    window.location.reload = () => { requests.reloaded = true; };
    ( 0, eval )( script );
    await settle();
    return requests;
}

afterEach( () => GlobalRegistrator.unregister() );

test( 'the button is there only when versions are kept or exist', async () => {
    await openPage( { ...HISTORY, enabled: false, versions: [] } );
    assert.equal( q( '.exp-hist-open' ), null );
} );

test( 'the button comes back when the app redraws its header', async () => {
    await openPage( HISTORY );
    assert.ok( q( '.ngc .actions .exp-hist-open' ) );
    q( '.header' ).innerHTML = '<div class="actions"></div>';
    await settle();
    assert.equal( qa( '.exp-hist-open' ).length, 1 );
} );

test( 'the dialog lists the versions with their preview, names as text', async () => {
    await openPage( HISTORY );
    q( '.exp-hist-open' ).click();
    await settle();
    const items = qa( '.exp-hist-item' );
    assert.equal( items.length, 2 );
    assert.equal( items[ 0 ].querySelector( 'strong' ).textContent, 'Version 2 Home <b>' );
    assert.equal( items[ 0 ].querySelector( 'a' ).getAttribute( 'href' ), '/admin/explayouts_ui/layout_preview/7/2/(version)/2' );
} );

test( 'restoring asks first, sends the form token and opens the new draft', async () => {
    const requests = await openPage( HISTORY );
    q( '.exp-hist-open' ).click();
    await settle();
    qa( '.exp-hist-restore' )[ 1 ].click();
    assert.match( q( '.exp-hist-ask' ).textContent, /changes of the draft are lost/ );
    assert.equal( requests.filter( ( r ) => r.method === 'POST' ).length, 0 );
    q( '.exp-hist-ask .exp-hist-primary' ).click();
    await settle();
    const post = requests.find( ( r ) => r.method === 'POST' );
    assert.equal( post.path, BASE + '/app/api/layouts/7/versions/1/restore' );
    assert.equal( post.headers[ 'X-CSRF-Token' ], 'token-1' );
    assert.equal( window.location.hash, '#layout/9/edit' );
} );

test( 'a refusal is shown in the dialog', async () => {
    await openPage( HISTORY, { status: 409, body: { message: 'Not this one.' } } );
    q( '.exp-hist-open' ).click();
    await settle();
    q( '.exp-hist-restore' ).click();
    q( '.exp-hist-ask .exp-hist-primary' ).click();
    await settle();
    assert.equal( q( '.exp-hist-message' ).textContent, 'Not this one.' );
    assert.equal( window.location.hash, '#layout/7/edit' );
} );

test( 'without the right to change the layout there is no restore button', async () => {
    await openPage( { ...HISTORY, can_restore: false } );
    q( '.exp-hist-open' ).click();
    await settle();
    assert.equal( q( '.exp-hist-restore' ), null );
    assert.equal( qa( '.exp-hist-item a' ).length, 2 );
} );

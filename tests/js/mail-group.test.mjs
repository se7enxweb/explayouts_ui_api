/**
 * The lists of the layout's group (the part "The group of the editor's lists" of
 * design/standard/javascript/explayouts-app-head.js, node --test, happy-dom): the layout types, the shared layouts and
 * the new layout form are asked for with the layout the editor opens (?layout=<id> of #layout/<id>) and the group the
 * page was opened for (?group=mail), so the API answers a mail layout with the mail lists; every other address is
 * left as it is. explayouts-app.js passes the GET requests through it.
 *
 * Run: npm ci && npm test (in extension/explayouts_ui_api)
 *
 * @license GPL-2.0-or-later
 */
import { test, before, after, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { GlobalRegistrator } from '@happy-dom/global-registrator';

const root = resolve( dirname( fileURLToPath( import.meta.url ) ), '../..' );
const headScript = readFileSync( resolve( root, 'design/standard/javascript/explayouts-app-head.js' ), 'utf8' );
const appScript = readFileSync( resolve( root, 'design/standard/javascript/explayouts-app.js' ), 'utf8' );

/** The part of javascript/explayouts-app-head.js from the marker to the end of the function expression after it. */
function script( marker ) {
    const at = headScript.indexOf( marker );
    assert.ok( at >= 0, marker );
    const end = headScript.indexOf( '\n})();', at );
    assert.ok( end > at, marker + ' ends' );
    return headScript.slice( at, end + '\n})();'.length );
}
const groupScript = script( "// The group of the editor's lists" );
const run = () => new Function( groupScript )();
const API = '/admin/explayouts_ui_api/app/api/';

before( () => {
    GlobalRegistrator.register( { url: 'https://example.test/admin/explayouts_ui_api/app#layout/12/edit/eng',
                                  settings: { navigation: { disableMainFrameNavigation: true } } } );
} );
after( async () => {
    await GlobalRegistrator.unregister();
} );
beforeEach( () => {
    window.explayoutsGroup = '';
    window.location.hash = '#layout/12/edit/eng';
} );

test( 'the layout types and shared layouts are asked for with the layout the editor opens', () => {
    run();
    assert.equal( window.explayoutsGroupUrl( API + 'config/layout_types' ), API + 'config/layout_types?layout=12' );
    assert.equal( window.explayoutsGroupUrl( API + 'layouts/shared?via=shared' ), API + 'layouts/shared?via=shared&layout=12' );
} );

test( 'the group the page was opened for is carried too', () => {
    window.explayoutsGroup = 'mail';
    run();
    assert.equal( window.explayoutsGroupUrl( API + 'config/layout_types' ), API + 'config/layout_types?layout=12&group=mail' );
    window.location.hash = '#layout';
    assert.equal( window.explayoutsGroupUrl( '/admin/explayouts_ui_api/app/layouts/form/create' ),
                  '/admin/explayouts_ui_api/app/layouts/form/create?group=mail', 'the new layout form: no layout yet' );
} );

test( 'what a request names already is kept', () => {
    window.explayoutsGroup = 'mail';
    run();
    assert.equal( window.explayoutsGroupUrl( API + 'config/layout_types?layout=3&group=site' ), API + 'config/layout_types?layout=3&group=site' );
} );

test( 'other addresses are left as they are', () => {
    window.explayoutsGroup = 'mail';
    run();
    for ( const url of [ API + 'config/block_types?layout=12', API + 'layouts/12?published=false', API + 'layouts',
                         'https://evil.example/admin/explayouts_ui_api/app/api/config/layout_types', 42 ] ) {
        assert.equal( window.explayoutsGroupUrl( url ), url, String( url ) );
    }
} );

test( 'without a group and without a layout route nothing is added', () => {
    window.location.hash = '#';
    run();
    assert.equal( window.explayoutsGroupUrl( API + 'config/layout_types' ), API + 'config/layout_types' );
} );

test( 'explayouts-app.js passes the reading requests through it', () => {
    assert.match( appScript, /XMLHttpRequest\.prototype\.open = function\(method, url, async, user, password\) \{\n[^]*?explayoutsGroupUrl\(url\)/ );
    assert.match( appScript, /window\.fetch = function\(url, options\) \{\n[^]*?explayoutsGroupUrl\(url\)/ );
} );

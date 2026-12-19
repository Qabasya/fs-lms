import test from 'node:test';
import assert from 'node:assert/strict';
import { menuPlacement, renderRowActions } from '../../src/js/admin/modules/row-actions.js';

test( 'Only available commands render. The first is primary and a single command has no menu', () => {
    const view = { label: 'Просмотр' };
    const download = { label: 'Экспорт' };
    assert.equal( renderRowActions( [ false ] ), '' );
    assert.doesNotMatch( renderRowActions( [ null, download ] ), /popover/ );
    const html = renderRowActions( [ null, view, false, download ] );
    assert.match( html, /Просмотр<\/button>.*popovertarget=.*popover>.*Экспорт<\/button>/ );
    assert.notEqual( html, renderRowActions( [ view, download ] ) );
} );

test( 'Menu flips when even one pixel is missing below the button', () => {
    const viewport = { top: 0, left: 0, height: 400, width: 300 };
    const rect = { top: 270, bottom: 296, right: 280 };
    assert.equal( menuPlacement( rect, 100, 120, viewport ).top, 300 );
    assert.equal( menuPlacement( rect, 101, 120, viewport ).top, 165 );
} );

test( 'Oversized menus use the larger side, stay inside the visual viewport and scroll', () => {
    const viewport = { top: 40, left: 10, height: 200, width: 180 };
    const rect = { top: 80, bottom: 104, right: 35 };
    assert.deepEqual( menuPlacement( rect, 240, 150, viewport ), { top: 108, left: 10, maxHeight: 132 } );
    assert.deepEqual( menuPlacement( { top: 180, bottom: 204, right: 280 }, 240, 150, viewport ),
        { top: 40, left: 40, maxHeight: 136 } );
} );

test('link commands keep safe navigation attributes, but cannot execute arbitrary URLs', () => {
    const html = renderRowActions([{ label: 'А & Б', href: '/admin.php?page=abc&tab=1', title: 'Открыть', 'data-id': 0 }]);
    assert.match(html, /<a href="\/admin\.php\?page=abc&amp;tab=1" title="Открыть" data-id="0">А &amp; Б<\/a>/);
    assert.match(renderRowActions([{ label: 'bad', href: 'java\nscript:alert(1)' }]), /href=""/);
    assert.doesNotMatch(renderRowActions([{ label: 'bad', href: '/safe', onclick: 'alert(1)' }]), /onclick/);
});

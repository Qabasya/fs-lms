import test from 'node:test';
import assert from 'node:assert/strict';
import { rowActionAnchor } from '../../src/js/common/components/row-actions.js';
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

test('Manage and admin use the same renderer; menu anchor carries stable escaped data', async () => {
    const shared = await import('../../src/js/common/components/row-actions.js');
    assert.equal(renderRowActions, shared.renderRowActions);
    const html = shared.renderRowActions([{ label: 'Изменить' }, { label: 'Удалить', class: 'fs-text-danger' }], {
        moreLabel: 'Действия: "Группа"',
        moreData: { 'data-record': 'a"b', onclick: 'invalid()' },
    });
    assert.match(html, /aria-label="Действия: &quot;Группа&quot;" data-record="a&quot;b"/);
    assert.match(html, /class="fs-text-danger">Удалить/);
    assert.match(html, /class="fs-row-actions__more"[^>]*><svg/);
    assert.doesNotMatch(html, /…<\/button>/);
    assert.doesNotMatch(html, /onclick/);
});

test('icon layout keeps direct actions, menu, and destructive action in order', () => {
    const commands = [
        { label: 'Изменить', icon: 'edit', 'data-command': 'edit' },
        { label: 'В архив', 'data-command': 'archive' },
        { label: 'Экспорт', 'data-command': 'export' },
        { label: 'Удалить', icon: 'delete', 'data-command': 'delete' },
    ];
    const html = renderRowActions(commands, { variant: 'icons', moreData: { 'data-record': 'inf' } });
    assert.match(html, /fs-row-actions--icons/);
    assert.match(html, /aria-label="Изменить" data-tooltip="Изменить"[^>]*><svg/);
    assert.match(html, /data-command="edit".*popovertarget=.*data-command="archive">В архив.*data-command="export">Экспорт.*<\/div><button[^>]*data-command="delete"/);
    assert.match(html, /class="fs-row-actions__icon fs-text-danger"/);
    assert.match(html, /data-tooltip-placement="anchor" data-record="inf"/);
    assert.doesNotMatch(renderRowActions(commands), /fs-row-actions--icons/);
});

test('icon layout supports direct-only and menu-only rows without placeholder actions', () => {
    const view = { label: 'Просмотр', icon: 'view', href: '/profile/' };
    const transfer = { label: 'Перевести', icon: 'transfer' };
    const expel = { label: 'Отчислить', icon: 'expel' };
    const direct = renderRowActions([view, false, expel], { variant: 'icons' });
    assert.doesNotMatch(direct, /popover/);
    assert.match(direct, /href="\/profile\/"[^>]*aria-label="Просмотр"/);
    assert.equal((direct.match(/<svg/g) || []).length, 2);
    const student = renderRowActions([view, { label: 'Экспорт' }, transfer, expel], { variant: 'icons' });
    assert.match(student, /aria-label="Просмотр".*popovertarget=.*popover>.*Экспорт<\/button>.*Перевести<\/button><\/div><button[^>]*aria-label="Отчислить"/);
    assert.equal((student.match(/<svg/g) || []).length, 3);
    const group = renderRowActions([view, { label: 'Изменить', icon: 'edit' }, { label: 'Удалить', icon: 'delete' }], { variant: 'icons' });
    assert.match(group, /aria-label="Просмотр".*popover>.*Изменить<\/button><\/div><button[^>]*aria-label="Удалить"/);
    assert.equal((group.match(/<svg/g) || []).length, 3);
    const menu = renderRowActions([{ label: 'Экспорт' }], { variant: 'icons' });
    assert.match(menu, /popovertarget=.*popover>.*Экспорт<\/button>/);
    assert.doesNotMatch(menu, /fs-row-actions__icon/);
    assert.equal(renderRowActions([false], { variant: 'icons' }), '');
});

test('команда закрывшегося меню привязывает подтверждение к видимой кнопке', () => {
    const trigger = {};
    const command = { closest: selector => selector === '.fs-row-menu' ? { previousElementSibling: trigger } : null };
    assert.equal(rowActionAnchor(command), trigger);
    const direct = { closest: () => null };
    assert.equal(rowActionAnchor(direct), direct);
});

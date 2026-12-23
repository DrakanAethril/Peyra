#!/usr/bin/env node
/*
 * node tests/browser/take-away.mjs <directory>
 *
 * Opens the archives TakeAwayPageTest left (`var/browser/take-away`) as a person does, from the disk, in a Chrome
 * without a network: the balance is Peyra's, a query runs, a label holding HTML is shown as it was typed, a closed
 * module has no screen, index.html alone says to extract the archive, and nothing asks for anything but the disk.
 */
import assert from 'node:assert/strict';
import { cpSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import { offlineChrome } from './offline-chrome.mjs';

const directory = resolve(process.argv[2] ?? 'var/browser/take-away');
const expected = JSON.parse(readFileSync(join(directory, 'expected.json'), 'utf8'));
const alone = mkdtempSync(join(tmpdir(), 'peyra-alone-'));
const page = await offlineChrome();
const is = (name) => `document.documentElement.classList.contains('${name}')`;
const texts = (selector) => page.evaluate(`[...document.querySelectorAll(${JSON.stringify(selector)})].map((node) => node.textContent)`);
const cents = (shown) => Number(shown.replace(/[^\d]/g, ''));

async function show(route, title) {
    await page.evaluate(`location.hash = ${JSON.stringify(route)}`);
    await page.until(`document.querySelector('h1.px-pagehead__title')?.textContent.startsWith(${JSON.stringify(title)})`);
}

try {
    await page.open(pathToFileURL(join(directory, 'whole/index.html')).href);
    await page.until(is('is-ready'));

    await show('#/balance', 'Balance générale 2026');
    const balance = await page.evaluate('[...document.querySelectorAll("tr[data-account]")].map((row) => [row.dataset.account, row.cells[2].textContent, row.cells[3].textContent])');
    assert.deepEqual(balance.map(([account, debit, credit]) => [account, cents(debit), cents(credit)]), expected.balance);

    await show('#/journaux', 'Journaux 2026');
    assert.equal((await texts('.px-table__entryhead')).length, expected.entries);
    assert.ok((await texts('main td')).includes(expected.label), 'The label is shown as it was typed.');
    assert.equal(await page.evaluate('document.querySelectorAll("main img").length'), 0);

    await show('#/sql', 'Requêteur SQL');
    assert.ok((await texts('.px-linklist button')).includes(expected.title));
    await page.evaluate(`[...document.querySelectorAll('.px-linklist button')].find((button) => button.textContent === ${JSON.stringify(expected.title)}).click()`);
    await page.send('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13, modifiers: 2 });
    await page.until('document.querySelector(".px-table--raw")');
    assert.deepEqual((await page.evaluate('[...document.querySelectorAll(".px-table--raw tbody tr")].map((row) => [...row.cells].map((cell) => cell.textContent))')).map(([account, debit]) => [account, cents(debit)]), expected.balance.map(([account, debit]) => [account, debit]));

    // A query that never ends is stopped, the page answers meanwhile, and the next query runs. A long one stays in its card.
    const ask = async (sql) => {
        await page.evaluate(`(() => { const input = document.getElementById('sql'); input.value = ${JSON.stringify(sql)}; input.dispatchEvent(new Event('input')); input.focus(); })()`);
        await page.send('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13, modifiers: 2 });
    };
    await ask('WITH RECURSIVE c(x) AS (SELECT 1 UNION ALL SELECT x + 1 FROM c) SELECT count(*) FROM c');
    await page.until('/Requête en cours/.test(document.querySelector("main").textContent)');
    await show('#/tiers', 'Tiers');
    await show('#/sql', 'Requêteur SQL');
    await page.until('/arrêtée au bout de 10 secondes/.test(document.querySelector("[role=alert]")?.textContent)');
    await ask(`SELECT ${Array.from({ length: 60 }, (_, i) => `${i} AS une_colonne_${i}`).join(', ')}`);
    await page.until('document.querySelector(".px-table--raw")');
    assert.equal(await page.evaluate('[...document.querySelectorAll(".px-split--side > .px-stack:first-child, .px-split--side > .px-stack:first-child .px-card")].some((node) => node.scrollWidth > node.clientWidth + 1 || node.getBoundingClientRect().width > 251)'), false);
    await ask('SELECT nulle_part FROM compte');
    await page.until('/nulle_part/.test(document.querySelector("[role=alert]")?.textContent)');

    for (const [route, title] of [['#/compte?n=411000', '411000'], ['#/tiers', 'Tiers'], ['#/echeances?type=client', 'Échéances des clients'], ['#/pieces', 'Pièces'], ['#/etats', 'États et fichiers'], ['#/recherche?q=acompte', 'Recherche']]) {
        await show(route, title);
    }
    assert.match((await texts('main td')).join(' '), /Acompte/);

    await page.open(pathToFileURL(join(directory, 'payroll/index.html')).href);
    await page.until(is('is-ready'));
    assert.deepEqual((await texts('#nav a')).filter((name) => /Balance|Journaux|Grand livre/.test(name)), []);
    await show('#/tiers', 'Tiers');
    await show('#/recherche?q=scierie', 'Recherche');
    assert.match((await texts('main td')).join(' '), /Scierie du Haut-Forez/);
    assert.deepEqual(page.errors, []);

    cpSync(join(directory, 'whole/index.html'), join(alone, 'index.html'));
    await page.open(pathToFileURL(join(alone, 'index.html')).href);
    await page.until(is('is-incomplete'));
    assert.match(await page.evaluate('document.body.innerText'), /^Décompressez d’abord l’archive/);

    assert.deepEqual(page.requests.filter((url) => !/^(file|data|blob):/.test(url)), []);
    console.log(`The archive opens without a server: ${expected.balance.length} accounts, ${page.requests.length} files read on the disk, no request.`);
} finally {
    await page.close();
    rmSync(alone, { recursive: true, force: true });
}

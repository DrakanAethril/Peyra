import { MAX_ROWS, columnKinds, csv, explain, refusal, shownNumber, slug, text, tokens } from '../sql_lab/text.js';

/*
 * The page of an archive « Emporter le dossier » (lot 6, step 6.4b): opened from the disk (file://), without a
 * server nor a network. TakeAwayPage puts this file and sql_lab/text.js together as one classic script, the
 * browser refusing ES modules there. The archive's manifest, sql.js, its WebAssembly and the base arrive as data scripts
 * (`window.peyra`), one after the other, while the shell already answers.
 *
 * - Every figure is read in the archive's base, by SQL, in whole cents; the manifest gives the exercises, the pièces and the
 *   files. Nothing is known here that they do not hold. A table may be absent: its screens are not drawn, and nothing says so.
 * - **A text of the dossier is only ever inserted as a text**: el() makes nodes, no HTML is ever parsed (TakeAwayPageTest
 *   refuses innerHTML and its like). Labels, names and queries are written by students.
 * - No request: the page's policy (index.html) forbids them all. What is typed stays in this window, nothing is stored.
 * - A screen is an address after the « # » - `#/compte?n=401000&ex=2026` -, so that the browser's back button works.
 */
const PER_PAGE = 100;
const ENTRIES_PER_PAGE = 40;
const FOUND = 25;
const MONTHS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
const KINDS = { client: ['Client', 'Clients'], fournisseur: ['Fournisseur', 'Fournisseurs'], salarie: ['Salarié', 'Salariés'], autre: ['Autre tiers', 'Autres tiers'] };
const JOURNALS = { achats: 'Achats', ventes: 'Ventes', banque: 'Banque', caisse: 'Caisse', operations_diverses: 'Opérations diverses', a_nouveaux: 'À-nouveaux' };
const METHODS = { virement: 'Virement', cheque: 'Chèque', carte: 'Carte', prelevement: 'Prélèvement', especes: 'Espèces', effet: 'Effet de commerce' };
const FILES = { etat: 'États', fec: 'FEC', bulletin: 'Bulletins', facture: 'Factures', piece: 'Pièces', requete: 'Requêtes', piste: 'Piste d’audit', base: 'Base de données' };
const COLOURS = { keyword: 'b', string: 'u', comment: 'i' };

let manifest = null;
let db = null;
let schema = [];
let index = null;
/** The Requêteur's state, kept from one screen to the next in this window only. */
const lab = { sql: '', name: 'requete', last: null, error: null, history: [], running: false, show: () => {} };
/** How long a query may run before it is stopped. */
const QUERY_SECONDS = 10;

// ---------------------------------------------------------------- Nodes

function el(name, attributes = {}, ...children) {
    const node = document.createElement(name);
    for (const [key, value] of Object.entries(attributes)) {
        if (value === null || value === undefined || value === false) {
            continue;
        }
        if (key.startsWith('on')) {
            node.addEventListener(key.slice(2), value);
        } else {
            node.setAttribute(key, value === true ? '' : value);
        }
    }
    node.append(...children.flat(Infinity).filter((child) => child !== null && child !== undefined && child !== false));

    return node;
}

function icon(name) {
    return document.getElementById(`icon-${name}`).content.firstElementChild.cloneNode(true);
}

const td = (kind, ...children) => el('td', { class: kind }, ...children);
const th = (label, right = false) => el('th', { scope: 'col', class: right ? 'px-u-right' : null }, label);
const num = (...children) => td('px-u-num', ...children);
const code = (...children) => td('px-u-code', ...children);
const label = (value) => el('td', { class: 'px-u-truncate px-u-fill', title: value ?? '' }, value ?? '');
const short = (value) => el('td', { class: 'px-u-truncate px-u-truncate-short', title: value ?? '' }, value ?? '');
const badge = (tone, value) => el('span', { class: `px-badge px-badge--${tone}` }, value);

function address(route, parameters = {}) {
    const query = new URLSearchParams(Object.entries(parameters).filter(([, value]) => value !== null && value !== undefined && value !== ''));

    return `#/${route}${query.size > 0 ? `?${query}` : ''}`;
}

const link = (route, parameters, ...children) => el('a', { class: 'px-link', href: address(route, parameters) }, ...children);

/** A file of the archive, opened by the browser beside this page. */
function fileLink(path, ...children) {
    return el('a', { class: 'px-link', href: path.split('/').map(encodeURIComponent).join('/'), target: '_blank', rel: 'noopener' }, ...children);
}

function card({ title = null, meta = null, actions = null, flush = true, foot = null }, ...children) {
    return el('section', { class: `px-card${flush ? ' px-card--flush' : ''}` },
        title && el('header', { class: 'px-card__head' }, el('h2', {}, title), meta && el('small', {}, meta), actions && el('div', { class: 'px-card__actions' }, actions)),
        el('div', { class: 'px-card__body' }, ...children),
        foot && el('footer', { class: 'px-card__foot' }, foot));
}

function table(caption, head, bodies, foot = null, attributes = {}) {
    return el('div', { class: 'px-table-wrap' }, el('table', { class: 'px-table', ...attributes },
        el('caption', { class: 'px-u-sr-only' }, caption),
        el('thead', {}, el('tr', {}, head)),
        bodies.map((rows) => el('tbody', {}, rows)),
        foot && el('tfoot', {}, foot)));
}

function empty(title, sentence) {
    return el('div', { class: 'px-empty' }, icon('search'), el('p', { class: 'px-empty__title' }, title), el('p', { class: 'px-empty__text' }, sentence));
}

/** A filter that changes one parameter of the address, back to the first page. */
function choice(id, name, options, current) {
    const select = el('select', { id: `f-${id}`, class: 'px-select px-select--sm', onchange: () => go({ [id]: select.value }) },
        options.map(([value, shown]) => el('option', { value }, shown)));
    select.value = current;

    return el('label', { class: 'px-filters__field' }, name, select);
}

function chips(id, options, current) {
    return options.map(([value, shown]) => el('a', { id: `f-${id}-${value}`, class: 'px-filters__chip', href: address(route().name, { ...route().parameters, [id]: value, page: null }), 'aria-current': value === current ? 'true' : null }, shown));
}

function finder(placeholder) {
    let wait = null;
    const input = el('input', { id: 'f-q', type: 'search', class: 'px-input px-input--sm', placeholder, 'aria-label': placeholder, value: route().parameters.q ?? '', autocomplete: 'off', spellcheck: 'false', oninput: () => {
        clearTimeout(wait);
        wait = setTimeout(() => go({ q: input.value }), 200);
    } });

    return el('div', { class: 'px-inputicon px-filters__search' }, icon('search'), input);
}

const filters = (...children) => el('div', { class: 'px-filters', role: 'search' }, ...children);

function pager(total, perPage, page) {
    const last = Math.ceil(total / perPage);
    if (last < 2) {
        return null;
    }
    const to = (target, name, shown, attributes = {}) => (target < 1 || target > last
        ? el('span', { class: 'px-pager__page', 'aria-disabled': 'true' }, shown, el('span', { class: 'px-u-sr-only' }, name))
        : el('a', { class: 'px-pager__page', href: address(route().name, { ...route().parameters, page: target }), 'aria-label': name, ...attributes }, shown));
    const shown = [...new Set([1, page - 1, page, page + 1, last])].filter((n) => n >= 1 && n <= last);

    return el('nav', { class: 'px-pager', 'aria-label': 'Pagination' },
        el('span', {}, `${count((page - 1) * perPage + 1)} à ${count(Math.min(page * perPage, total))} sur ${count(total)}`),
        el('span', { class: 'px-pager__pages' },
            to(page - 1, 'Page précédente', icon('chevron-left'), { id: 'f-before' }),
            shown.map((n, i) => [i > 0 && n > shown[i - 1] + 1 && el('span', { class: 'px-pager__gap', 'aria-hidden': 'true' }, '…'), to(n, `Page ${n}`, String(n), n === page ? { 'aria-current': 'page' } : {})]),
            to(page + 1, 'Page suivante', icon('chevron-right'), { id: 'f-after' })));
}

function pageOf(total, perPage) {
    return Math.min(Math.max(1, Number.parseInt(route().parameters.page ?? '1', 10) || 1), Math.max(1, Math.ceil(total / perPage)));
}

function facts(...pairs) {
    return el('dl', { class: 'px-facts' }, pairs.filter(([, value]) => value !== null && value !== undefined && value !== '' && value !== false)
        .map(([name, value]) => [el('dt', {}, name), el('dd', {}, value)]));
}

// ---------------------------------------------------------------- Figures and dates, as Peyra writes them (FrenchFormat)

const grouped = (whole) => String(whole).replace(/\B(?=(\d{3})+(?!\d))/g, '\u202F');
const count = grouped;
const plural = (n, one, many = `${one}s`) => `${count(n)} ${n > 1 ? many : one}`;

/** Whole cents: « 1 234,50 », « − 12,00 ». */
function amount(cents) {
    const size = Math.abs(cents);

    return `${cents < 0 ? '\u2212\u00A0' : ''}${grouped(Math.floor(size / 100))},${String(size % 100).padStart(2, '0')}`;
}

const cellAmount = (cents) => (cents === 0 ? '' : amount(cents));
const balance = (cents) => (cents === 0 ? amount(0) : `${amount(Math.abs(cents))}\u00A0${cents > 0 ? 'D' : 'C'}`);
const day = (iso) => (iso ? iso.split('-').reverse().join('/') : '');
const month = (value) => `${MONTHS[Number(value.slice(5, 7)) - 1]} ${value.slice(0, 4)}`;
const instant = (iso) => `${day(iso.slice(0, 10))} à ${iso.slice(11, 16)}`;
const weight = (bytes) => (bytes < 1048576 ? `${count(Math.max(1, Math.round(bytes / 1024)))} Ko` : `${amount(Math.round(bytes / 10485.76)).slice(0, -1)} Mo`);
const cents = (column) => `CAST(ROUND(${column} * 100) AS INTEGER)`;
/** The days from one date to another, both « AAAA-MM-JJ ». */
const daysBetween = (from, to) => Math.round((Date.parse(to) - Date.parse(from)) / 86400000);

// ---------------------------------------------------------------- Reading the base

function rows(sql, parameters = []) {
    const statement = db.prepare(sql);
    const found = [];
    try {
        statement.bind(parameters);
        while (statement.step()) {
            found.push(statement.getAsObject());
        }
    } finally {
        statement.free();
    }

    return found;
}

const has = (...tables) => tables.every((name) => schema.some((item) => item.name === name));

function exercise() {
    const list = manifest.exercices;
    const at = manifest.date_du_dossier;

    return list.find((item) => item.code === route().parameters.ex) ?? list.find((item) => item.debut <= at && item.fin >= at) ?? list[0] ?? { code: '', debut: '0000-01-01', fin: '9999-12-31' };
}

const exerciseChoice = () => choice('ex', 'Exercice', manifest.exercices.map((item) => [item.code, item.code]), exercise().code);
const onlyValidated = () => route().parameters.etat === 'validees';
const scope = () => (onlyValidated() ? ' AND e.etat = \'validee\'' : '');
const scopeChips = () => [el('span', { class: 'px-filters__sep', 'aria-hidden': 'true' }), chips('etat', [['', 'Brouillard inclus'], ['validees', 'Écritures validées']], onlyValidated() ? 'validees' : '')];

/**
 * The day a third party's open lines are read from: the exercise of the dossier's date, or the first of those still
 * open just before it (LedgerReader::openItemsStart()).
 */
function openItemsStart() {
    const at = manifest.date_du_dossier;
    let start = null;
    for (const item of [...manifest.exercices].sort((a, b) => (a.debut < b.debut ? 1 : -1))) {
        if (start === null) {
            if (item.debut <= at && item.fin >= at) {
                start = item.debut;
                if (item.clos) {
                    break;
                }
            }
        } else if (item.clos || daysBetween(item.fin, start) !== 1) {
            break;
        } else {
            start = item.debut;
        }
    }

    return start ?? '0000-01-01';
}

/** Every line naming a third party up to the dossier's date, by third party. */
function thirdPartyLines() {
    const by = new Map();
    for (const line of rows(`SELECT l.id, l.tiers_id, l.compte, l.libelle, l.echeance, l.lettrage, ${cents('l.debit')} AS d, ${cents('l.credit')} AS c, e.id AS ecriture, e.date, e.journal, e.numero, e.piece, e.etat, e.libelle AS objet
        FROM ligne_ecriture l JOIN ecriture e ON e.id = l.ecriture_id WHERE l.tiers_id IS NOT NULL AND e.date BETWEEN ? AND ? ORDER BY e.date, e.id, l.id`, [openItemsStart(), manifest.date_du_dossier])) {
        if (!by.has(line.tiers_id)) {
            by.set(line.tiers_id, []);
        }
        by.get(line.tiers_id).push(line);
    }

    return by;
}

/** What a third party's balance is made of: its newest lines on the balance's side, the last in part (AgedBalance::openParts()). */
function openParts(lines) {
    const total = lines.reduce((sum, line) => sum + line.d - line.c, 0);
    let left = Math.abs(total);
    const parts = [];
    for (let i = lines.length - 1; i >= 0 && left > 0; i -= 1) {
        const value = lines[i].d - lines[i].c;
        if (value !== 0 && value > 0 === total > 0) {
            const part = Math.min(Math.abs(value), left);
            const due = lines[i].echeance ?? lines[i].date;
            parts.push({ line: lines[i], open: total > 0 ? part : -part, value, due, late: Math.max(0, daysBetween(due, manifest.date_du_dossier)) });
            left -= part;
        }
    }

    return parts;
}

/** The échéancier of the customers or of the suppliers: what is owed counts positive on its usual side. */
function schedule(kind) {
    const sign = kind === 'client' ? 1 : -1;
    const lines = thirdPartyLines();

    return rows('SELECT id, code, nom FROM tiers WHERE type = ?', [kind])
        .flatMap((party) => openParts(lines.get(party.id) ?? []).map((part) => ({ ...part, party, open: sign * part.open, value: sign * part.value })))
        .sort((a, b) => (a.due === b.due ? (a.party.code === b.party.code ? a.line.id - b.line.id : (a.party.code < b.party.code ? -1 : 1)) : (a.due < b.due ? -1 : 1)));
}

const sum = (list, read) => list.reduce((total, item) => total + read(item), 0);
const entryLink = (id, numero) => link('ecriture', { id }, numero ?? 'Brouillard');
const piecesOf = (id) => manifest.pieces.filter((piece) => piece.ecriture_id === id);
const fileOfInvoice = (numero) => manifest.fichiers.find((file) => file.type === 'facture' && file.libelle.endsWith(` ${numero}`));

// ---------------------------------------------------------------- Screens

function home() {
    const current = exercise();
    const total = (item) => rows(`SELECT COUNT(DISTINCT e.id) AS n, COUNT(DISTINCT CASE WHEN e.etat = 'brouillard' THEN e.id END) AS drafts, COALESCE(SUM(${cents('l.debit')}), 0) AS d, COALESCE(SUM(${cents('l.credit')}), 0) AS c
        FROM ecriture e LEFT JOIN ligne_ecriture l ON l.ecriture_id = e.id WHERE e.date BETWEEN ? AND ?`, [item.debut, item.fin])[0];
    const kpi = (name, value, note, route, parameters) => el('a', { class: 'px-kpi', href: address(route, parameters) }, el('span', { class: 'px-kpi__label' }, name), el('b', { class: 'px-kpi__value' }, value), el('small', { class: 'px-kpi__note' }, note));
    const parts = [];
    if (has('ecriture', 'ligne_ecriture')) {
        const totals = total(current);
        const owed = ['client', 'fournisseur'].map((kind) => schedule(kind));
        const late = (items) => `dont ${amount(sum(items.filter((item) => item.late > 0), (item) => item.open))} échu`;
        parts.push(el('div', { class: 'px-kpis' },
            kpi(`Total des débits ${current.code}`, amount(totals.d), 'brouillard inclus', 'balance', {}),
            kpi(`Total des crédits ${current.code}`, amount(totals.c), totals.d === totals.c ? 'égal au total des débits' : `écart de ${amount(Math.abs(totals.d - totals.c))}`, 'balance', {}),
            kpi('Dû par les clients', amount(sum(owed[0], (item) => item.open)), late(owed[0]), 'echeances', { type: 'client' }),
            kpi('Dû aux fournisseurs', amount(sum(owed[1], (item) => item.open)), late(owed[1]), 'echeances', { type: 'fournisseur' })));
    }
    parts.push(card({ title: 'Le dossier', flush: false }, facts(
        ['Société', manifest.societe],
        ['Date du dossier', day(manifest.date_du_dossier)],
        ['Données lues le', instant(manifest.lu_le)],
        ['Archive préparée pour', manifest.prepare_pour],
    )));
    if (manifest.exercices.length > 0) {
        const books = has('ecriture', 'ligne_ecriture');
        const fec = manifest.exercices.some((item) => item.fec);
        parts.push(card({ title: 'Exercices' }, table('Exercices du dossier', [th('Exercice'), th('Du'), th('Au'), books && [th('Écritures', true), th('Débit', true), th('Crédit', true)], fec && th('FEC'), el('th', { class: 'px-u-fill' }, el('span', { class: 'px-u-sr-only' }, 'États'))], [manifest.exercices.map((item) => {
            const totals = books ? total(item) : null;

            return el('tr', {}, el('th', { scope: 'row' }, item.code), code(day(item.debut)), code(day(item.fin)),
                books && [num(count(totals.n)), num(amount(totals.d)), num(amount(totals.c))],
                fec && td('px-u-nowrap', item.fec && fileLink(item.fec, 'Ouvrir')),
                td('px-u-nowrap', books && link('balance', { ex: item.code }, 'Balance')));
        })])));
    }
    const notes = [...manifest.absents, ...manifest.manquants.map((line) => `${line} : n’a pas pu être produit.`)];
    if (notes.length > 0) {
        parts.push(card({ title: 'États que l’archive n’a pas', flush: false }, el('ul', { class: 'px-namelist' }, notes.map((line) => el('li', {}, line)))));
    }

    return { title: manifest.societe, parts };
}

function trialBalance() {
    const current = exercise();
    const lines = rows(`SELECT l.compte, c.intitule, c.classe, SUM(${cents('l.debit')}) AS d, SUM(${cents('l.credit')}) AS c
        FROM ligne_ecriture l JOIN ecriture e ON e.id = l.ecriture_id JOIN compte c ON c.numero = l.compte
        WHERE e.date BETWEEN ? AND ?${scope()} GROUP BY l.compte ORDER BY l.compte`, [current.debut, current.fin]);
    const figures = (list) => [sum(list, (line) => line.d), sum(list, (line) => line.c), sum(list, (line) => Math.max(0, line.d - line.c)), sum(list, (line) => Math.max(0, line.c - line.d))].map((value) => num(amount(value)));
    const groups = [...new Set(lines.map((line) => line.classe))].map((digit) => [digit, lines.filter((line) => line.classe === digit)]);
    const all = figures(lines);

    return {
        title: `Balance générale ${current.code}`,
        parts: [card({}, filters(exerciseChoice(), scopeChips()), lines.length === 0
            ? empty('Aucun compte mouvementé', `Aucun compte n’a de mouvement du ${day(current.debut)} au ${day(current.fin)}.`)
            : table(`Balance générale du ${day(current.debut)} au ${day(current.fin)}`, [th('Compte'), th('Intitulé'), th('Mvts débit', true), th('Mvts crédit', true), th('Solde débiteur', true), th('Solde créditeur', true)],
                groups.map(([digit, list]) => [
                    el('tr', { class: 'px-table__section' }, el('th', { colspan: 6, scope: 'rowgroup' }, `Classe ${digit}`)),
                    list.map((line) => el('tr', { 'data-account': line.compte }, code(link('compte', { n: line.compte, ex: current.code, etat: route().parameters.etat }, line.compte)), label(line.intitule), figures([line]))),
                    el('tr', { class: 'px-table__subtotal' }, el('th', { scope: 'row', colspan: 2 }, `Total classe ${digit}`), figures(list)),
                ]),
                el('tr', { class: 'px-table__total' }, el('th', { scope: 'row', colspan: 2 }, `Total général · ${plural(lines.length, 'compte')}`), all)))],
        status: [`Du ${day(current.debut)} au ${day(current.fin)}`, plural(lines.length, 'compte')],
    };
}

/** The lines of an account or of a third party, each with the balance after it, one page at a time. */
function movements(caption, lines, extra) {
    let running = 0;
    lines.forEach((line) => {
        running += line.d - line.c;
        line.after = running;
    });
    const page = pageOf(lines.length, PER_PAGE);
    const start = (page - 1) * PER_PAGE;
    const lead = extra ? 8 : 7;

    return [table(caption, [th('Date'), th('Journal'), th('Pièce'), th('Numéro'), extra && th(extra[0]), th('Libellé'), th('Échéance'), el('th', { scope: 'col', title: 'Lettrage' }, 'Let.'), th('Débit', true), th('Crédit', true), th('Solde', true)], [[
        start > 0 && el('tr', { class: 'is-dim' }, el('td', { colspan: lead }, 'Report de la page précédente'), td(null), td(null), num(balance(lines[start - 1].after))),
        lines.slice(start, start + PER_PAGE).map((line) => el('tr', { class: line.etat === 'brouillard' ? 'is-todo' : null },
            code(day(line.date)), code(line.journal), code(line.piece ?? ''), td(line.numero ? 'px-u-code' : null, entryLink(line.ecriture, line.numero)), extra && extra[1](line),
            label(line.libelle || line.objet), code(day(line.echeance)), code(line.lettrage ?? ''), num(cellAmount(line.d)), num(cellAmount(line.c)), num(balance(line.after)))),
    ]], el('tr', { class: 'px-table__total' }, el('th', { scope: 'row', colspan: lead }, `Total · ${plural(lines.length, 'mouvement')}`), num(amount(sum(lines, (line) => line.d))), num(amount(sum(lines, (line) => line.c))), num(balance(running)))),
    pager(lines.length, PER_PAGE, page)];
}

function ledger() {
    const current = exercise();
    const moved = rows(`SELECT DISTINCT c.numero, c.intitule FROM ligne_ecriture l JOIN ecriture e ON e.id = l.ecriture_id JOIN compte c ON c.numero = l.compte WHERE e.date BETWEEN ? AND ? ORDER BY c.numero`, [current.debut, current.fin]);
    const asked = route().parameters.n ?? moved[0]?.numero ?? '';
    const account = rows('SELECT numero, intitule, collectif FROM compte WHERE numero = ?', [asked])[0];
    const options = moved.map((item) => [item.numero, `${item.numero} · ${item.intitule}`]);
    if (account && !moved.some((item) => item.numero === account.numero)) {
        options.unshift([account.numero, `${account.numero} · ${account.intitule}`]);
    }
    const bar = filters(exerciseChoice(), choice('n', 'Compte', options, asked), scopeChips());
    if (!account) {
        return { title: 'Grand livre', parts: [card({}, bar, empty('Aucun compte', asked === '' ? 'Aucun compte n’est mouvementé dans cet exercice.' : `Le plan de comptes du dossier n’a pas de compte ${asked}.`))] };
    }
    const lines = rows(`SELECT l.libelle, l.echeance, l.lettrage, ${cents('l.debit')} AS d, ${cents('l.credit')} AS c, t.id AS tiers, t.code AS code_tiers, t.nom, e.id AS ecriture, e.date, e.journal, e.numero, e.piece, e.etat, e.libelle AS objet
        FROM ligne_ecriture l JOIN ecriture e ON e.id = l.ecriture_id LEFT JOIN tiers t ON t.id = l.tiers_id
        WHERE l.compte = ? AND e.date BETWEEN ? AND ?${scope()} ORDER BY e.date, e.id, l.id`, [account.numero, current.debut, current.fin]);
    const party = account.collectif ? ['Tiers', (line) => el('td', { class: 'px-u-code', title: line.nom ?? '' }, line.tiers && link('fiche', { id: line.tiers }, line.code_tiers))] : null;

    return {
        title: `${account.numero} · ${account.intitule}`,
        trail: [['Grand livre', 'compte', { ex: current.code }]],
        parts: [card({}, bar, lines.length === 0
            ? empty('Aucun mouvement', `Le compte ${account.numero} n’a aucun mouvement du ${day(current.debut)} au ${day(current.fin)}.`)
            : movements(`Mouvements du compte ${account.numero}`, lines, party))],
        status: [`Solde au ${day(current.fin)} · ${balance(sum(lines, (line) => line.d - line.c))}`, plural(lines.length, 'mouvement')],
    };
}

function journals() {
    const current = exercise();
    const { journal = '', mois = '' } = route().parameters;
    const list = rows('SELECT code, intitule, type FROM journal ORDER BY code');
    const months = rows('SELECT DISTINCT substr(date, 1, 7) AS mois FROM ecriture WHERE date BETWEEN ? AND ? ORDER BY 1', [current.debut, current.fin]).map((item) => item.mois);
    const where = `e.date BETWEEN ? AND ?${scope()}${journal === '' ? '' : ' AND e.journal = ?'}${mois === '' ? '' : ' AND substr(e.date, 1, 7) = ?'}`;
    const bound = [current.debut, current.fin, ...(journal === '' ? [] : [journal]), ...(mois === '' ? [] : [mois])];
    const totals = rows(`SELECT COUNT(DISTINCT e.id) AS n, COALESCE(SUM(${cents('l.debit')}), 0) AS d, COALESCE(SUM(${cents('l.credit')}), 0) AS c FROM ecriture e LEFT JOIN ligne_ecriture l ON l.ecriture_id = e.id WHERE ${where}`, bound)[0];
    const page = pageOf(totals.n, ENTRIES_PER_PAGE);
    const entries = rows(`SELECT e.id, e.journal, e.numero, e.date, e.piece, e.libelle, e.etat FROM ecriture e WHERE ${where} ORDER BY e.date, e.id LIMIT ${ENTRIES_PER_PAGE} OFFSET ${(page - 1) * ENTRIES_PER_PAGE}`, bound);
    const lines = new Map(entries.map((entry) => [entry.id, []]));
    if (entries.length > 0) {
        rows(`SELECT l.ecriture_id, l.compte, l.libelle, ${cents('l.debit')} AS d, ${cents('l.credit')} AS c, t.id AS tiers, t.code FROM ligne_ecriture l LEFT JOIN tiers t ON t.id = l.tiers_id WHERE l.ecriture_id IN (${entries.map(() => '?').join(', ')}) ORDER BY l.id`, entries.map((entry) => entry.id))
            .forEach((line) => lines.get(line.ecriture_id).push(line));
    }

    return {
        title: `Journaux ${current.code}`,
        parts: [card({}, filters(exerciseChoice(),
            choice('journal', 'Journal', [['', 'Tous'], ...list.map((item) => [item.code, `${item.code} · ${item.intitule}`])], journal),
            choice('mois', 'Mois', [['', 'Tous'], ...months.map((value) => [value, month(value)])], mois), scopeChips()),
        entries.length === 0 ? empty('Aucune écriture', 'Aucune écriture ne correspond à ce choix.') : [
            table('Écritures', [th('Date'), th('Journal'), th('Numéro'), th('Pièce'), th('Compte'), th('Tiers'), th('Libellé'), th('Débit', true), th('Crédit', true)],
                [entries.flatMap((entry) => lines.get(entry.id).map((line, i) => el('tr', { class: [i === 0 && 'px-table__entryhead', entry.etat === 'brouillard' && 'is-todo'].filter(Boolean).join(' ') || null },
                    code(i === 0 ? day(entry.date) : ''), code(i === 0 ? entry.journal : ''), code(i === 0 && entryLink(entry.id, entry.numero)), code(i === 0 ? entry.piece ?? '' : ''),
                    code(link('compte', { n: line.compte, ex: current.code }, line.compte)), code(line.tiers && link('fiche', { id: line.tiers }, line.code)), label(line.libelle || entry.libelle), num(cellAmount(line.d)), num(cellAmount(line.c)))))],
                el('tr', { class: 'px-table__total' }, el('th', { scope: 'row', colspan: 7 }, `Total · ${plural(totals.n, 'écriture')}`), num(amount(totals.d)), num(amount(totals.c)))),
            pager(totals.n, ENTRIES_PER_PAGE, page),
        ])],
        status: [plural(totals.n, 'écriture'), journal === '' ? 'Tous les journaux' : (JOURNALS[list.find((item) => item.code === journal)?.type] ?? journal)],
    };
}

function entrySheet() {
    const id = Number(route().parameters.id);
    const entry = rows('SELECT e.*, j.intitule FROM ecriture e JOIN journal j ON j.code = e.journal WHERE e.id = ?', [id])[0];
    if (!entry) {
        return missing('Cette écriture n’est pas dans la base de l’archive.');
    }
    const lines = rows(`SELECT l.compte, c.intitule, l.libelle, l.echeance, l.lettrage, ${cents('l.debit')} AS d, ${cents('l.credit')} AS c, t.id AS tiers, t.code, t.nom FROM ligne_ecriture l JOIN compte c ON c.numero = l.compte LEFT JOIN tiers t ON t.id = l.tiers_id WHERE l.ecriture_id = ? ORDER BY l.id`, [id]);
    const other = (row) => (row ? entryLink(row.id, row.numero) : null);
    const ex = manifest.exercices.find((item) => item.debut <= entry.date && item.fin >= entry.date)?.code;
    const pieces = piecesOf(id);
    const invoices = has('facture') ? rows('SELECT numero, type FROM facture WHERE ecriture_id = ?', [id]) : [];
    const payments = has('reglement') ? rows(`SELECT sens, mode, reference, date, ${cents('montant')} AS m FROM reglement WHERE ecriture_id = ?`, [id]) : [];
    const documents = [
        ...pieces.map((piece) => [piece.nature, piece.numero ?? '', day(piece.date), piece.fichier]),
        ...invoices.map((invoice) => [{ avoir: 'Avoir', acompte: 'Facture d’acompte' }[invoice.type] ?? 'Facture', invoice.numero, day(entry.date), fileOfInvoice(invoice.numero)?.chemin ?? null]),
    ];

    return {
        title: entry.numero ?? 'Écriture au brouillard',
        badge: entry.etat === 'validee' ? badge('success', 'Validée') : badge('warning', 'Brouillard'),
        trail: [['Journaux', 'journaux', { ex, journal: entry.journal }]],
        parts: [
            card({ title: 'Écriture', flush: false }, facts(
                ['Date', day(entry.date)], ['Journal', `${entry.journal} · ${entry.intitule}`], ['Pièce', entry.piece], ['Libellé', entry.libelle],
                ['Contrepasse', other(rows('SELECT id, numero FROM ecriture WHERE id = ?', [entry.contrepassation_de])[0])],
                ['Contrepassée par', other(rows('SELECT id, numero FROM ecriture WHERE contrepassation_de = ?', [id])[0])],
                ...payments.map((payment) => ['Règlement', `${payment.sens === 'encaissement' ? 'Encaissement' : 'Décaissement'} du ${day(payment.date)} · ${METHODS[payment.mode] ?? payment.mode} · ${amount(payment.m)}${payment.reference ? ` · ${payment.reference}` : ''}`]),
            )),
            card({ title: 'Lignes', meta: String(lines.length) }, table('Lignes de l’écriture', [th('Compte'), th('Intitulé'), th('Tiers'), th('Libellé'), th('Échéance'), th('Let.'), th('Débit', true), th('Crédit', true)],
                [lines.map((line) => el('tr', {}, code(link('compte', { n: line.compte, ex }, line.compte)), short(line.intitule), el('td', { class: 'px-u-code', title: line.nom ?? '' }, line.tiers && link('fiche', { id: line.tiers }, line.code)), label(line.libelle || entry.libelle), code(day(line.echeance)), code(line.lettrage ?? ''), num(cellAmount(line.d)), num(cellAmount(line.c))))],
                el('tr', { class: 'px-table__total' }, el('th', { scope: 'row', colspan: 6 }, 'Total'), num(amount(sum(lines, (line) => line.d))), num(amount(sum(lines, (line) => line.c)))))),
            documents.length > 0 && card({ title: 'Pièces', meta: String(documents.length) }, table('Pièces de l’écriture', [th('Nature'), th('Numéro'), th('Date'), th('Fichier')],
                [documents.map(([nature, numero, date, path]) => el('tr', {}, td('px-u-nowrap', nature), code(numero), code(date), td('px-u-fill', path && fileLink(path, 'Ouvrir le fichier'))))])),
        ],
    };
}

const thirdPartyTabs = (current) => (has('ecriture', 'ligne_ecriture')
    ? el('nav', { class: 'px-tabs', 'aria-label': 'Tiers' }, [['tiers', {}, 'Liste des tiers'], ['echeances', { type: 'client' }, 'Échéances des clients'], ['echeances', { type: 'fournisseur' }, 'Échéances des fournisseurs']]
        .map(([name, parameters, shown], i) => el('a', { class: 'px-tabs__tab', href: address(name, parameters), 'aria-current': i === current ? 'page' : null }, shown)))
    : null);

function thirdParties() {
    const { type = '', q = '' } = route().parameters;
    const books = has('ecriture', 'ligne_ecriture');
    const all = rows('SELECT id, code, nom, type, code_auxiliaire, ville, mode_reglement FROM tiers ORDER BY code');
    const wanted = fold(q);
    const list = all.filter((party) => (type === '' || party.type === type) && fold(`${party.code} ${party.code_auxiliaire ?? ''} ${party.nom} ${party.ville ?? ''}`).includes(wanted));
    const lines = books ? thirdPartyLines() : new Map();
    const page = pageOf(list.length, PER_PAGE);

    return {
        title: 'Tiers',
        parts: [thirdPartyTabs(0), card({}, filters(chips('type', [['', 'Tous'], ...Object.entries(KINDS).filter(([kind]) => all.some((party) => party.type === kind)).map(([kind, names]) => [kind, names[1]])], type), finder('Code, nom ou ville')),
            list.length === 0 ? empty('Aucun tiers', 'Aucun tiers ne correspond à cette recherche.') : [
                table('Tiers du dossier', [th('Code'), th('Auxiliaire'), th('Nom'), th('Nature'), th('Ville'), th('Règlement'), books && [th('Solde', true), th('Échu', true)]], [list.slice((page - 1) * PER_PAGE, page * PER_PAGE).map((party) => {
                    const own = lines.get(party.id) ?? [];
                    const late = sum(openParts(own).filter((part) => part.late > 0), (part) => part.open);

                    return el('tr', {}, code(link('fiche', { id: party.id }, party.code)), code(party.code_auxiliaire ?? ''), label(party.nom), td('px-u-nowrap', KINDS[party.type]?.[0] ?? party.type), short(party.ville), td('px-u-nowrap', METHODS[party.mode_reglement] ?? ''),
                        books && [num(own.length > 0 && balance(sum(own, (line) => line.d - line.c))), num(late !== 0 && balance(late))]);
                })]),
                pager(list.length, PER_PAGE, page),
            ])],
        status: [plural(list.length, 'tiers', 'tiers'), books && `Soldes au ${day(manifest.date_du_dossier)}, brouillard inclus`],
    };
}

function dues() {
    const kind = route().parameters.type === 'fournisseur' ? 'fournisseur' : 'client';
    const items = schedule(kind);
    const bands = [['Non échu', 0, 0], ['1 à 30 jours', 1, 30], ['31 à 60 jours', 31, 60], ['61 à 90 jours', 61, 90], ['Plus de 90 jours', 91, Infinity]];
    const page = pageOf(items.length, PER_PAGE);

    return {
        title: `Échéances des ${kind}s`,
        parts: [thirdPartyTabs(kind === 'client' ? 1 : 2), items.length === 0 ? card({}, empty('Rien à échoir', `Aucun ${kind} n’a de solde au ${day(manifest.date_du_dossier)}.`)) : [
            card({ title: 'Par ancienneté', meta: `au ${day(manifest.date_du_dossier)}` }, table('Échéances par ancienneté', [...bands.map(([name]) => th(name, true)), th('Total', true)], [[el('tr', {}, bands.map(([, from, to]) => num(amount(sum(items.filter((item) => item.late >= from && item.late <= to), (item) => item.open)))), el('td', { class: 'px-u-num px-u-strong' }, amount(sum(items, (item) => item.open))))]])),
            card({ title: 'Échéances', meta: plural(items.length, 'ligne') }, table('Échéances', [th('Échéance'), th('Tiers'), th('Nom'), th('Écriture'), th('Pièce'), th('Libellé'), th('Montant', true), th('Reste dû', true), th('Retard', true)], [items.slice((page - 1) * PER_PAGE, page * PER_PAGE).map((item) => el('tr', {},
                code(day(item.due)), code(link('fiche', { id: item.party.id }, item.party.code)), short(item.party.nom), code(entryLink(item.line.ecriture, item.line.numero)), code(item.line.piece ?? ''), label(item.line.libelle || item.line.objet),
                num(amount(item.value)), num(amount(item.open)), num(item.late > 0 && plural(item.late, 'jour'))))],
            el('tr', { class: 'px-table__total' }, el('th', { scope: 'row', colspan: 7 }, 'Total dû'), num(amount(sum(items, (item) => item.open))), td(null))), pager(items.length, PER_PAGE, page)),
        ]],
        status: [`Au ${day(manifest.date_du_dossier)}, brouillard inclus`],
    };
}

function thirdPartySheet() {
    const party = rows('SELECT * FROM tiers WHERE id = ?', [Number(route().parameters.id)])[0];
    if (!party) {
        return missing('Ce tiers n’est pas dans la base de l’archive.');
    }
    const books = has('ecriture', 'ligne_ecriture');
    const lines = books ? thirdPartyLines().get(party.id) ?? [] : [];
    const parts = openParts(lines).reverse();
    const total = sum(lines, (line) => line.d - line.c);
    const pieces = manifest.pieces.filter((piece) => piece.tiers === party.code);

    return {
        title: `${party.code} · ${party.nom}`,
        trail: [['Tiers', 'tiers', {}]],
        parts: [
            card({ title: KINDS[party.type]?.[0] ?? 'Tiers', flush: false }, facts(['Compte', party.compte && (books ? link('compte', { n: party.compte }, party.compte) : party.compte)], ['Code auxiliaire', party.code_auxiliaire], ['SIREN', party.siren], ['Ville', party.ville], ['Mode de règlement', METHODS[party.mode_reglement]], [`Solde au ${day(manifest.date_du_dossier)}`, books && balance(total)])),
            parts.length > 0 && card({ title: 'Échéances en cours' }, table('Échéances en cours', [th('Échéance'), th('Écriture'), th('Pièce'), th('Libellé'), th('Reste dû', true), th('Retard', true)], [parts.map((part) => el('tr', {}, code(day(part.due)), code(entryLink(part.line.ecriture, part.line.numero)), code(part.line.piece ?? ''), label(part.line.libelle || part.line.objet), num(balance(part.open)), num(part.late > 0 && plural(part.late, 'jour'))))])),
            books && card({ title: 'Mouvements', meta: `du ${day(openItemsStart())} au ${day(manifest.date_du_dossier)}` }, lines.length === 0 ? empty('Aucun mouvement', 'Aucune ligne d’écriture ne porte ce tiers dans cette période.')
                : movements(`Mouvements de ${party.code}`, lines, ['Compte', (line) => code(link('compte', { n: line.compte }, line.compte))])),
            pieces.length > 0 && card({ title: 'Pièces', meta: String(pieces.length) }, pieceTable(pieces)),
        ],
        status: books ? [`Solde · ${balance(total)}`, plural(lines.length, 'mouvement')] : [],
    };
}

function pieceTable(pieces) {
    const parties = new Map(rows('SELECT id, code, nom FROM tiers').map((party) => [party.code, party]));
    const numbers = has('ecriture') ? new Map(rows('SELECT id, numero FROM ecriture').map((entry) => [entry.id, entry.numero])) : new Map();

    return table('Pièces reçues', [th('Date'), th('Nature'), th('Numéro'), th('Tiers'), th('Échéance'), th('Total TTC', true), th('État'), numbers.size > 0 && th('Écriture'), th('Fichier')], [pieces.map((piece) => {
        const party = parties.get(piece.tiers);

        return el('tr', {}, code(day(piece.date ?? piece.recue_le)), td('px-u-nowrap', piece.nature), code(piece.numero ?? ''), el('td', { class: 'px-u-truncate px-u-fill', title: party?.nom ?? '' }, party && link('fiche', { id: party.id }, party.nom)), code(day(piece.echeance)),
            num(piece.total_ttc !== null && amount(Math.round(Number(piece.total_ttc) * 100))), td('px-u-nowrap', piece.etat), numbers.size > 0 && code(numbers.has(piece.ecriture_id) && entryLink(piece.ecriture_id, numbers.get(piece.ecriture_id))),
            td('px-u-nowrap', piece.fichier ? fileLink(piece.fichier, 'Ouvrir') : el('span', { class: 'px-u-muted' }, 'Absent de l’archive')));
    })]);
}

function piecesList() {
    const wanted = fold(route().parameters.q ?? '');
    const names = new Map(rows('SELECT code, nom FROM tiers').map((party) => [party.code, party.nom]));
    const list = manifest.pieces.filter((piece) => fold(`${piece.numero ?? ''} ${piece.nature} ${piece.tiers ?? ''} ${names.get(piece.tiers) ?? ''} ${piece.total_ttc ?? ''}`).includes(wanted));
    const page = pageOf(list.length, PER_PAGE);

    return {
        title: 'Pièces',
        parts: [card({}, filters(finder('Numéro, nature ou tiers')), list.length === 0 ? empty('Aucune pièce', 'Aucune pièce ne correspond à cette recherche.') : [pieceTable(list.slice((page - 1) * PER_PAGE, page * PER_PAGE)), pager(list.length, PER_PAGE, page)])],
        status: [plural(list.length, 'pièce')],
    };
}

function states() {
    const kinds = Object.keys(FILES).filter((kind) => manifest.fichiers.some((file) => file.type === kind));
    const { type = kinds[0], q = '' } = route().parameters;
    const wanted = fold(q);
    const list = manifest.fichiers.filter((file) => (wanted === '' ? file.type === type : FILES[file.type]) && fold(`${file.libelle} ${file.chemin}`).includes(wanted));
    const page = pageOf(list.length, PER_PAGE);

    return {
        title: 'États et fichiers',
        parts: [card({}, filters(chips('type', kinds.map((kind) => [kind, FILES[kind]]), wanted === '' ? type : null), finder('Nom d’un fichier')), list.length === 0 ? empty('Aucun fichier', 'Aucun fichier ne correspond à cette recherche.') : [
            table('Fichiers de l’archive', [th('Document'), th('Dans l’archive'), th('Format'), th('Taille', true)], [list.slice((page - 1) * PER_PAGE, page * PER_PAGE).map((file) => el('tr', {},
                el('td', { class: 'px-u-truncate px-u-fill', title: file.libelle }, fileLink(file.chemin, file.libelle.replace(/ \((PDF|tableur)\)$/, ''))), code(file.chemin), td('px-u-nowrap', { pdf: 'PDF', xlsx: 'Tableur', txt: 'Texte', sql: 'SQL', sqlite: 'SQLite' }[file.chemin.split('.').pop()] ?? 'Image'), num(weight(file.taille))))]),
            pager(list.length, PER_PAGE, page),
        ])],
        status: [plural(list.length, 'fichier'), 'Un PDF s’ouvre dans un onglet ; un tableur, dans votre logiciel de calcul'],
    };
}

function missing(sentence) {
    return { title: 'Introuvable', parts: [card({}, empty('Rien à cette adresse', sentence))] };
}

// ---------------------------------------------------------------- Requêteur SQL

/** A base's tables as their own CREATE statement documents them: a comment per table and per column. */
function readSchema() {
    return rows('SELECT name, sql FROM sqlite_master WHERE type = \'table\' ORDER BY rowid').map(({ name, sql }) => {
        const [first, ...lines] = sql.split('\n');

        return {
            name,
            comment: first.split(' -- ')[1] ?? '',
            count: rows(`SELECT COUNT(*) AS n FROM "${name}"`)[0].n,
            columns: lines.filter((line) => line.startsWith('    ')).map((line) => {
                const [definition, comment = ''] = line.trim().split(' -- ');
                const [column, type = ''] = definition.replace(/,$/, '').split(' ');

                return { name: column, type, comment, key: definition.includes(' PRIMARY KEY'), target: / REFERENCES (\w+)/.exec(definition)?.[1] ?? null };
            }),
        };
    });
}

function sqlLab() {
    const view = el('pre', { class: 'px-code__view', 'aria-hidden': 'true' });
    const input = el('textarea', { id: 'sql', class: 'px-code__input', spellcheck: 'false', autocapitalize: 'off', autocomplete: 'off', 'aria-label': 'Requête SQL', placeholder: 'SELECT * FROM compte;' });
    const meta = el('span', { class: 'px-u-muted', role: 'status' }, 'Aucune requête exécutée');
    const result = el('div', {});
    const refused = el('div', {});
    const history = el('div', {});
    const save = el('button', { type: 'button', class: 'px-btn', disabled: true, onclick: () => download(csv(lab.last.columns, lab.last.rows), `${slug(lab.name)}.csv`) }, icon('sheet'), el('span', {}, 'Exporter en CSV'));
    const draw = () => view.replaceChildren(...input.value.split('\n').map((line, i) => el('span', { class: 'px-code__line', 'data-n': i + 1 }, line === '' ? ' ' : tokens(line).map(([kind, token]) => (kind === null ? token : el(COLOURS[kind], {}, token))))));
    const show = () => {
        refused.replaceChildren(...(lab.error ? [el('div', { class: 'px-alert px-alert--danger', role: 'alert' }, el('div', { class: 'px-alert__body' }, el('p', {}, lab.error[0]), lab.error[1] && el('p', { class: 'px-u-code px-u-muted' }, `Message de SQLite : ${lab.error[1]}`)))] : []));
        result.replaceChildren(...(lab.last ? [resultTable(lab.last)] : [!lab.running && el('p', { class: 'px-sql-note px-u-muted' }, 'Écrivez une requête, puis Ctrl Entrée.')].filter(Boolean)));
        save.disabled = lab.last === null;
        if (lab.running) {
            meta.textContent = 'Requête en cours…';
        } else if (lab.error) {
            meta.textContent = 'Erreur';
        } else if (lab.last) {
            meta.textContent = `${plural(lab.last.rows.length, 'ligne')}${lab.last.truncated ? ` (les ${count(MAX_ROWS)} premières)` : ''} · ${lab.last.ms} ms`;
        }
        history.replaceChildren(lab.history.length === 0 ? el('p', { class: 'px-sql-note px-u-muted' }, 'Les requêtes exécutées s’ajoutent ici, tant que cette page reste ouverte.')
            : el('ul', { class: 'px-linklist' }, lab.history.map((sql) => el('li', {}, el('button', { type: 'button', title: sql, onclick: () => take(sql, 'requete') }, sql.replace(/\s+/g, ' ').trim())))));
    };
    const run = () => {
        lab.sql = input.value;
        execute(input.value);
    };
    const take = (sql, name) => {
        input.value = sql;
        lab.name = name;
        draw();
        run();
        input.focus();
    };
    input.value = lab.sql;
    input.addEventListener('input', () => {
        lab.sql = input.value;
        draw();
    });
    input.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
            event.preventDefault();
            run();
        }
    });
    draw();
    lab.show = show;
    show();

    return {
        title: 'Requêteur SQL',
        badge: badge('info', 'Lecture seule'),
        actions: [save, el('button', { type: 'button', class: 'px-btn px-btn--primary', onclick: run }, icon('play'), el('span', {}, 'Exécuter'), el('kbd', { class: 'px-kbd' }, 'Ctrl Entrée'))],
        parts: [el('div', { class: 'px-split px-split--side' },
            el('div', { class: 'px-stack' },
                card({ title: 'Schéma des données', meta: plural(schema.length, 'table') }, el('div', { class: 'px-tree' }, schema.map((item) => el('details', {}, el('summary', { title: item.comment }, item.name, el('small', {}, plural(item.count, 'ligne'))), el('ul', {}, item.columns.map((column) => el('li', { title: column.comment }, column.key ? el('b', {}, column.name) : column.name, el('span', { class: 'px-tree__type' }, column.key ? 'clé' : (column.target ? `→ ${column.target}` : typeName(column.type)))))))))),
                manifest.requetes.length > 0 && card({ title: 'Requêtes enregistrées', meta: String(manifest.requetes.length) }, el('ul', { class: 'px-linklist' }, manifest.requetes.map((query) => el('li', {}, el('button', { type: 'button', title: query.titre, onclick: () => take(query.texte, query.titre) }, query.titre))))),
                card({ title: 'Historique', meta: 'de cette fenêtre' }, history)),
            el('div', { class: 'px-stack' },
                card({ title: 'Requête', meta: 'SQL · une instruction SELECT', flush: false }, el('div', { class: 'px-code px-code--editor' }, view, input), refused),
                card({ title: 'Résultat', actions: meta }, result)))],
        focus: '#sql',
        status: [`Base du dossier au ${day(manifest.date_du_dossier)}`, 'Rien de ce que vous tapez ne quitte cet ordinateur'],
        keys: [['Ctrl Entrée', 'Exécuter']],
    };
}

const typeName = (type) => (type.startsWith('INTEGER') ? 'entier' : type.startsWith('VARCHAR') ? 'texte' : type.startsWith('DECIMAL') ? 'décimal' : type === 'DATE' ? 'date' : type === 'BOOLEAN' ? '0 ou 1' : type.toLowerCase());

/** Runs a query and shows what it gave. A query asked for while another runs takes its place. */
async function execute(sql) {
    Object.assign(lab, { last: null, error: null, running: false });
    let statement = null;
    try {
        const statements = [];
        for (const item of db.iterateStatements(sql)) {
            statements.push(item.getSQL());
            item.free();
        }
        const sentence = refusal(statements);
        lab.error = sentence === null ? null : [sentence, null];
        statement = sentence === null ? statements[0] : null;
    } catch (error) {
        lab.error = [explain(error.message), error.message];
    }
    engine.stop();
    if (statement === null) {
        lab.show();

        return;
    }
    lab.running = true;
    lab.show();
    const answer = await engine.run(statement);
    if (answer === null) {
        return;
    }
    lab.running = false;
    if (answer.late) {
        lab.error = [`La requête a été arrêtée au bout de ${QUERY_SECONDS} secondes : elle ne finit peut-être jamais (un WITH RECURSIVE sans condition d’arrêt), ou elle croise trop de lignes (une jointure sans ON).`, null];
    } else if (answer.error !== undefined) {
        lab.error = [explain(answer.error), answer.error];
    } else {
        lab.last = answer;
        lab.history = [sql, ...lab.history.filter((item) => item !== sql)].slice(0, 30);
    }
    lab.show();
}

/**
 * The queries typed here run in a worker of their own, on their own copy of the base: SQLite cannot be interrupted, a
 * worker can be ended - a query that never finishes would otherwise freeze the page. Made of the page's own texts (a
 * browser gives a file:// page no worker from a file), kept from one query to the next, made again after it was ended.
 * A browser that refuses it runs the query in the page.
 */
const engine = {
    files: null,
    worker: null,
    settle: null,
    end() {
        this.worker?.terminate();
        this.worker = null;
    },
    stop() {
        if (this.settle !== null) {
            this.end();
            this.settle(null);
        }
    },
    /** @returns the result, `{ error }`, `{ late: true }`, or null when another query took its place */
    run(sql) {
        return new Promise((resolve) => {
            let timer = null;
            this.settle = (answer) => {
                clearTimeout(timer);
                this.settle = null;
                resolve(answer);
            };
            const inPage = () => {
                this.end();
                this.settle?.(runQuery(db, sql, MAX_ROWS));
            };
            try {
                this.worker ??= this.make();
            } catch {
                inPage();

                return;
            }
            this.worker.onerror = (event) => {
                event.preventDefault();
                inPage();
            };
            this.worker.onmessage = ({ data }) => {
                if (data === 'refused') {
                    inPage();
                } else if (data === 'ready') {
                    timer = setTimeout(() => {
                        this.end();
                        this.settle?.({ late: true });
                    }, QUERY_SECONDS * 1000);
                } else {
                    // An engine out of memory does not come back: the next query starts another.
                    data.error !== undefined && this.end();
                    this.settle?.(data);
                }
            };
            this.worker.postMessage({ sql, rows: MAX_ROWS });
        });
    },
    make() {
        const source = `var initSqlJsPromise; var initSqlJs = ${this.files.code};\n${runQuery}\n(${serveQueries})();`;
        const address = URL.createObjectURL(new Blob([source], { type: 'text/javascript' }));
        const worker = new Worker(address);
        URL.revokeObjectURL(address);
        worker.postMessage({ wasm: this.files.wasm, base: this.files.base });

        return worker;
    },
};

/** Runs in the worker (or in the page, without one): hence nothing of this file but its arguments. */
function runQuery(base, sql, most) {
    let statement = null;
    try {
        const started = performance.now();
        statement = base.prepare(sql);
        const rows = [];
        let truncated = false;
        while (!truncated && statement.step()) {
            truncated = rows.length >= most;
            if (!truncated) {
                rows.push(statement.get());
            }
        }

        return { columns: statement.getColumnNames(), rows, truncated, ms: Math.round(performance.now() - started) };
    } catch (error) {
        return { error: String(error.message ?? error) };
    } finally {
        statement?.free();
    }
}

/** The worker's whole life: the engine and the base first, then each query. Hence nothing of this file but runQuery(). */
function serveQueries() {
    let opened = null;
    self.onmessage = async ({ data }) => {
        if (data.wasm) {
            opened = self.initSqlJs({ wasmBinary: data.wasm }).then((sqlite) => {
                const base = new sqlite.Database(data.base);
                base.exec('PRAGMA query_only = ON');

                return base;
            });

            return;
        }
        let base = null;
        try {
            base = await opened;
        } catch {
            self.postMessage('refused');

            return;
        }
        self.postMessage('ready');
        self.postMessage(runQuery(base, data.sql, data.rows));
    };
}

function resultTable({ columns, rows: found }) {
    const kinds = columnKinds(columns, found);
    const draw = (value, i) => {
        if (value === null || value === undefined) {
            return td('px-u-muted', 'NULL');
        }

        return typeof value === 'number' ? num(shownNumber(value, kinds[i].decimal)) : td(null, text(value));
    };

    return table('Résultat de la requête', columns.map((column, i) => th(column, kinds[i].numeric)),
        [found.length === 0 ? el('tr', {}, el('td', { colspan: Math.max(1, columns.length), class: 'px-u-muted' }, 'Aucune ligne.')) : found.map((row) => el('tr', {}, row.map(draw)))], null, { class: 'px-table px-table--raw', 'data-density': 'compact' });
}

/** A file made here, handed to the browser: it never leaves the computer. */
function download(content, name) {
    const url = URL.createObjectURL(new Blob([content], { type: 'text/csv;charset=utf-8' }));
    const anchor = el('a', { href: url, download: name });
    document.body.append(anchor);
    anchor.click();
    anchor.remove();
    setTimeout(() => URL.revokeObjectURL(url), 10000);
}

// ---------------------------------------------------------------- Search

/** A text without case nor accents, so that « electricite » finds « Électricité ». */
function fold(value) {
    return String(value).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
}

function search() {
    const typed = (route().parameters.q ?? '').trim();
    const wanted = fold(typed);
    const none = { title: 'Recherche', parts: [card({}, empty('Que cherchez-vous ?', 'Un compte, un tiers, une écriture (numéro, pièce, libellé), une pièce, un montant (1 234,50).'))], keepFocus: true };
    if (wanted === '') {
        return none;
    }
    index ??= {
        accounts: rows('SELECT numero, intitule FROM compte ORDER BY numero').map((item) => [fold(`${item.numero} ${item.intitule}`), item]),
        parties: rows('SELECT id, code, nom, code_auxiliaire, type FROM tiers ORDER BY code').map((item) => [fold(`${item.code} ${item.code_auxiliaire ?? ''} ${item.nom}`), item]),
        entries: has('ecriture') ? rows('SELECT id, numero, date, journal, piece, libelle FROM ecriture ORDER BY date DESC, id DESC').map((item) => [fold(`${item.numero ?? ''} ${item.piece ?? ''} ${item.libelle}`), item]) : [],
        pieces: manifest.pieces.map((item) => [fold(`${item.numero ?? ''} ${item.nature}`), item]),
        files: manifest.fichiers.filter((item) => FILES[item.type] && item.type !== 'piece').map((item) => [fold(item.libelle), item]),
    };
    const find = (list) => list.filter(([key]) => key.includes(wanted)).map(([, item]) => item);
    const figure = /^-?[\d\s]+([.,]\d{1,2})?$/.test(typed) ? Math.round(Math.abs(Number(typed.replace(/\s/g, '').replace(',', '.'))) * 100) : null;
    const amounts = figure > 0 && has('ecriture', 'ligne_ecriture') ? rows(`SELECT DISTINCT e.id, e.numero, e.date, e.journal, e.piece, e.libelle FROM ligne_ecriture l JOIN ecriture e ON e.id = l.ecriture_id WHERE ${cents('l.debit')} = ? OR ${cents('l.credit')} = ? ORDER BY e.date DESC, e.id DESC`, [figure, figure]) : [];
    const group = (title, found, head, draw) => found.length > 0 && card({ title, meta: found.length > FOUND ? `les ${FOUND} premiers sur ${count(found.length)}` : String(found.length) }, table(title, head, [found.slice(0, FOUND).map((item) => el('tr', {}, draw(item)))]));
    const entryRow = (item) => [code(day(item.date)), code(item.journal), code(entryLink(item.id, item.numero)), code(item.piece ?? ''), label(item.libelle)];
    const entryHead = () => [th('Date'), th('Journal'), th('Numéro'), th('Pièce'), th('Libellé')];
    const books = has('ecriture', 'ligne_ecriture');
    const parts = [
        group('Comptes', find(index.accounts), [th('Numéro'), th('Intitulé')], (item) => [code(books ? link('compte', { n: item.numero }, item.numero) : item.numero), label(item.intitule)]),
        group('Tiers', find(index.parties), [th('Code'), th('Nature'), th('Nom')], (item) => [code(link('fiche', { id: item.id }, item.code)), td('px-u-nowrap', KINDS[item.type]?.[0] ?? ''), label(item.nom)]),
        group(`Écritures d’un montant de ${figure === null ? '' : amount(figure)}`, amounts, entryHead(), entryRow),
        group('Écritures', find(index.entries), entryHead(), entryRow),
        group('Pièces', find(index.pieces), [th('Nature'), th('Numéro'), th('Fichier')], (item) => [td('px-u-nowrap', item.nature), code(item.numero ?? ''), td('px-u-fill', item.fichier && fileLink(item.fichier, 'Ouvrir'))]),
        group('États et fichiers', find(index.files), [th('Document'), th('Dans l’archive')], (item) => [td('px-u-nowrap', fileLink(item.chemin, item.libelle)), el('td', { class: 'px-u-code px-u-fill' }, item.chemin)]),
    ].filter(Boolean);

    return { title: `Recherche : ${typed}`, parts: parts.length > 0 ? parts : [card({}, empty('Aucun résultat', `Rien dans le dossier ne correspond à « ${typed} ».`))], keepFocus: true };
}

// ---------------------------------------------------------------- The shell

const SCREENS = { '': home, balance: trialBalance, compte: ledger, journaux: journals, ecriture: entrySheet, tiers: thirdParties, echeances: dues, fiche: thirdPartySheet, pieces: piecesList, etats: states, sql: sqlLab, recherche: search };
const BOOKS = ['balance', 'compte', 'journaux', 'ecriture', 'echeances'];

/** What the rail offers: a screen whose tables or files the archive has. */
function entries() {
    const books = has('ecriture', 'ligne_ecriture');

    return [
        ['', 'house', 'Accueil', ['']],
        books && ['balance', 'scale', 'Balance', ['balance']],
        books && ['compte', 'book-text', 'Grand livre', ['compte']],
        books && ['journaux', 'book-copy', 'Journaux', ['journaux', 'ecriture']],
        ['tiers', 'users', books ? 'Tiers et échéances' : 'Tiers', ['tiers', 'echeances', 'fiche']],
        manifest.pieces.length > 0 && ['pieces', 'files', 'Pièces', ['pieces']],
        ['etats', 'file-text', 'États et fichiers', ['etats']],
        ['sql', 'database', 'Requêteur SQL', ['sql']],
    ].filter(Boolean);
}

function route() {
    const [name, query = ''] = location.hash.replace(/^#\/?/, '').split('?');

    return { name, parameters: Object.fromEntries(new URLSearchParams(query)) };
}

/** Another value of this screen's address, in place: a filter does not fill the browser's history. */
function go(changes) {
    const { name, parameters } = route();
    location.replace(address(name, { ...parameters, page: null, ...changes }));
}

const main = document.getElementById('main');
const nav = document.getElementById('nav');
const searchField = document.getElementById('search');

/** Draws the screen of the address; on a change of address, the focus goes to its title. */
function render(change = null) {
    const { name } = route();
    // The control in use is found again by its id once its screen is drawn anew, its caret where it was.
    const used = document.activeElement?.id ?? '';
    const caret = document.activeElement === searchField ? null : document.activeElement?.selectionStart;
    const screen = db === null ? null : (BOOKS.includes(name) && !has('ecriture', 'ligne_ecriture') ? null : SCREENS[name]);
    if (db === null) {
        return;
    }
    let view;
    try {
        view = (screen ?? (() => missing('Cet écran n’existe pas.')))();
    } catch (error) {
        console.error(error);
        view = { title: 'Écran illisible', parts: [card({}, empty('Cet écran n’a pas pu être dessiné', 'Les fichiers de l’archive restent lisibles : LISEZ-MOI.txt dit où les trouver.'))] };
    }
    const { title, trail = [], parts, actions = [], status = [], keys = [] } = view;
    nav.replaceChildren(...entries().map(([target, picture, shown, names]) => el('a', { class: 'px-rail__item', href: address(target), 'data-tooltip': shown, 'aria-current': names.includes(name) ? 'page' : null }, icon(picture), el('span', { class: 'px-rail__text' }, shown))));
    main.replaceChildren(
        el('div', { class: 'px-pagehead' },
            el('div', { class: 'px-pagehead__lead' },
                trail.length > 0 && el('nav', { class: 'px-trail', 'aria-label': 'Fil d’Ariane' }, el('ol', {}, trail.map(([shown, target, parameters]) => el('li', {}, el('a', { href: address(target, parameters) }, shown))), el('li', {}, el('a', { href: location.hash || '#/', 'aria-current': 'page' }, title)))),
                el('h1', { class: 'px-pagehead__title', tabindex: '-1' }, title, view.badge)),
            el('div', { class: 'px-pagehead__actions' }, actions)),
        el('div', { class: 'px-page' }, ...parts.flat(Infinity).filter(Boolean)));
    document.getElementById('facts').replaceChildren(...(status.filter(Boolean).length > 0 ? status.filter(Boolean) : [`Dossier au ${day(manifest.date_du_dossier)}`, 'Consultation sans connexion']).map((fact) => el('span', {}, fact)));
    document.getElementById('keys').replaceChildren(...[...keys, ['/', 'Rechercher'], [`Alt 1…${entries().length}`, 'Écrans']].map(([combo, verb]) => el('span', {}, el('kbd', { class: 'px-kbd' }, combo), ` ${verb}`)));
    document.title = `${title} · ${title === manifest.societe ? '' : `${manifest.societe} · `}Peyra`;
    document.getElementById('rail').classList.remove('is-open');
    if (view.keepFocus && document.activeElement === searchField) {
        main.scrollTop = 0;

        return;
    }
    if (name !== 'recherche') {
        searchField.value = '';
    } else if (searchField.value === '') {
        searchField.value = route().parameters.q ?? '';
    }
    const again = used.startsWith('f-') ? document.getElementById(used) : null;
    if (again) {
        again.focus({ preventScroll: true });
        if (typeof caret === 'number' && again.type === 'search') {
            again.setSelectionRange(caret, caret);
        }

        return;
    }
    main.scrollTop = 0;
    if (change === null) {
        return;
    }
    (main.querySelector(view.focus ?? 'h1') ?? main).focus({ preventScroll: true });
}

function listen() {
    let wait = null;
    addEventListener('hashchange', render);
    searchField.addEventListener('input', () => {
        clearTimeout(wait);
        wait = setTimeout(() => {
            const next = address('recherche', { q: searchField.value });
            if (route().name === 'recherche') {
                location.replace(next);
            } else if (searchField.value.trim() !== '') {
                location.hash = next;
            }
        }, 200);
    });
    document.getElementById('search-form').addEventListener('submit', (event) => event.preventDefault());
    document.getElementById('menu').addEventListener('click', () => {
        if (document.getElementById('rail').classList.toggle('is-open')) {
            nav.querySelector('a')?.focus();
        }
    });
    main.addEventListener('scroll', () => main.querySelector('.px-pagehead')?.classList.toggle('is-stuck', main.scrollTop > 0), { passive: true });
    addEventListener('keydown', (event) => {
        const typing = event.target.matches?.('input, textarea');
        if (((event.ctrlKey || event.metaKey) && !event.altKey && event.key.toLowerCase() === 'k') || (event.key === '/' && !typing && !event.ctrlKey && !event.metaKey)) {
            event.preventDefault();
            searchField.focus();
            searchField.select();
        } else if (event.key === 'Escape') {
            document.getElementById('rail').classList.remove('is-open');
        } else if (event.altKey && !event.ctrlKey && !event.metaKey && /^Digit[1-9]$/.test(event.code)) {
            const target = nav.querySelectorAll('a')[Number(event.code.slice(5)) - 1];
            if (target) {
                event.preventDefault();
                target.click();
            }
        }
    });
}

// ---------------------------------------------------------------- Opening

/** A data script of the archive; one that is missing is told by index.html, which listens to every load error. */
function load(name) {
    return new Promise((resolve) => {
        document.head.append(el('script', { src: `peyra/${name}`, onload: resolve }));
    });
}

function bytes(base64) {
    if (Uint8Array.fromBase64) {
        return Uint8Array.fromBase64(base64);
    }
    const binary = atob(base64);
    const read = new Uint8Array(binary.length);
    for (let i = 0; i < binary.length; i += 1) {
        read[i] = binary.charCodeAt(i);
    }

    return read;
}

async function open() {
    await load('donnees.js');
    manifest = window.peyra.archive;
    document.getElementById('company').textContent = manifest.societe;
    document.getElementById('date').textContent = `Dossier au ${day(manifest.date_du_dossier)}`;
    document.title = `${manifest.societe} · Peyra`;
    document.documentElement.classList.add('is-drawn');
    await Promise.all([load('sqlite.js'), load('moteur.js'), load('base.js')]);
    engine.files = { code: String(window.initSqlJs), wasm: bytes(window.peyra.moteur), base: bytes(window.peyra.base) };
    const sqlite = await window.initSqlJs({ wasmBinary: engine.files.wasm });
    db = new sqlite.Database(engine.files.base);
    db.exec('PRAGMA query_only = ON');
    delete window.peyra;
    schema = readSchema();
    listen();
    render();
    document.documentElement.classList.add('is-ready');
}

open();

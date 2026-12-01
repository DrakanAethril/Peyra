import { Controller } from '@hotwired/stimulus';
import * as Turbo from '@hotwired/turbo';

/*
 * The Requêteur SQL (step 5.6, maquette 5; conception § 7): the dossier's SQLite base fetched once,
 * opened by sql.js (WebAssembly, served by the application) and queried here, read-only - the
 * server receives no query to run. One statement at a time, beginning with SELECT or WITH, the base
 * itself held by `PRAGMA query_only`. The editor colours what is typed (a transparent textarea over
 * the coloured view), Ctrl Entrée runs, SQLite's refusals are explained in French, the result is a
 * raw table exported to CSV, each query run goes to this computer's history (localStorage). F10
 * saves the query with the result it gave - what a mission's correction compares.
 *
 * The relational diagram under the editor is open until a query has run, then folds itself so that
 * the result is in view (« Déplier » brings it back, the next run folds it again). « Tables
 * affichées », on the schema's card and on the diagram's, is one choice: the boxes of both panels
 * are ticked alike, the tables hidden are kept in the dossier's cookie (HiddenTables, read by the
 * server so that the page arrives without them), the tree hides them at once and the diagram is
 * asked again of the server, which lays out the tables left.
 */
const KEYWORDS = new Set(('select from where and or not in is null like glob between join left right inner outer full cross natural on using '
    + 'group by having order asc desc limit offset as distinct all union except intersect case when then else end with recursive exists '
    + 'count sum avg min max total round abs coalesce ifnull nullif substr substring upper lower length trim ltrim rtrim replace instr '
    + 'strftime date time datetime julianday cast integer real text numeric printf format iif collate nocase true false values').split(' '));

const MAX_ROWS = 5000;
const SAVE_ROWS = 500;
const HISTORY = 30;

const EXPLANATIONS = [
    [/no such table: (\S+)/i, (m) => `La table « ${m[1]} » n’existe pas. Les tables du dossier sont listées à gauche, dans le schéma des données.`],
    [/no such column: (\S+)/i, (m) => `La colonne « ${m[1]} » n’existe pas, ou sa table n’est pas dans le FROM. Vérifiez son nom dans le schéma, et le préfixe de table (alias.colonne).`],
    [/ambiguous column name: (\S+)/i, (m) => `La colonne « ${m[1]} » existe dans plusieurs tables de la requête : préfixez-la par le nom ou l’alias de sa table.`],
    [/no such function: (\S+)/i, (m) => `La fonction « ${m[1]} » n’existe pas dans SQLite.`],
    [/wrong number of arguments to function (\S+)/i, (m) => `La fonction ${m[1]} ne reçoit pas le bon nombre d’arguments.`],
    [/misuse of (?:aggregate|window function)/i, () => 'Fonction d’agrégat mal placée : SUM, COUNT, AVG, MIN et MAX ne s’emploient pas dans un WHERE ; filtrez les groupes avec HAVING, après GROUP BY.'],
    [/GROUP BY clause is required before HAVING|HAVING clause on a non-aggregate query/i, () => 'HAVING filtre des groupes : il suit un GROUP BY.'],
    [/do not have the same number of result columns/i, () => 'Les requêtes réunies (UNION, EXCEPT, INTERSECT) n’ont pas le même nombre de colonnes.'],
    [/incomplete input/i, () => 'La requête est incomplète : une parenthèse ou une apostrophe n’est pas refermée, ou une clause est vide.'],
    [/unrecognized token: "?(.*?)"?$/i, (m) => `Signe inattendu « ${m[1]} » : une apostrophe de chaîne n’est peut-être pas refermée.`],
    [/near "(.*)": syntax error/i, (m) => `Erreur de syntaxe près de « ${m[1]} » : un mot-clé, une virgule ou une parenthèse manque ou est en trop juste avant.`],
    [/readonly|read-only/i, () => 'Le requêteur est en lecture seule : la base du dossier ne se modifie pas.'],
    [/ORDER BY term out of range|GROUP BY term out of range/i, () => 'Un numéro de colonne de l’ORDER BY ou du GROUP BY dépasse le nombre de colonnes du SELECT.'],
];

export default class extends Controller {
    static targets = ['input', 'view', 'error', 'head', 'body', 'meta', 'hint', 'count', 'title', 'task', 'history', 'historyEmpty',
        'picker', 'tableItem', 'treeEmpty', 'tablesMeta', 'diagram', 'diagramBody', 'foldButton'];

    static values = {
        engine: String,
        wasm: String,
        database: String,
        save: String,
        token: String,
        id: String,
        historyKey: String,
        name: String,
        diagramUrl: String,
        cookie: Object,
        tableCount: Number,
    };

    connect() {
        this.db = null;
        this.last = null;
        this.onAction = this.onAction.bind(this);
        this.actions = [...document.querySelectorAll('[data-sql-lab-action]')];
        this.actions.forEach((button) => button.addEventListener('click', this.onAction));
        this.draw();
        this.drawHistory();
        this.open();
    }

    disconnect() {
        this.actions.forEach((button) => button.removeEventListener('click', this.onAction));
        this.db?.close();
        this.db = null;
    }

    async open() {
        try {
            const SQL = await this.engine();
            const response = await fetch(this.databaseValue, { headers: { Accept: 'application/vnd.sqlite3' }, credentials: 'same-origin' });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            this.db = new SQL.Database(new Uint8Array(await response.arrayBuffer()));
            this.db.exec('PRAGMA query_only = ON');
        } catch (error) {
            this.metaTarget.textContent = 'La base du dossier n’a pas pu être chargée : rechargez la page.';
            console.error(error);

            return;
        }
        this.countTargets.forEach((target) => {
            const rows = this.db.exec(`SELECT COUNT(*) FROM "${target.dataset.table}"`);
            const count = rows[0]?.values[0]?.[0] ?? 0;
            target.textContent = `${count.toLocaleString('fr-FR')} ligne${count > 1 ? 's' : ''}`;
        });
        this.metaTarget.textContent = 'Base du dossier chargée';
        this.enable('run', true);
        if (this.inputTarget.value.trim() !== '') {
            this.run();
        }
    }

    /** sql.js, loaded once per page life: a classic script that defines initSqlJs. */
    engine() {
        if (!window.initSqlJs) {
            window.peyraSqlJs ??= new Promise((resolve, reject) => {
                const script = document.createElement('script');
                script.src = this.engineValue;
                script.onload = resolve;
                script.onerror = reject;
                document.head.append(script);
            });
        }

        return Promise.resolve(window.peyraSqlJs).then(() => window.initSqlJs({ locateFile: () => this.wasmValue }));
    }

    onAction(event) {
        const action = event.currentTarget.dataset.sqlLabAction;
        event.preventDefault();
        if (action === 'run') {
            this.run();
        } else if (action === 'save') {
            this.persist();
        } else if (action === 'csv') {
            this.exportCsv();
        }
    }

    enable(action, enabled) {
        this.actions.filter((button) => button.dataset.sqlLabAction === action).forEach((button) => {
            button.disabled = !enabled;
        });
    }

    edit() {
        this.draw();
        this.enable('save', this.db !== null && this.inputTarget.value.trim() !== '');
    }

    /** The coloured view under the textarea, line by line with its number. */
    draw() {
        const lines = this.inputTarget.value.split('\n');
        this.viewTarget.innerHTML = lines.map((line, i) => `<span class="px-code__line" data-n="${i + 1}">${highlight(line) || ' '}</span>`).join('');
    }

    run() {
        if (this.db === null) {
            return;
        }
        const sql = this.inputTarget.value;
        this.showError(null);
        const statements = [];
        try {
            for (const statement of this.db.iterateStatements(sql)) {
                statements.push(statement.getSQL());
                statement.free();
            }
        } catch (error) {
            this.fail(sql, error.message);

            return;
        }
        if (statements.length === 0) {
            this.fail(sql, null, 'La requête est vide.');

            return;
        }
        if (statements.length > 1) {
            this.fail(sql, null, 'Une seule instruction à la fois : exécutez vos requêtes une par une.');

            return;
        }
        if (!/^\s*(select|with|values)\b/i.test(stripComments(statements[0]))) {
            this.fail(sql, null, 'Le requêteur est en lecture seule : une requête commence par SELECT (ou WITH).');

            return;
        }
        const started = performance.now();
        let statement = null;
        try {
            statement = this.db.prepare(statements[0]);
            const columns = statement.getColumnNames();
            const rows = [];
            let truncated = false;
            while (statement.step()) {
                if (rows.length >= MAX_ROWS) {
                    truncated = true;
                    break;
                }
                rows.push(statement.get());
            }
            this.last = { sql, columns, rows, truncated, ms: Math.round(performance.now() - started) };
        } catch (error) {
            this.fail(sql, error.message);

            return;
        } finally {
            statement?.free();
        }
        this.remember(sql);
        this.drawResult();
        this.fold(true);
        this.enable('csv', this.last.columns.length > 0);
        this.enable('save', true);
    }

    fail(sql, message, sentence = null) {
        this.last = { sql, error: true };
        this.showError(sentence ?? explain(message), sentence === null ? message : null);
        this.headTarget.innerHTML = '';
        this.bodyTarget.innerHTML = '';
        this.metaTarget.textContent = 'Erreur';
        this.hintTarget.hidden = true;
        this.enable('csv', false);
    }

    showError(sentence, original = null) {
        if (sentence === null) {
            this.errorTarget.hidden = true;
            this.errorTarget.innerHTML = '';

            return;
        }
        this.errorTarget.hidden = false;
        this.errorTarget.innerHTML = `<div class="px-alert px-alert--danger" role="alert"><div class="px-alert__body"><p>${escapeHtml(sentence)}</p>${original ? `<p class="px-u-code px-u-muted">Message de SQLite : ${escapeHtml(original)}</p>` : ''}</div></div>`;
    }

    drawResult() {
        const { columns, rows, truncated, ms } = this.last;
        // A column is numeric when every value it holds is a number; decimal once one is not whole,
        // and then every number of it is written with its cents (SQLite keeps 1234.00 as 1234).
        const kinds = columns.map((_, i) => {
            const values = rows.map((row) => row[i]).filter((value) => value !== null && value !== undefined);
            const numeric = values.length > 0 && values.every((value) => typeof value === 'number');

            return { numeric, decimal: numeric && values.some((value) => !Number.isInteger(value)) };
        });
        this.headTarget.innerHTML = `<tr>${columns.map((column, i) => `<th scope="col"${kinds[i].numeric ? ' class="px-u-right"' : ''}>${escapeHtml(column)}</th>`).join('')}</tr>`;
        this.bodyTarget.innerHTML = rows.length === 0
            ? `<tr><td colspan="${Math.max(columns.length, 1)}" class="px-u-muted">Aucune ligne.</td></tr>`
            : rows.map((row) => `<tr>${row.map((value, i) => cell(value, kinds[i].decimal)).join('')}</tr>`).join('');
        this.metaTarget.textContent = `${rows.length.toLocaleString('fr-FR')} ligne${rows.length > 1 ? 's' : ''}${truncated ? ` (les ${MAX_ROWS.toLocaleString('fr-FR')} premières)` : ''} · ${ms} ms`;
        this.hintTarget.hidden = true;
    }

    /** F10: the query, its title, its task and the result it gave, run again first if it changed. */
    async persist() {
        if (this.saveValue === '' || this.db === null) {
            return;
        }
        if (this.last === null || this.last.sql !== this.inputTarget.value) {
            this.run();
        }
        if (this.last === null || this.last.error) {
            return;
        }
        if (this.last.truncated || this.last.rows.length > SAVE_ROWS) {
            this.showError(`Le résultat dépasse ${SAVE_ROWS} lignes : affinez la requête avant de l’enregistrer.`);

            return;
        }
        const title = this.hasTitleTarget ? this.titleTarget.value : '';
        const body = {
            id: this.idValue === '' ? null : Number(this.idValue),
            title,
            sql: this.inputTarget.value,
            task: this.hasTaskTarget ? this.taskTarget.value : '',
            result: { columns: this.last.columns, rows: this.last.rows.map((row) => row.map(text)) },
        };
        const response = await fetch(this.saveValue, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Peyra-Token': this.tokenValue },
            body: JSON.stringify(body),
        });
        const answer = await response.json().catch(() => ({}));
        if (!response.ok) {
            const errors = answer.errors ?? {};
            this.showError(Object.values(errors).join(' ') || 'La requête n’a pas pu être enregistrée.');
            if (errors.title && this.hasTitleTarget) {
                this.titleTarget.focus();
            }

            return;
        }
        Turbo.visit(answer.url);
    }

    exportCsv() {
        if (this.last === null || this.last.error) {
            return;
        }
        // A text the spreadsheet would run as a formula is written behind an apostrophe (CsvText::guard, review 5.8).
        const guard = (value) => (/^[=+\-@\t\r]/.test(value) && !/^[+-]?\d+([.,]\d+)?$/.test(value) ? `'${value}` : value);
        const quote = (value) => (/[;"\r\n]/.test(value) ? `"${value.replaceAll('"', '""')}"` : value);
        const lines = [this.last.columns.map((column) => quote(guard(column))).join(';')];
        this.last.rows.forEach((row) => lines.push(row.map((value) => quote(typeof value === 'number' ? String(value).replace('.', ',') : guard(text(value) ?? ''))).join(';')));
        const blob = new Blob([`﻿${lines.join('\r\n')}\r\n`], { type: 'text/csv;charset=utf-8' });
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = `${slug(this.hasTitleTarget && this.titleTarget.value.trim() !== '' ? this.titleTarget.value : this.nameValue)}.csv`;
        document.body.append(link);
        link.click();
        link.remove();
        URL.revokeObjectURL(link.href);
    }

    /** « Replier » / « Déplier » the relational diagram. */
    toggleDiagram() {
        this.fold(!this.diagramBodyTarget.hidden);
    }

    fold(folded) {
        if (!this.hasDiagramBodyTarget) {
            return;
        }
        this.diagramBodyTarget.hidden = folded;
        this.foldButtonTarget.setAttribute('aria-expanded', folded ? 'false' : 'true');
        this.foldButtonTarget.querySelector('span').textContent = folded ? 'Déplier' : 'Replier';
    }

    /** Opens or closes the « Tables affichées » panel its button names (aria-controls). */
    togglePicker(event) {
        const button = event.currentTarget;
        const panel = this.pickerTargets.find((picker) => picker.id === button.getAttribute('aria-controls'));
        if (!panel) {
            return;
        }
        const open = panel.hidden;
        if (open && this.diagramBodyTarget.contains(panel)) {
            this.fold(false);
        }
        panel.hidden = !open;
        button.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) {
            panel.querySelector('input')?.focus();
        }
    }

    /** A box of one panel ticked or not: the same table in the other panel follows. */
    pickTables(event) {
        const box = event.target;
        if (!(box instanceof HTMLInputElement) || box.type !== 'checkbox') {
            return;
        }
        this.tableBoxes().filter((other) => other.value === box.value).forEach((other) => {
            other.checked = box.checked;
        });
        this.applyTables();
    }

    showAllTables() {
        this.tableBoxes().forEach((box) => {
            box.checked = true;
        });
        this.applyTables();
    }

    tableBoxes() {
        return this.pickerTargets.flatMap((picker) => [...picker.querySelectorAll('input[type="checkbox"]')]);
    }

    /** The tables hidden now: kept in the cookie, taken off the tree, the diagram asked again. */
    async applyTables() {
        const hidden = [...new Set(this.tableBoxes().filter((box) => !box.checked).map((box) => box.value))];
        const { name, path, separator } = this.cookieValue;
        const year = 365 * 24 * 3600;
        document.cookie = hidden.length === 0
            ? `${name}=; path=${path}; max-age=0; SameSite=Lax`
            : `${name}=${hidden.join(separator)}; path=${path}; max-age=${year}; SameSite=Lax`;
        this.tableItemTargets.forEach((item) => {
            item.hidden = hidden.includes(item.dataset.table);
        });
        this.treeEmptyTarget.hidden = hidden.length < this.tableCountValue;
        const shown = this.tableCountValue - hidden.length;
        this.tablesMetaTargets.forEach((meta) => {
            meta.textContent = hidden.length === 0 ? `${this.tableCountValue} tables` : `${shown} tables sur ${this.tableCountValue}`;
        });
        // A later choice wins over an answer still on its way.
        const ticket = (this.diagramTicket ?? 0) + 1;
        this.diagramTicket = ticket;
        try {
            const response = await fetch(this.diagramUrlValue, { headers: { Accept: 'text/html' }, credentials: 'same-origin' });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            const html = await response.text();
            if (ticket === this.diagramTicket) {
                this.diagramTarget.innerHTML = html;
            }
        } catch (error) {
            console.error(error);
        }
    }

    remember(sql) {
        const history = this.readHistory().filter((item) => item !== sql);
        history.unshift(sql);
        try {
            localStorage.setItem(this.historyKeyValue, JSON.stringify(history.slice(0, HISTORY)));
        } catch {
            // A private window or a full storage: the history is a comfort.
        }
        this.drawHistory();
    }

    readHistory() {
        try {
            const stored = JSON.parse(localStorage.getItem(this.historyKeyValue) ?? '[]');

            return Array.isArray(stored) ? stored.filter((item) => typeof item === 'string') : [];
        } catch {
            return [];
        }
    }

    drawHistory() {
        const history = this.readHistory();
        this.historyEmptyTarget.hidden = history.length > 0;
        this.historyTarget.innerHTML = history.map((sql, i) => `<li><button type="button" data-index="${i}" title="${escapeHtml(sql)}">${escapeHtml(sql.replace(/\s+/g, ' ').trim())}</button></li>`).join('');
        this.historyTarget.querySelectorAll('button').forEach((button) => {
            button.addEventListener('click', () => {
                this.inputTarget.value = history[Number(button.dataset.index)];
                this.edit();
                this.inputTarget.focus();
                this.run();
            });
        });
    }
}

function escapeHtml(value) {
    return String(value).replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;').replaceAll('"', '&quot;');
}

function stripComments(sql) {
    return sql.replace(/--[^\n]*/g, ' ').replace(/\/\*[\s\S]*?\*\//g, ' ');
}

/** One line of SQL coloured: keywords in <b>, strings in <u>, comments in <i>. */
function highlight(line) {
    let html = '';
    const pattern = /(--.*$)|('(?:[^']|'')*'?)|("(?:[^"]|"")*"?)|([A-Za-z_][A-Za-z0-9_]*)|([^A-Za-z_'"-]+|-)/g;
    for (const match of line.matchAll(pattern)) {
        const [token, comment, string, quoted, word] = match;
        if (comment) {
            html += `<i>${escapeHtml(comment)}</i>`;
        } else if (string) {
            html += `<u>${escapeHtml(string)}</u>`;
        } else if (quoted) {
            html += escapeHtml(quoted);
        } else if (word && KEYWORDS.has(word.toLowerCase())) {
            html += `<b>${escapeHtml(word)}</b>`;
        } else {
            html += escapeHtml(token);
        }
    }

    return html;
}

/** SQLite's message explained in French, or a general sentence. */
function explain(message) {
    for (const [pattern, sentence] of EXPLANATIONS) {
        const match = pattern.exec(message ?? '');
        if (match) {
            return sentence(match);
        }
    }

    return 'SQLite refuse la requête : relisez-la à partir du message ci-dessous.';
}

/** A value as saved: the text the browser prints, or null. */
function text(value) {
    if (value === null || value === undefined) {
        return null;
    }
    if (value instanceof Uint8Array) {
        return '[binaire]';
    }

    return String(value);
}

function cell(value, decimal) {
    if (value === null || value === undefined) {
        return '<td class="px-u-muted">NULL</td>';
    }
    if (typeof value === 'number') {
        const shown = decimal
            ? value.toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 6 })
            : String(value);

        return `<td class="px-u-num">${shown}</td>`;
    }

    return `<td>${escapeHtml(text(value))}</td>`;
}

function slug(value) {
    return value.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'requete';
}

import { Controller } from '@hotwired/stimulus';
import * as Turbo from '@hotwired/turbo';
import { QUERY_SECONDS, SqlEngine } from '../sql_lab/engine.js';
import { MAX_ROWS, columnKinds, csv, explain, refusal, shownNumber, slug, text, tokens } from '../sql_lab/text.js';

/*
 * The Requêteur SQL (step 5.6, maquette 5; conception § 7): the dossier's SQLite base fetched once,
 * opened by sql.js (WebAssembly, served by the application) and queried here, read-only - the
 * server receives no query to run. One statement at a time, beginning with SELECT or WITH, the base
 * itself held by `PRAGMA query_only`. The queries run in a worker (sql_lab/worker.js), ended after ten
 * seconds: one that never finishes leaves the tab and the text typed as they were. The editor colours what is typed (a transparent textarea over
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
const SAVE_ROWS = 500;
const HISTORY = 30;

export default class extends Controller {
    static targets = ['input', 'view', 'error', 'head', 'body', 'meta', 'hint', 'count', 'title', 'task', 'history', 'historyEmpty',
        'picker', 'tableItem', 'treeEmpty', 'tablesMeta', 'diagram', 'diagramBody', 'foldButton'];

    static values = {
        worker: String,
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
        this.sqlite = null;
        this.running = 0;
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
        this.sqlite?.close();
        this.sqlite = null;
    }

    async open() {
        try {
            const response = await fetch(this.databaseValue, { headers: { Accept: 'application/vnd.sqlite3' }, credentials: 'same-origin' });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            const base = await response.arrayBuffer();
            if (!this.element.isConnected) {
                return;
            }
            const sqlite = new SqlEngine({ worker: this.workerValue, engine: this.engineValue, wasm: this.wasmValue, base });
            this.sqlite = sqlite;
            const { counts, error } = await sqlite.ask({ count: this.countTargets.map((target) => target.dataset.table) });
            if (error !== undefined) {
                throw new Error(error);
            }
            if (counts === undefined) {
                return;
            }
            this.countTargets.forEach((target, i) => {
                target.textContent = `${counts[i].toLocaleString('fr-FR')} ligne${counts[i] > 1 ? 's' : ''}`;
            });
        } catch (error) {
            this.sqlite = null;
            this.metaTarget.textContent = 'La base du dossier n’a pas pu être chargée : rechargez la page.';
            console.error(error);

            return;
        }
        this.metaTarget.textContent = 'Base du dossier chargée';
        this.enable('run', true);
        if (this.inputTarget.value.trim() !== '') {
            this.run();
        }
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
        this.enable('save', this.sqlite !== null && this.inputTarget.value.trim() !== '');
    }

    /** The coloured view under the textarea, line by line with its number. */
    draw() {
        const lines = this.inputTarget.value.split('\n');
        this.viewTarget.innerHTML = lines.map((line, i) => `<span class="px-code__line" data-n="${i + 1}">${highlight(line) || ' '}</span>`).join('');
    }

    /** Runs the query typed; one asked while another still runs takes its place. */
    async run() {
        if (this.sqlite === null) {
            return;
        }
        const sql = this.inputTarget.value;
        const turn = ++this.running;
        if (this.busy) {
            this.sqlite.close();
        }
        this.busy = true;
        this.showError(null);
        this.metaTarget.textContent = 'Exécution…';
        const answer = await this.evaluate(sql);
        if (turn !== this.running) {
            return;
        }
        this.busy = false;
        if (answer.stopped) {
            return;
        }
        if (answer.late) {
            this.fail(sql, null, `La requête a été arrêtée au bout de ${QUERY_SECONDS} secondes : elle ne finit peut-être jamais (un WITH RECURSIVE sans condition d’arrêt), ou elle croise trop de lignes (une jointure sans ON). Votre texte est intact : corrigez-le, puis relancez.`);

            return;
        }
        if (answer.error !== undefined) {
            this.fail(sql, answer.error);

            return;
        }
        if (answer.refused !== undefined) {
            this.fail(sql, null, answer.refused);

            return;
        }
        this.last = { sql, ...answer };
        this.remember(sql);
        this.drawResult();
        this.fold(true);
        this.enable('csv', this.last.columns.length > 0);
        this.enable('save', true);
    }

    /** The worker's answer to a query: its result, `{ refused }`, `{ error }`, `{ late }` or `{ stopped }`. */
    async evaluate(sql) {
        try {
            const cut = await this.sqlite.ask({ split: sql }, QUERY_SECONDS);
            if (cut.statements === undefined) {
                return cut;
            }
            const refused = refusal(cut.statements);
            if (refused !== null) {
                return { refused };
            }
            const answer = await this.sqlite.ask({ run: cut.statements[0], most: MAX_ROWS }, QUERY_SECONDS);
            if (answer.error !== undefined) {
                // An engine out of memory does not come back: the next query opens another.
                this.sqlite?.close();
            }

            return answer;
        } catch (error) {
            return { error: error.message };
        }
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
        const kinds = columnKinds(columns, rows);
        this.headTarget.innerHTML = `<tr>${columns.map((column, i) => `<th scope="col"${kinds[i].numeric ? ' class="px-u-right"' : ''}>${escapeHtml(column)}</th>`).join('')}</tr>`;
        this.bodyTarget.innerHTML = rows.length === 0
            ? `<tr><td colspan="${Math.max(columns.length, 1)}" class="px-u-muted">Aucune ligne.</td></tr>`
            : rows.map((row) => `<tr>${row.map((value, i) => cell(value, kinds[i].decimal)).join('')}</tr>`).join('');
        this.metaTarget.textContent = `${rows.length.toLocaleString('fr-FR')} ligne${rows.length > 1 ? 's' : ''}${truncated ? ` (les ${MAX_ROWS.toLocaleString('fr-FR')} premières)` : ''} · ${ms} ms`;
        this.hintTarget.hidden = true;
    }

    /** F10: the query, its title, its task and the result it gave, run again first if it changed. */
    async persist() {
        if (this.saveValue === '' || this.sqlite === null) {
            return;
        }
        if (this.last === null || this.last.sql !== this.inputTarget.value) {
            await this.run();
        }
        if (this.last === null || this.last.error || this.last.sql !== this.inputTarget.value) {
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
        const blob = new Blob([csv(this.last.columns, this.last.rows)], { type: 'text/csv;charset=utf-8' });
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

const COLOURS = { keyword: 'b', string: 'u', comment: 'i' };

/** One line of SQL coloured: keywords in <b>, strings in <u>, comments in <i>. */
function highlight(line) {
    return tokens(line).map(([kind, token]) => (kind === null ? escapeHtml(token) : `<${COLOURS[kind]}>${escapeHtml(token)}</${COLOURS[kind]}>`)).join('');
}

function cell(value, decimal) {
    if (value === null || value === undefined) {
        return '<td class="px-u-muted">NULL</td>';
    }
    if (typeof value === 'number') {
        return `<td class="px-u-num">${shownNumber(value, decimal)}</td>`;
    }

    return `<td>${escapeHtml(text(value))}</td>`;
}

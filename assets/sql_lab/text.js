/*
 * What the two SQL editors share: Peyra's Requêteur (sql_lab_controller.js) and the one of the page an archive
 * « Emporter le dossier » carries (take_away/page.js, step 6.4b). Pure functions, no DOM. TakeAwayPage puts this file
 * into the archive's script as text: only `export function` and `export const` at the start of a line, no import.
 */
/** The lines of a result kept and drawn, at most. */
export const MAX_ROWS = 5000;

const KEYWORDS = new Set(('select from where and or not in is null like glob between join left right inner outer full cross natural on using '
    + 'group by having order asc desc limit offset as distinct all union except intersect case when then else end with recursive exists '
    + 'count sum avg min max total round abs coalesce ifnull nullif substr substring upper lower length trim ltrim rtrim replace instr '
    + 'strftime date time datetime julianday cast integer real text numeric printf format iif collate nocase true false values').split(' '));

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

export function stripComments(sql) {
    return sql.replace(/--[^\n]*/g, ' ').replace(/\/\*[\s\S]*?\*\//g, ' ');
}

/** The sentence that refuses a query before it runs - one statement at a time, a reading -, or null. */
export function refusal(statements) {
    if (statements.length === 0) {
        return 'La requête est vide.';
    }
    if (statements.length > 1) {
        return 'Une seule instruction à la fois : exécutez vos requêtes une par une.';
    }
    if (!/^\s*(select|with|values)\b/i.test(stripComments(statements[0]))) {
        return 'Le requêteur est en lecture seule : une requête commence par SELECT (ou WITH).';
    }

    return null;
}

/** One line of SQL cut for its colours: [kind, text], kind being comment, string, keyword or null. */
export function tokens(line) {
    const pattern = /(--.*$)|('(?:[^']|'')*'?)|("(?:[^"]|"")*"?)|([A-Za-z_][A-Za-z0-9_]*)|([^A-Za-z_'"-]+|-)/g;

    return [...line.matchAll(pattern)].map(([token, comment, string, , word]) => [
        comment ? 'comment' : (string ? 'string' : (word && KEYWORDS.has(word.toLowerCase()) ? 'keyword' : null)),
        token,
    ]);
}

/** SQLite's message explained in French, or a general sentence. */
export function explain(message) {
    for (const [pattern, sentence] of EXPLANATIONS) {
        const match = pattern.exec(message ?? '');
        if (match) {
            return sentence(match);
        }
    }

    return 'SQLite refuse la requête : relisez-la à partir du message ci-dessous.';
}

/** A value as saved: the text the browser prints, or null. */
export function text(value) {
    if (value === null || value === undefined) {
        return null;
    }
    if (value instanceof Uint8Array) {
        return '[binaire]';
    }

    return String(value);
}

/** Each column's kind: numeric when every value it holds is a number, decimal once one is not whole (SQLite keeps 1234.00 as 1234). */
export function columnKinds(columns, rows) {
    return columns.map((_, i) => {
        const values = rows.map((row) => row[i]).filter((value) => value !== null && value !== undefined);
        const numeric = values.length > 0 && values.every((value) => typeof value === 'number');

        return { numeric, decimal: numeric && values.some((value) => !Number.isInteger(value)) };
    });
}

/** A number of a result as drawn: with its cents once its column has some. */
export function shownNumber(value, decimal) {
    return decimal ? value.toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 6 }) : String(value);
}

/** A result as a CSV for a French spreadsheet. A text it would run as a formula is written behind an apostrophe (CsvText::guard, review 5.8). */
export function csv(columns, rows) {
    const guard = (value) => (/^[=+\-@\t\r]/.test(value) && !/^[+-]?\d+([.,]\d+)?$/.test(value) ? `'${value}` : value);
    const quote = (value) => (/[;"\r\n]/.test(value) ? `"${value.replaceAll('"', '""')}"` : value);
    const lines = [columns.map((column) => quote(guard(column))).join(';')];
    rows.forEach((row) => lines.push(row.map((value) => quote(typeof value === 'number' ? String(value).replace('.', ',') : guard(text(value) ?? ''))).join(';')));

    return `\uFEFF${lines.join('\r\n')}\r\n`;
}

export function slug(value) {
    return value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'requete';
}

/*
 * The queries of the Requêteur (sql_lab_controller.js) run here, in a worker of the page: SQLite cannot be interrupted,
 * a worker can be ended - a query that never finishes no longer freezes the tab (step 12.2). A classic worker served by the
 * application (`script-src 'self'` allows it, nothing added to the policy) that opens sql.js and its own copy of the base,
 * read-only. One message in, one answer out: `{ engine, wasm, base }` opens, `{ count: [table…] }`, `{ split: sql }` the
 * statements of a text, `{ run: sql, most }` its result. An error answers `{ error }`, SQLite's own message.
 */
let base = null;

const actions = {
    async engine({ engine, wasm, base: bytes }) {
        importScripts(engine);
        const SQL = await self.initSqlJs({ locateFile: () => wasm });
        base = new SQL.Database(new Uint8Array(bytes));
        base.exec('PRAGMA query_only = ON');

        return {};
    },
    count({ count }) {
        return { counts: count.map((table) => base.exec(`SELECT COUNT(*) FROM "${table}"`)[0]?.values[0]?.[0] ?? 0) };
    },
    split({ split }) {
        const statements = [];
        for (const statement of base.iterateStatements(split)) {
            statements.push(statement.getSQL());
            statement.free();
        }

        return { statements };
    },
    run({ run, most }) {
        const started = performance.now();
        const statement = base.prepare(run);
        try {
            const columns = statement.getColumnNames();
            const rows = [];
            let truncated = false;
            while (!truncated && statement.step()) {
                truncated = rows.length >= most;
                if (!truncated) {
                    rows.push(statement.get());
                }
            }

            return { columns, rows, truncated, ms: Math.round(performance.now() - started) };
        } finally {
            statement.free();
        }
    },
};

self.onmessage = async ({ data }) => {
    const action = Object.keys(actions).find((name) => name in data);
    try {
        self.postMessage(await actions[action](data));
    } catch (error) {
        self.postMessage({ error: String(error?.message ?? error) });
    }
};

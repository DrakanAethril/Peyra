/**
 * The worker the Requêteur's queries run in (sql_lab/worker.js), seen from the page: opened with the dossier's base,
 * ended when a query is not over in time, and opened again on the same bytes - the base fetched once - for the next one.
 */
export const QUERY_SECONDS = 10;

export class SqlEngine {
    constructor({ worker, engine, wasm, base }) {
        this.files = { worker, engine, wasm, base };
        this.opened = null;
        this.settle = null;
    }

    /** The worker, opened; the same promise until it is ended. */
    open() {
        this.opened ??= this.make();

        return this.opened;
    }

    async make() {
        const { worker, engine, wasm, base } = this.files;
        this.worker = new Worker(worker);
        const answer = await this.post({ engine, wasm, base });
        if (answer.error !== undefined) {
            this.close();
            throw new Error(answer.error);
        }
    }

    /** @returns the worker's answer, `{ error }`, or `{ late: true }` once `seconds` are over: the worker is then ended */
    async ask(message, seconds = null) {
        await this.open();

        return this.post(message, seconds);
    }

    post(message, seconds = null) {
        return new Promise((resolve) => {
            const timer = seconds === null ? null : setTimeout(() => this.close({ late: true }), seconds * 1000);
            this.settle = (answer) => {
                clearTimeout(timer);
                this.settle = null;
                resolve(answer);
            };
            this.worker.onmessage = ({ data }) => this.settle?.(data);
            this.worker.onerror = (event) => {
                event.preventDefault();
                this.close({ error: event.message || 'worker' });
            };
            this.worker.postMessage(message);
        });
    }

    /** Ends the worker, whatever it was doing; the question still waiting gets `answer`. */
    close(answer = { stopped: true }) {
        this.worker?.terminate();
        this.worker = null;
        this.opened = null;
        this.settle?.(answer);
    }
}

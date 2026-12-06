import { Controller } from '@hotwired/stimulus';
import * as Turbo from '@hotwired/turbo';

/*
 * The waiting page of an exam candidate (lot 6, step 6.1b; design-ux.md § 4.11, step 2): it asks the
 * server every five seconds whether the candidate has started - and at once when the dossier's topic says
 * so (`exam`) -, then leads to the dossier, the subject open. Without a hub nothing breaks: the polling
 * alone brings the start.
 */
export default class extends Controller {
    static values = { state: String, next: String };

    connect() {
        this.heard = (event) => {
            if (event.detail?.event === 'exam') {
                this.ask();
            }
        };
        document.addEventListener('peyra:live', this.heard);
        // At once, so the supervision sees the candidate ready as soon as the page opens.
        this.ask();
    }

    disconnect() {
        document.removeEventListener('peyra:live', this.heard);
        window.clearTimeout(this.timer);
        this.left = true;
    }

    schedule() {
        window.clearTimeout(this.timer);
        this.timer = window.setTimeout(() => this.ask(), 5000);
    }

    async ask() {
        try {
            const response = await fetch(this.stateValue, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            const state = response.ok ? await response.json() : null;
            if (state && state.state !== 'waiting') {
                this.leave();

                return;
            }
        } catch {
            // The network came back empty: ask again.
        }
        if (!this.left) {
            this.schedule();
        }
    }

    leave() {
        if (this.left) {
            return;
        }
        this.left = true;
        Turbo.visit(this.nextValue, { action: 'replace' });
    }
}

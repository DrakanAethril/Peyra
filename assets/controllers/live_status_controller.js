import { Controller } from '@hotwired/stimulus';

/*
 * The status bar's word on a live screen (design-ux.md § 6.5): « Mise à jour en direct » while the
 * page's Mercure stream is open (`peyra:live-state` from dossier_live_controller.js), else « Direct
 * interrompu · actualisé il y a 40 s », counted from the last time the screen's frame was redrawn - by
 * an announcement or by its own polling, which goes on without the stream. Counted by tens of seconds
 * and written only when it changes: the status bar is announced to screen readers.
 */
export default class extends Controller {
    static values = { frame: String };

    connect() {
        this.connected = false;
        this.refreshed = Date.now();
        this.onState = (event) => {
            this.connected = event.detail?.connected === true;
            this.render();
        };
        this.onLoad = (event) => {
            if (event.target?.id === this.frameValue) {
                this.refreshed = Date.now();
                this.render();
            }
        };
        document.addEventListener('peyra:live-state', this.onState);
        document.addEventListener('turbo:frame-load', this.onLoad);
        this.timer = window.setInterval(() => this.render(), 10000);
        this.render();
    }

    disconnect() {
        document.removeEventListener('peyra:live-state', this.onState);
        document.removeEventListener('turbo:frame-load', this.onLoad);
        window.clearInterval(this.timer);
    }

    render() {
        this.element.classList.toggle('is-down', !this.connected);
        const text = this.connected ? 'Mise à jour en direct' : `Direct interrompu · actualisé ${this.constructor.ago(Date.now() - this.refreshed)}`;
        if (this.element.textContent !== text) {
            this.element.textContent = text;
        }
    }

    /** « à l’instant », « il y a 40 s », « il y a 2 min ». */
    static ago(milliseconds) {
        const seconds = Math.floor(milliseconds / 10000) * 10;
        if (seconds < 10) {
            return 'à l’instant';
        }

        return seconds < 60 ? `il y a ${seconds} s` : `il y a ${Math.floor(seconds / 60)} min`;
    }
}

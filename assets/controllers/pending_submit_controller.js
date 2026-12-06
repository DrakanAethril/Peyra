import { Controller } from '@hotwired/stimulus';

/*
 * A form posted outside Turbo whose answer takes seconds (a file read, a batch confirmed): once it is
 * sent, its submit buttons (the ones inside it and the ones elsewhere that name it by `form=`) show the
 * ring of a busy button, a polite message says what is going on, and a second send - the button,
 * Ctrl+Enter - is ignored. A page restored from the back button starts again clean (pageshow).
 */
export default class extends Controller {
    static targets = ['message'];
    static values = { text: String };

    connect() {
        this.pending = false;
        this.restore = () => this.reset();
        window.addEventListener('pageshow', this.restore);
    }

    disconnect() {
        window.removeEventListener('pageshow', this.restore);
    }

    submit(event) {
        if (this.pending) {
            event.preventDefault();

            return;
        }
        // A form refused by the browser (a required field) is not sent: nothing to wait for.
        if (!this.element.checkValidity() && !this.element.noValidate) {
            return;
        }
        this.pending = true;
        for (const button of this.buttons()) {
            button.setAttribute('aria-busy', 'true');
        }
        if (this.hasMessageTarget) {
            this.messageTarget.textContent = this.textValue;
            this.messageTarget.hidden = false;
        }
    }

    reset() {
        this.pending = false;
        for (const button of this.buttons()) {
            button.removeAttribute('aria-busy');
        }
        if (this.hasMessageTarget) {
            this.messageTarget.hidden = true;
            this.messageTarget.textContent = '';
        }
    }

    buttons() {
        const own = [...this.element.querySelectorAll('[type="submit"]')];
        const named = this.element.id ? [...document.querySelectorAll(`[type="submit"][form="${CSS.escape(this.element.id)}"]`)] : [];

        return [...own, ...named];
    }
}

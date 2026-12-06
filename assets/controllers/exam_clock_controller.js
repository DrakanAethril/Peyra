import { Controller } from '@hotwired/stimulus';
import * as Turbo from '@hotwired/turbo';

/*
 * The time left of an exam candidate (lot 6, step 6.1b; design-ux.md §§ 4.11 and 6.7), on the chip of the
 * top bar and on every `[data-exam-remaining]` of the page: counted by the browser on its gap to the
 * server's clock (`serverNow`), read again every 30 seconds, when the tab comes back, after a reconnection
 * and when the dossier's topic says the time moved. Announced to screen readers at 30, 10 and 1 minute,
 * never continuously; at 5 minutes the page's `[data-exam-reminder]` shows; at zero the time-up box opens
 * and the page reads itself again (the dossier is frozen by the server, whatever this script does). A
 * change of state (handed in, suspended, resumed) reloads the page.
 */
const THRESHOLDS = [30, 10, 1];

export default class extends Controller {
    static targets = ['announce', 'timeUp'];
    static values = { state: String, status: String, deadline: Number, serverNow: Number };

    connect() {
        this.offset = this.serverNowValue - Date.now() / 1000;
        this.deadline = this.deadlineValue;
        this.announced = new Set(THRESHOLDS.filter((minutes) => this.left() < minutes * 60));
        this.reminded = this.left() <= 300;
        this.heard = (event) => {
            if (event.detail?.event === 'exam') {
                this.ask();
            }
        };
        this.visible = () => {
            if (document.visibilityState === 'visible') {
                this.ask();
            }
        };
        this.online = () => this.ask();
        document.addEventListener('peyra:live', this.heard);
        document.addEventListener('visibilitychange', this.visible);
        window.addEventListener('online', this.online);
        this.tick();
        this.ticker = window.setInterval(() => this.tick(), 1000);
        this.poller = window.setInterval(() => this.ask(), 30000);
    }

    disconnect() {
        document.removeEventListener('peyra:live', this.heard);
        document.removeEventListener('visibilitychange', this.visible);
        window.removeEventListener('online', this.online);
        window.clearInterval(this.ticker);
        window.clearInterval(this.poller);
        window.clearTimeout(this.reload);
    }

    left() {
        return Math.max(0, Math.round(this.deadline - (Date.now() / 1000 + this.offset)));
    }

    tick() {
        if (this.statusValue !== 'running') {
            return;
        }
        const left = this.left();
        const text = this.constructor.words(left);
        document.querySelectorAll('[data-exam-remaining]').forEach((element) => {
            element.textContent = text;
        });
        for (const minutes of THRESHOLDS) {
            if (left <= minutes * 60 && left > 0 && !this.announced.has(minutes)) {
                this.announced.add(minutes);
                this.say(minutes === 1 ? 'Épreuve : il reste une minute.' : `Épreuve : il reste ${minutes} minutes.`);
            }
        }
        if (left <= 300 && left > 0 && !this.reminded) {
            this.reminded = true;
            document.querySelectorAll('[data-exam-reminder]').forEach((element) => {
                element.hidden = false;
            });
        }
        if (left === 0) {
            this.timeIsUp();
        }
    }

    say(text) {
        if (this.hasAnnounceTarget) {
            this.announceTarget.textContent = text;
        }
    }

    timeIsUp() {
        if (this.up) {
            return;
        }
        this.up = true;
        window.clearInterval(this.ticker);
        this.say('Temps écoulé : votre dossier est figé.');
        if (this.hasTimeUpTarget) {
            this.timeUpTarget.dispatchEvent(new CustomEvent('px:open', { detail: { opener: null } }));
            this.timeUpTarget.addEventListener('close', () => this.readAgain(), { once: true });
        }
        this.reload = window.setTimeout(() => this.readAgain(), 4000);
    }

    readAgain() {
        window.clearTimeout(this.reload);
        Turbo.visit(window.location.href, { action: 'replace' });
    }

    async ask() {
        if (this.up) {
            return;
        }
        try {
            const response = await fetch(this.stateValue, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (!response.ok) {
                return;
            }
            const state = await response.json();
            if (state.state !== this.statusValue) {
                if (state.state === 'finished' && this.statusValue === 'running') {
                    this.timeIsUp();
                } else {
                    this.readAgain();
                }

                return;
            }
            this.offset = state.serverNow - Date.now() / 1000;
            this.deadline = state.deadline ?? this.deadline;
            this.tick();
        } catch {
            // The network came back empty: the browser keeps counting, the server keeps the time.
        }
    }

    /** « 1 h 42 », « 7 min », « moins d’une minute » - App\Service\Exam\ExamTimeText::remaining(). */
    static words(seconds) {
        if (seconds <= 0) {
            return '0 min';
        }
        if (seconds < 60) {
            return 'moins d’une minute';
        }
        const minutes = Math.ceil(seconds / 60);
        if (minutes < 60) {
            return `${minutes} min`;
        }
        const rest = minutes % 60;

        return `${Math.floor(minutes / 60)} h${rest === 0 ? '' : ` ${String(rest).padStart(2, '0')}`}`;
    }
}

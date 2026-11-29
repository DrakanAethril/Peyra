import { Controller } from '@hotwired/stimulus';

/*
 * One more empty line in a table of hypotheses without saving first (review 3.9; the inventory's
 * cycles): « Ajouter une ligne » or Inser appends the prototype's row, its fields named rows[<n>][…]
 * after the last ones, to the table's body, and puts the focus in its first field. The server reads
 * the rows in the order of the page and drops the empty ones.
 */
export default class extends Controller {
    static targets = ['prototype'];

    static values = { next: Number };

    connect() {
        this.next = this.nextValue;
    }

    add(event) {
        event?.preventDefault();
        const body = this.element.querySelector('tbody');
        if (!body || !this.hasPrototypeTarget) {
            return;
        }
        body.insertAdjacentHTML('beforeend', this.prototypeTarget.innerHTML.replaceAll('__N__', String(this.next)));
        this.next += 1;
        body.lastElementChild?.querySelector('input, select')?.focus();
    }
}

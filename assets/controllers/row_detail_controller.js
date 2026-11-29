import { Controller } from '@hotwired/stimulus';
import * as Turbo from '@hotwired/turbo';

/*
 * F5 on a line in focus - one of its fields, or the line itself - opens what the line is made of: the
 * link the line marks `data-row-detail` (review 3.9: the CA3's lines and their entries, design-ux.md
 * § 5.1 « F5 détail »). A line without such a link lets F5 do nothing.
 */
export default class extends Controller {
    key(event) {
        if (event.key !== 'F5' || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) {
            return;
        }
        const row = event.target instanceof Element ? event.target.closest('tr') : null;
        const link = row?.querySelector('a[data-row-detail]');
        if (!(link instanceof HTMLAnchorElement)) {
            return;
        }
        event.preventDefault();
        Turbo.visit(link.href);
    }
}

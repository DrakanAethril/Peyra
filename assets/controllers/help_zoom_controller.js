import { Controller } from '@hotwired/stimulus';

/*
 * The pictures of a help article open large on a click (step 7.8). Each picture of the text is wrapped
 * in a button - reachable and operable by keyboard, named after the picture - that shows it in a
 * native <dialog> at its own size, scrolling when wider than the window. Échap, « Fermer » or a click
 * outside the picture closes it, the focus going back to the picture's button.
 */
export default class extends Controller {
    static targets = ['dialog', 'image'];

    connect() {
        this.buttons = [];
        for (const image of this.element.querySelectorAll('.px-prose img')) {
            if (image.closest('.px-helpzoom-open')) {
                continue;
            }
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'px-helpzoom-open';
            button.setAttribute('aria-label', `Agrandir la capture${image.alt ? ' : ' + image.alt : ''}`);
            button.addEventListener('click', () => this.open(image, button));
            image.replaceWith(button);
            button.append(image);
            this.buttons.push(button);
        }
    }

    open(image, button) {
        this.opener = button;
        this.imageTarget.src = image.currentSrc || image.src;
        this.imageTarget.alt = image.alt;
        this.dialogTarget.showModal();
    }

    /** A click on the backdrop (the dialog itself) or on « Fermer ». */
    close(event) {
        if (event.target === this.dialogTarget || event.target instanceof HTMLButtonElement) {
            this.dialogTarget.close();
            this.opener?.focus();
        }
    }
}
